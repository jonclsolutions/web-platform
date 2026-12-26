<?php
/**
 * @file ShopProductController.php
 * @path app/Apps/Shop/Http/Controllers/ShopProductController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manages complex product catalog operations, including multi-variant handling, inventory synchronization, file management for product images, and relational data integrity.
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Apps\Shop\Models\ShopAttribute;
use App\Apps\Shop\Models\ShopAttributeValue;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductImage;
use App\Apps\Shop\Models\ShopProductVariant;
use App\Apps\Shop\Models\ShopStockMovement;
use App\Apps\Shop\Models\ShopProductPrice;
use App\Apps\Shop\Support\VariantValues;
use App\Apps\Shop\Support\PurchasePrices;
use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Support\ListPrice;
use App\Apps\Shop\Models\ShopCategory;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopManufacturer;
use App\Apps\Shop\Http\Resources\ShopProductResource;
use App\Apps\Shop\Http\Resources\ShopProductVariantResource;
use App\Apps\Shop\Http\Requests\ShopProduct\StoreShopProductRequest;
use App\Apps\Shop\Http\Requests\ShopProduct\UpdateShopProductRequest;
use App\Apps\Shop\Services\PickupStores;
use App\Apps\Shop\Services\ProductCopy;
use App\Apps\Shop\Services\ProductExtras;
use App\Apps\Shop\Services\ProductImages;
use App\Apps\Shop\Services\Reviews;
use App\Apps\Shop\Support\Ean;
use App\Support\Media\MediaFileException;
use App\Apps\Shop\Support\InsufficientStockException;
use App\Apps\Shop\Support\ShopFeatures;
use App\Apps\Shop\Support\ShopLanguage;
use App\Apps\Shop\Support\WarehouseAccess;
use App\Apps\Shop\Support\WordSearch;
use App\Apps\Shop\Support\Stock;
use App\Traits\LogsActivity;
use Illuminate\Support\Arr;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Traits\AppliesSafeSorting;
use App\Support\Time\AppTime;
use App\Support\Http\PerPage;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\Http\RequestText;

/**
 * @description Controller responsible for administrative and public product lifecycle management.
 * @note Coordinates synchronization between product variants, pricing, and media assets.
 */
class ShopProductController extends Controller
{
    use LogsActivity, AppliesSafeSorting;

    /** @description Error of deleting for good a product that is in an order. */
    public const SOLD = 'SHOP_PRODUCT_SOLD';

    /** @description Error of saving a form opened before somebody else changed the product. */
    public const CHANGED = 'SHOP_PRODUCT_CHANGED';

    /** @var string error_code: the first variants would leave some pieces of the product behind. */
    public const SPLIT = 'SHOP_STOCK_SPLIT';

    /** @var array<int, string> Image files replaced / removed by the request - deleted only after everything was saved. */
    private array $oldFiles = [];

    /** @var array<int, string> Image files stored by the request - deleted when it fails. */
    private array $newFiles = [];

    /**
     * @description Fields the products may be filtered by with the conditions of the filter builder
     *   (ListFilter); the category includes its subcategories (inCategory), the price is the one
     *   with VAT of the product itself.
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'id'             => ListField::number('id'),
            'name'           => ListField::text('name'),
            'sku'            => ListField::text('sku'),
            'category_id'    => ListField::choice(null, null, function ($q, string $op, array $ids): void {
                $any = function ($w) use ($ids) {
                    foreach ($ids as $id) {
                        $w->orWhere(fn ($one) => $one->inCategory((int) $id));
                    }
                };
                $op === 'eq' ? $q->where($any) : $q->whereNot($any);
            }),
            'supplier_id'    => ListField::choice('supplier_id'),
            'manufacturer_id' => ListField::choice('manufacturer_id'),
            'is_active'      => ListField::choice('is_active', ['1', '0']),
            'is_featured'    => ListField::choice('is_featured', ['1', '0']),
            // Price with VAT of the product (its own price row, not of a variant).
            'price'          => ListField::number(null, function ($q, string $op, array $values): void {
                $q->whereHas('prices', function ($p) use ($op, $values) {
                    match ($op) {
                        'eq'    => $p->whereIn('price_eur_with_vat', $values),
                        'ne'    => $p->where('price_eur_with_vat', '!=', $values[0]),
                        default => $p->where('price_eur_with_vat', ['gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='][$op], $values[0]),
                    };
                });
            }),
            'stock_quantity' => ListField::number('stock_quantity'),
            'created_at'     => ListField::date('created_at'),
        ];
    }

    /**
     * Retrieves a paginated list of products based on applied filters.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage     = PerPage::of($request);
        $onlyTrashed = filter_var($request->input('only_trashed', false), FILTER_VALIDATE_BOOLEAN);

        $query = ShopProduct::with([
            'category', 'categories', 'supplier', 'primaryImage', 'prices',
            'variants' => fn($q) => $q->with(['images', 'prices', ...ShopProductVariant::OPTIONS]),
        ]);

        $onlyTrashed ? $query->onlyTrashed() : $query->withoutTrashed();

        if ($s = $request->input('search')) {
            $query->where(fn($q) => $q
                ->whereRaw(Like::sql('name'), [Like::pattern((string) $s)])
                ->orWhere(fn ($t) => $this->searchTranslations($t, ['name'], (string) $s, ShopLanguage::others()))
                ->orWhereRaw(Like::sql('slug'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('sku'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('ean'), [Like::pattern((string) $s)])
                ->orWhereHas('variants', fn ($v) => $v->whereRaw(Like::sql('sku_variant'), [Like::pattern((string) $s)])->orWhereRaw(Like::sql('ean'), [Like::pattern((string) $s)]))
                ->orWhereRaw(Like::sql('description'), [Like::pattern((string) $s)])
            );
        }

        if ($request->filled('category_id')) {
            $query->inCategory((int) $request->input('category_id'));
        }
        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->input('supplier_id'));
        }
        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }
        if ($request->filled('is_featured')) {
            $query->where('is_featured', $request->boolean('is_featured'));
        }
        if ($request->boolean('low_stock')) {
            $query->lowStock();
        }
        if ($request->filled('price_from')) {
            $query->whereHas('prices', fn($q) => $q->where('price_eur_with_vat', '>=', $request->input('price_from')));
        }
        if ($request->filled('price_to')) {
            $query->whereHas('prices', fn($q) => $q->where('price_eur_with_vat', '<=', $request->input('price_to')));
        }

        // Conditions of the filter builder (field · operator · value, ListFilter).
        ListFilter::apply($query, $request, $this->filterFields());

        // Sorting by the price (filter audit A-02): the price lives in shop_product_prices, so the
        // generic sorting (columns of shop_products only) ignored it and sorted by the date.
        if (RequestText::of($request, 'sort_by') === 'price_eur') {
            $direction = strtolower(RequestText::of($request, 'sort_direction')) === 'asc' ? 'asc' : 'desc';
            $query->orderBy(
                ShopProductPrice::select('price_eur_with_vat')
                    ->whereColumn('shop_product_prices.product_id', 'shop_products.id')
                    ->whereNull('shop_product_prices.variant_id')
                    ->limit(1),
                $direction
            )->orderBy('shop_products.id', 'desc');
        } else {
            $this->applySorting($query, $request, 'created_at', 'desc');
        }

        // list preset of a calendar link ("waiting for you" - the same records as its counter)
        match ($request->input('preset')) {
            'low_stock' => $query->where('is_active', true)->lowStock(),
            // goods without the data the law wants (the notification of the menu)
            'without_safety_data' => $query->withoutSafetyData(),
            // variants that cost as much as the product in a currency, though not in euro (the notification of the menu)
            'variant_price_missing' => $query->onSale()->variantPriceMissing(Currencies::shown()),
            // goods on sale with a text missing in a language of the customers (the notification of the menu)
            'stranded_stock' => $query->strandedStock(),
            'untranslated' => $query->onSale()->untranslated(ShopLanguage::shownOthers()),
            default => null,
        };

        // admin charts and reports: only the chart columns and the date of the chosen period
        if ($this->isReportRequest($request)) {
            return $this->respondReport($request, $query, ShopProductResource::class, ['category_name' => 'category.name', 'supplier_name' => 'supplier.name', 'is_active', 'is_featured']);
        }

        $noPagination = filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN);
        $data         = $noPagination ? $query->get() : $query->paginate($perPage);

        if ($noPagination) {
            return $this->respond(ShopProductResource::collection($data));
        }

        return $this->respondPaginated($data, ShopProductResource::class);
    }

    /**
     * Stores a new product including nested categories, prices, variants, and media.
     */
    public function store(StoreShopProductRequest $request): JsonResponse
    {

        try {
            DB::beginTransaction();
            $validated   = $request->validated();
            $productData = collect($validated)->except(['prices', 'variants', 'images', 'category_ids', 'stock_quantity'])->toArray();

            if (empty($productData['category_id'])) {
                $productData['is_active'] = false;
            }

            $productData = $this->madeByTheShop($productData);
            $product = ShopProduct::create($productData);

            $primaryId   = isset($productData['category_id']) ? (int) $productData['category_id'] : null;
            $categoryIds = $this->resolveCategoryIds($request, $primaryId);
            $product->syncCategories($categoryIds, $primaryId);

            if ($request->has('prices')) {
                $product->prices()->create($this->filterPriceData($request->input('prices')));
            }
            if ($request->has('images')) {
                $this->storeImages($product, $request->input('images', []), $request, 'images');
            }
            if ($request->filled('variants')) {
                $this->storeVariants($product, $request->input('variants', []), $request);
                $this->syncProductStock($product);
            } else {
                Stock::change($product->id, null, (int) ($validated['stock_quantity'] ?? 0), ShopStockMovement::OPENING, WarehouseAccess::home($request));
            }
            DB::commit();
            $this->deleteFiles($this->oldFiles);

            $product->refresh()->load($this->defaultRelations());
            $this->logAction($request, ShopLog::class, 'create', 'ShopProduct', "Created product: {$product->name}", $product->id, 'ShopProduct');

            return $this->respond(new ShopProductResource($product), 201);

        } catch (MediaFileException $e) {
            return $this->refuseImage($e);
        } catch (\Exception $e) {
            DB::rollBack();
            $this->deleteFiles($this->newFiles);
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopProduct', "Product creation failed: " . $e->getMessage());
            return response()->json(['message' => 'Product creation failed.'], 500);
        }
    }

    /**
     * @description Takes the whole save back when an image cannot be read.
     * @param MediaFileException $e What is wrong with it.
     * @return JsonResponse 422 {error_code, errors}
     */
    private function refuseImage(MediaFileException $e): JsonResponse
    {
        DB::rollBack();
        $this->deleteFiles($this->newFiles);

        return response()->json(['message' => $e->getMessage(), 'error_code' => $e->errorCode, 'errors' => [$e->field => [$e->getMessage()]]], 422);
    }

    /**
     * @description Copies a product (ProductCopy): the same goods in another version are not typed again. The copy is switched off, without pieces, codes
     *   and a sale.
     * @param Request $request Current request.
     * @param int|string $id Product.
     * @return JsonResponse 201 the copy | 404.
     */
    public function copy(Request $request, $id): JsonResponse
    {
        $copy = ProductCopy::of(ShopProduct::findOrFail($id));
        $this->logAction($request, ShopLog::class, 'create', 'ShopProduct', "Created product: {$copy->name} (a copy of ID {$id})", $copy->id, 'ShopProduct');

        return $this->respond(new ShopProductResource($copy->load($this->defaultRelations())), 201);
    }

    /**
     * Returns details of a specific product.
     */
    public function show($id): JsonResponse
    {
        $product = ShopProduct::with([...$this->defaultRelations(), 'deletedVariants'])->findOrFail($id);
        return $this->respond(new ShopProductResource($product));
    }

    /**
     * Updates an existing product and its related associations - as one whole. The stock changes only
     * by the difference sent in `stock_change` (changeStock()).
     */
    public function update(UpdateShopProductRequest $request, $id): JsonResponse
    {
        $product = ShopProduct::findOrFail($id);

        try {
            DB::beginTransaction();
            // Two forms at once: the later one must not quietly undo the change of the other person.
            ShopProduct::whereKey($id)->lockForUpdate()->first();
            if ($request->filled('edit_version') && $request->input('edit_version') !== $product->editVersion()) {
                DB::rollBack();

                return response()->json(['message' => 'Somebody changed the product meanwhile.', 'error_code' => self::CHANGED], 409);
            }
            $validated  = Arr::except($request->validated(), 'edit_version');
            // The stock first: when it cannot be changed, nothing else is.
            $this->changeStock($product, $validated);
            $simple = !$product->variants()->exists();
            if ($simple && !empty($validated['variants']) && !$request->boolean('split_confirmed')) {
                $left = (int) ShopProduct::whereKey($id)->value('stock_quantity') - (int) array_sum(array_column($validated['variants'], 'stock_quantity'));
                if ($left > 0) {
                    DB::rollBack();
                    return response()->json(['message' => 'The variants do not take all the pieces of the product.', 'error_code' => self::SPLIT, 'pieces' => $left], 409);
                }
            }
            $updateData = collect($validated)
                ->except(['prices', 'images', 'variants', 'delete_images', 'delete_variants', 'category_ids', 'stock_change', 'split_confirmed', 'orders_variant'])
                ->toArray();

            $sendsCategory = array_key_exists('category_id', $updateData);
            if ($sendsCategory && empty($updateData['category_id'])) {
                $updateData['is_active'] = false;
            }

            $product->update(array_key_exists('manufacturer_id', $updateData) ? $this->madeByTheShop($updateData) : $updateData);

            $primaryId = $sendsCategory
                ? (!empty($updateData['category_id']) ? (int) $updateData['category_id'] : null)
                : ($product->category_id ? (int) $product->category_id : null);
            $categoryIds = $this->resolveCategoryIds($request, $primaryId);
            $product->syncCategories($categoryIds, $primaryId);

            if ($request->has('prices')) {
                $product->prices()->updateOrCreate(
                    ['product_id' => $product->id, 'variant_id' => null],
                    $this->filterPriceData($request->input('prices'))
                );
            }

            if ($request->has('delete_images')) {
                $this->deleteImages($product, $request->input('delete_images'));
            }
            if ($request->has('images')) {
                $this->storeImages($product, $request->input('images', []), $request, 'images');
            }
            if ($request->has('delete_variants')) {
                $variantsToDelete = $product->variants()->whereIn('id', $request->delete_variants)->get();
                foreach ($variantsToDelete as $variant) {
                    Stock::deleteVariant($variant); // its prices and images stay - it can be restored
                }
            }
            if ($request->has('variants')) {
                $this->updateVariants($product, $request->input('variants', []), $request);
                $variants = $product->variants()->orderBy('id')->pluck('id');
                if ($simple && $variants->isNotEmpty()) {
                    Stock::giveLinesToVariant($product->id, (int) $variants->get((int) ($validated['orders_variant'] ?? 0), $variants->first()));
                }
            }

            // Stock of a product with variants = sum of the variants; a product without
            // variants keeps its own stock_quantity.
            if ($request->has('variants') || $request->has('delete_variants') || $product->variants()->exists()) {
                $this->syncProductStock($product);
            }
            DB::commit();
            $this->deleteFiles($this->oldFiles);

            $product->refresh()->load($this->defaultRelations());
            $this->logAction($request, ShopLog::class, 'update', 'ShopProduct', "Updated product: {$product->name}", $product->id, 'ShopProduct');

            return $this->respond(new ShopProductResource($product));

        } catch (InsufficientStockException $e) {
            DB::rollBack();
            $this->deleteFiles($this->newFiles);
            return $e->toResponse();
        } catch (MediaFileException $e) {
            return $this->refuseImage($e);
        } catch (\Exception $e) {
            DB::rollBack();
            $this->deleteFiles($this->newFiles);
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopProduct', "Update failed for ID {$id}: " . $e->getMessage(), (int) $id, 'ShopProduct');
            return response()->json(['message' => 'Update failed.'], 500);
        }
    }

    /**
     * @description Goods without a manufacturer in an e-shop that sells only what it makes: the shop itself is the manufacturer.
     * @param array<string, mixed> $data Data of the product.
     * @return array<string, mixed>
     */
    private function madeByTheShop(array $data): array
    {
        return empty($data['manufacturer_id']) && empty($data['gpsr_exempt']) && !ShopFeatures::on(ShopFeatures::MANUFACTURERS)
            ? ['manufacturer_id' => ShopManufacturer::own()->id] + $data
            : $data;
    }

    /**
     * Efficiently updates the category mapping for a product.
     */
    public function updateCategory(Request $request, $id): JsonResponse
    {
        $request->validate([
            'category_id'    => 'nullable|integer|exists:shop_categories,id',
            'category_ids'   => 'nullable|array',
            'category_ids.*' => 'integer|exists:shop_categories,id',
        ]);

        $product = ShopProduct::findOrFail($id);

        try {
            $primaryId   = $request->input('category_id') ? (int) $request->input('category_id') : null;
            $categoryIds = $this->resolveCategoryIds($request, $primaryId);
            // Not told which one is the main one: it stays, unless the product left it.
            $primaryId ??= in_array($product->category_id, $categoryIds, true) ? $product->category_id : ($categoryIds[0] ?? null);

            $product->syncCategories($categoryIds, $primaryId);

            $this->logAction($request, ShopLog::class, 'update', 'ShopProduct', "Quick update of product categories", $product->id, 'ShopProduct');

            $product->load($this->defaultRelations());
            return $this->respond(new ShopProductResource($product));

        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopProduct', "Quick category update failed for ID {$id}: " . $e->getMessage(), (int) $id, 'ShopProduct');
            return response()->json(['message' => 'Category update failed.'], 500);
        }
    }

    /**
     * Deletes a product, supporting both soft and hard delete modes.
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        $forceDelete = filter_var($request->input('force_delete', false), FILTER_VALIDATE_BOOLEAN);
        $product     = ShopProduct::withTrashed()->findOrFail($id);

        if ($forceDelete && $product->orderItems()->exists()) {
            return response()->json(['message' => 'A sold product must be kept.', 'error_code' => self::SOLD], 422);
        }

        try {
            $forceDelete ? $this->deleteForGood($product) : $product->delete();

            $this->logAction($request, ShopLog::class, $forceDelete ? 'hard_delete' : 'soft_delete', 'ShopProduct', "Deleted product ID: $id", (int) $id, 'ShopProduct');
            return response()->json(null, 204);

        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopProduct', "Product deletion failed for ID {$id}: " . $e->getMessage(), (int) $id, 'ShopProduct');
            return response()->json(['message' => 'Product deletion failed.'], 500);
        }
    }

    /**
     * Restores a soft-deleted product.
     */
    public function restore(Request $request, $id): JsonResponse
    {
        $product = ShopProduct::withTrashed()->findOrFail($id);

        try {
            $freed = DB::transaction(function () use ($product): array {
                $product->restore();

                return Ean::release($product, $product->variants()->get());
            });
            $product->load($this->defaultRelations());
            $product->setAttribute('ean_removed', $freed);
            $this->logAction($request, ShopLog::class, 'restore', 'ShopProduct', "Restored product ID: $id", (int) $id, 'ShopProduct');
            return $this->respond(new ShopProductResource($product));
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopProduct', "Restore failed for ID {$id}: " . $e->getMessage(), (int) $id, 'ShopProduct');
            return response()->json(['message' => 'Product restore failed.'], 500);
        }
    }

    /**
     * @description Deletes a product for good with its variants, prices and images; the files go only after the database agreed.
     * @param ShopProduct $product Product that is in no order.
     * @return void
     */
    private function deleteForGood(ShopProduct $product): void
    {
        $files = ShopProductImage::where('product_id', $product->id)->pluck('image_path')->all();
        $downloads = ProductExtras::paths($product->id);
        DB::transaction(function () use ($product): void {
            $product->variants()->withTrashed()->get()->each(fn (ShopProductVariant $variant) => $variant->forceDelete());
            $product->prices()->delete();
            $product->forceDelete();
        });
        $this->deleteFiles($files);
        ProductExtras::deleteFiles($downloads);
    }

    /**
     * @description Removes image files from the public disk.
     * @param array<int, string> $files File names.
     * @return void
     */
    private function deleteFiles(array $files): void
    {
        Storage::disk('public')->delete(array_map(fn (string $file) => 'products/' . $file, array_filter($files)));
    }

    /**
     * @description A deleted variant back with its prices, images and pieces.
     * @param Request $request Current request.
     * @param int|string $id Product.
     * @param int|string $variantId Its deleted variant.
     * @return JsonResponse 200 the variant | 404 not deleted / of another product.
     */
    public function restoreVariant(Request $request, $id, $variantId): JsonResponse
    {
        $variant = ShopProduct::findOrFail($id)->variants()->onlyTrashed()->findOrFail($variantId);
        $freed = DB::transaction(function () use ($variant): array {
            Stock::restoreVariant($variant);

            return Ean::release(null, collect([$variant]));
        });
        $variant->refresh()->setAttribute('ean_removed', $freed);
        $this->logAction($request, ShopLog::class, 'restore', 'ShopProduct', "Restored variant ID: {$variant->id} of product ID: {$id}", (int) $id, 'ShopProduct');

        return $this->respond(new ShopProductVariantResource($variant->load(['images', 'prices', ...ShopProductVariant::OPTIONS])));
    }

    /**
     * Clears all soft-deleted items from the database permanently.
     */
    public function forceDeleteAllTrashed(Request $request): JsonResponse
    {
        try {
            // Goods of some order stay in the trash - the orders are accounting documents.
            $products = ShopProduct::onlyTrashed()->whereDoesntHave('orderItems')->get();
            $products->each(fn (ShopProduct $product) => $this->deleteForGood($product));
            $kept = ShopProduct::onlyTrashed()->count();
            $count = $products->count();

            $this->logAction($request, ShopLog::class, 'force_delete_all', 'ShopProduct', "Emptied product trash. Count: $count, kept (sold): $kept");
            if ($kept > 0) {
                return $this->respond(['deleted_count' => $count, 'skipped_count' => $kept], 200, [], "{$count} products deleted, {$kept} kept because they are in orders.");
            }
            return response()->json(null, 204);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopProduct', "Emptying trash failed: " . $e->getMessage());
            return response()->json(['message' => 'Emptying trash failed.'], 500);
        }
    }

    /**
     * @description Goods of the e-shop (ShopProduct::onSale()): search in the names, descriptions and codes (variants too), a category
     *   with everything under it, the price from - to and sorting by the shown price (ListPrice).
     * @param Request $request {ids?: "3,7", search?, category?: address or id, price_from?, price_to?, sort_by?: created_at|name|price, sort_direction?, currency?, per_page?}
     * @return JsonResponse Page of the products with `list_price` and `price_from`.
     */
    public function publicIndex(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->input('per_page', 20), 1), 100);
        $currency = Currencies::of($request);
        $query = $this->offered($request)->with(['primaryImage', 'category', 'categories', 'prices']);
        ListPrice::select($query, $currency);
        $price = ListPrice::sql($query, $currency);

        // Favourite goods of the visitor.
        if ($request->filled('ids')) {
            $query->whereKey($this->idsOf($request, 'ids'));
        }
        if ($ids = $this->chosenValues($request)) {
            $values = ShopAttributeValue::whereKey($ids)->get();
            // Unknown values find nothing, not everything.
            $values->isEmpty() ? $query->whereRaw('1 = 0') : $query->whereHas('variants', fn ($v) => $v->withValues($values));
        }
        foreach (['price_from' => '>=', 'price_to' => '<='] as $field => $operator) {
            if ($request->filled($field)) {
                $query->whereRaw("{$price} {$operator} CAST(? AS DECIMAL(12,2))", [(float) $request->input($field)]);
            }
        }

        if (RequestText::of($request, 'sort_by') === 'price') {
            $query->orderByRaw($price . (strtolower(RequestText::of($request, 'sort_direction')) === 'desc' ? ' desc' : ' asc'))->orderByDesc('shop_products.id');
        } elseif (RequestText::of($request, 'sort_by') === 'name' && ($lang = ShopLanguage::of($request)) !== ShopLanguage::PRIMARY) {
            // By the shown names.
            $query->orderByRaw('COALESCE(' . ShopProduct::translationSql('name', $lang) . ', shop_products.name)' . (strtolower(RequestText::of($request, 'sort_direction')) === 'desc' ? ' desc' : ' asc'));
        } elseif (RequestText::of($request, 'sort_by') === 'match' && ($search = RequestText::of($request, 'search')) !== '') {
            $this->sortByMatch($query, $search, ShopLanguage::of($request));
        } else {
            $this->applySorting($query, $request, 'created_at', 'desc');
        }

        $products = $query->paginate($perPage);
        $this->asCards($products->getCollection(), $currency);

        // The present address of the asked category: a link may hold an older one, or one of a category that is gone (null).
        $asked = RequestText::of($request, 'category');
        $category = $asked === '' ? null : ShopCategory::bySlugOrId($asked);

        return $this->respondPaginated($products, ShopProductResource::class, $asked === '' ? [] : ['category' => $category && in_array($category->id, ShopCategory::shownIds(), true) ? $category->slug : null]);
    }

    /**
     * @description Adds what a card of the catalogue shows: the discount and the contents of the shown (lowest) price - it may be the one of a variant - and the average of the reviews.
     * @param \Illuminate\Database\Eloquent\Collection $products Goods with ListPrice::select().
     * @param string $currency Currency.
     * @return \Illuminate\Database\Eloquent\Collection
     */
    private function asCards($products, string $currency)
    {
        $reviews = Reviews::summary($products->modelKeys());

        return $products->load('variants.prices')->each(fn (ShopProduct $product) => $product->setAttribute('list_contents', $product->shownContents($currency))->setAttribute('list_sale', $product->shownDiscount($currency))
            ->setAttribute('list_reviews', $reviews[$product->id] ?? null)->unsetRelation('variants'));
    }

    /**
     * @description Related goods that are offered now, as cards of the catalogue in the order of the administrator.
     * @param Request $request {currency?, lang?}.
     * @param int $productId Product.
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection|null Null = none.
     */
    private function relatedCards(Request $request, int $productId)
    {
        $ids = ProductExtras::relatedIds($productId);
        if (!$ids) {
            return null;
        }
        $currency = Currencies::of($request);
        $query = $this->offered($request)->whereKey($ids)->with(['primaryImage', 'category', 'categories', 'prices']);
        ListPrice::select($query, $currency);
        $cards = $this->asCards($query->get(), $currency)->sortBy(fn (ShopProduct $product) => array_search($product->id, $ids, true))->values();

        return $cards->isEmpty() ? null : ShopProductResource::collection($cards);
    }

    /**
     * @description Attributes the goods can be filtered by: only values of the offered goods of the category and the search; an attribute
     *   with one value has nothing to choose from (unless it is chosen).
     * @param Request $request {category?, search?, values?, currency?, lang?}.
     * @return JsonResponse 200 [{id, name, values: [{id, name}]}]
     */
    public function publicAttributes(Request $request): JsonResponse
    {
        $used = [];
        foreach (ShopProductVariant::VALUE_FIELDS as $field) {
            $used = [...$used, ...ShopProductVariant::whereIn('product_id', $this->offered($request)->select('shop_products.id'))->whereNotNull($field)->distinct()->pluck($field)->all()];
        }
        $chosen = $this->chosenValues($request);
        $lang = ShopLanguage::of($request);

        return $this->respond(ShopAttribute::with(['values' => fn ($q) => $q->whereKey(array_unique($used))])->orderBy('id')->get()
            ->filter(fn (ShopAttribute $attribute) => $attribute->values->count() > 1 || $attribute->values->whereIn('id', $chosen)->isNotEmpty())
            ->map(fn (ShopAttribute $attribute) => [
                'id'     => $attribute->id,
                'name'   => $attribute->textIn('name', $lang),
                'values' => $attribute->values->map(fn (ShopAttributeValue $value) => ['id' => $value->id, 'name' => $value->textIn('name', $lang)])->all(),
            ])->values()->all());
    }

    /**
     * @description Goods the e-shop offers for the category and the search of the visitor, in his currency.
     * @param Request $request {category?, search?, currency?, lang?}.
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function offered(Request $request)
    {
        $currency = Currencies::of($request);
        $query = ShopProduct::onSale()
            // What has no price in the currency is not offered in it.
            ->when($currency !== Currencies::BASE, fn ($q) => $q->whereHas('prices', fn ($p) => $p->whereNotNull("currency_prices->{$currency}")));
        $lang = ShopLanguage::of($request);
        WordSearch::apply($query, RequestText::of($request, 'search'), $this->searchedPlaces($lang, ['name', 'description'], true));
        if ($address = RequestText::of($request, 'category')) {
            $category = ShopCategory::bySlugOrId($address)?->id ?? 0;
            $query->whereHas('categories', fn ($q) => $q->whereIn('shop_categories.id', array_intersect(ShopCategory::withDescendants($category), ShopCategory::shownIds())));
        }

        return $query;
    }

    /**
     * @description Where one word of a visitor is looked for (WordSearch::apply()): the chosen texts, the codes and, when asked, the variants.
     * @param string $lang Language of the page.
     * @param array<int, string> $fields Texts of the product: name, description.
     * @param bool $variants Also in the names and codes of the variants.
     * @return \Closure
     */
    private function searchedPlaces(string $lang, array $fields, bool $variants): \Closure
    {
        return function ($q, string $word) use ($lang, $fields, $variants): void {
            $texts = array_map(fn (string $field) => "shop_products.{$field}", $fields);
            if ($lang !== ShopLanguage::PRIMARY) {
                $texts = [...$texts, ...array_map(fn (string $field) => ShopProduct::translationSql($field, $lang), $fields)];
            }
            $forms = WordSearch::beginnings($word, $lang);
            $this->findWord($q, [...$texts, 'shop_products.sku', 'shop_products.ean'], $texts, $word, $forms);
            if ($variants) {
                $q->orWhereHas('variants', fn ($v) => $v->where(fn ($w) => $this->findWord($w, ['variant_name', 'sku_variant', 'ean'], ['variant_name'], $word, $forms)));
            }
        };
    }

    /**
     * @description The best matches first: every word in the name or a code, then with the help of the variants, the ones found only by the
     *   description last; the newest first among the equal.
     * @param \Illuminate\Database\Eloquent\Builder $query The goods found.
     * @param string $search Typed text.
     * @param string $lang Language of the page.
     * @return void
     */
    private function sortByMatch($query, string $search, string $lang): void
    {
        foreach ([false, true] as $variants) {
            // Counts the row itself: 1 = it matches this way. The conditions read the columns of the outer query.
            $match = ShopProduct::withoutGlobalScopes()->from('shop_products as matched')->toBase()->selectRaw('COUNT(*)')->whereColumn('matched.id', 'shop_products.id');
            $conditions = ShopProduct::withoutGlobalScopes();
            WordSearch::apply($conditions, $search, $this->searchedPlaces($lang, ['name'], $variants));
            $query->orderByDesc($match->addNestedWhereQuery($conditions->getQuery()));
        }
        $query->orderByDesc('shop_products.created_at')->orderByDesc('shop_products.id');
    }

    /**
     * @description Values of the attributes the visitor chose ("3,7").
     * @param Request $request {values?}.
     * @return array<int, int> At most 50 ids.
     */
    private function chosenValues(Request $request): array
    {
        return $this->idsOf($request, 'values');
    }

    /**
     * @description Ids of a list ("3,7") of a request.
     * @param Request $request Request.
     * @param string $field Its name.
     * @return array<int, int> At most 50.
     */
    private function idsOf(Request $request, string $field): array
    {
        $ids = array_filter(explode(',', RequestText::of($request, $field)), fn (string $id) => ctype_digit($id) && strlen($id) < 10);

        return array_slice(array_values(array_unique(array_map('intval', $ids))), 0, 50);
    }

    /**
     * @description Conditions "the text is in a translated field".
     * @param \Illuminate\Database\Eloquent\Builder $query Its own group of conditions.
     * @param array<int, string> $fields Fields of ShopProduct::TRANSLATED.
     * @param string $search Searched text.
     * @param array<int, string> $languages Languages, [] = nothing is found.
     * @return void
     */
    private function searchTranslations($query, array $fields, string $search, array $languages): void
    {
        $query->whereRaw('1 = 0');
        foreach ($languages as $lang) {
            foreach ($fields as $field) {
                $query->orWhereRaw(Like::sql(ShopProduct::translationSql($field, $lang)), [Like::pattern($search)]);
            }
        }
    }

    /**
     * @description Conditions "the word is somewhere in the columns, or a word of the texts begins with another form of it".
     * @param \Illuminate\Contracts\Database\Query\Builder $query Its own group of conditions.
     * @param array<int, string> $columns SQL of the columns (names of the code, never input).
     * @param array<int, string> $texts Those of them with words.
     * @param string $word Searched word.
     * @param array<int, string> $beginnings WordSearch::beginnings().
     * @return void
     */
    private function findWord($query, array $columns, array $texts, string $word, array $beginnings): void
    {
        foreach ($columns as $column) {
            $query->orWhereRaw(Like::sql($column), [Like::pattern($word)]);
        }
        foreach ($beginnings as $beginning) {
            foreach ($texts as $column) {
                $query->orWhereRaw(Like::sql($column), ["{$beginning}%"])->orWhereRaw(Like::sql($column), ["% {$beginning}%"]);
            }
        }
    }

    /**
     * @description Detail of goods on sale by its address, else by its id (a book "1984" is found by its address first), else by an address it had before.
     * @param Request $request {currency?, lang?}.
     * @param string $slugOrId Address or id.
     * @return JsonResponse 200 with `meta` {pickup_stores?, parameters?, downloads?, related?, reviews?: {average, count}} | 404 unknown or not on sale.
     */
    public function publicShow(Request $request, $slugOrId): JsonResponse
    {
        $query = fn () => ShopProduct::onSale()->with([
            'category', 'categories', 'prices', 'manufacturer',
            'images'   => fn($q) => $q->orderBy('sort_order'),
            'variants' => fn($q) => $q->with(['images', 'prices', ...ShopProductVariant::OPTIONS]),
        ]);

        $product = $query()->where('slug', $slugOrId)->first() ?? (ctype_digit((string) $slugOrId) ? $query()->find($slugOrId) : null)
            // An address from before: the page moves to the present one (the `slug` of the answer).
            ?? $query()->find(ShopProduct::idByOldSlug((string) $slugOrId));

        if (! $product) {
            return response()->json(['message' => 'Product not found or not active.'], 404);
        }

        // Only what the e-shop uses and the goods have; stores = the ones with the pickup and whether the goods are there.
        return $this->respond(new ShopProductResource($product), 200, array_filter([
            'pickup_stores' => PickupStores::forProduct($product),
            'related'       => $this->relatedCards($request, $product->id),
            'reviews'       => Reviews::summary([$product->id])[$product->id] ?? null,
        ]) + ProductExtras::shown($product, ShopLanguage::of($request)));
    }

    /**
     * Defines the default relations to load for standard product responses.
     */
    private function defaultRelations(): array
    {
        return [
            'category', 'categories', 'supplier', 'manufacturer', 'primaryImage', 'images', 'prices',
            'variants' => fn($q) => $q->with(['images', 'prices', ...ShopProductVariant::OPTIONS]),
        ];
    }

    /**
     * Resolves category IDs, ensuring the primary category is included in the set.
     */
    private function resolveCategoryIds(Request $request, ?int $primaryId): array
    {
        if ($request->has('category_ids')) {
            $ids = array_map('intval', (array) $request->input('category_ids', []));
            if ($primaryId && ! in_array($primaryId, $ids, true)) {
                $ids[] = $primaryId;
            }
            return array_values(array_unique(array_filter($ids)));
        }

        $productId   = $request->route('product') ?: $request->route('id');
        $existingIds = [];

        if ($productId) {
            $existingIds = DB::table('shop_product_categories')
                ->where('product_id', $productId)
                ->pluck('category_id')
                ->map(fn($id) => (int) $id)
                ->toArray();
        }

        if ($primaryId) {
            $existingIds[] = $primaryId;
        }

        return array_values(array_unique(array_filter($existingIds)));
    }

    /**
     * @description Keeps only the validated price fields; anything else sent in `prices` is dropped. The price without VAT is
     *   calculated here, so it always belongs to the price with VAT and the rate. A sale is changed only when it was sent. The purchase price only from those who see it.
     * @param array $prices Raw `prices` object of a product or variant.
     * @return array Price attributes for ShopProductPrice.
     */
    private function filterPriceData(array $prices): array
    {
        // The days of the sale belong to the product, its variants have them too.
        $sale = array_filter([$prices['sale_price_eur'] ?? null, ...($prices['sale_currency_prices'] ?? [])], fn ($price) => $price !== null && $price !== '') !== [];
        $days = $sale ? (array) request()->input('prices') : [];
        $dates = array_key_exists('sale_price_eur', $prices) ? [
            'sale_price_eur'       => ($prices['sale_price_eur'] ?? '') === '' ? null : $prices['sale_price_eur'],
            'sale_currency_prices' => $prices['sale_currency_prices'] ?? null,
            'sale_from'            => AppTime::installationDay($days['sale_from'] ?? null),
            'sale_to'              => AppTime::installationDay($days['sale_to'] ?? null, true)?->addSecond(),
        ] : [];
        $prices = $dates + array_intersect_key($prices, array_flip(['vat_rate', 'price_eur_with_vat', 'currency_prices', ...(PurchasePrices::visibleTo(request()) ? ['cost_price_eur'] : [])]));

        return $prices + ['price_eur_without_vat' => round((float) ($prices['price_eur_with_vat'] ?? 0) / (1 + (float) ($prices['vat_rate'] ?? 0) / 100), 2)];
    }

    /**
     * @description Moves the stock of the edited product and of its stored variants by the
     *   differences the administrator entered. The form never sends the whole number: pieces sold
     *   since the form was opened would come back (shop audit 2026-12-24, W-02).
     * @param ShopProduct $product The edited product.
     * @param array<string, mixed> $validated Validated data (stock_change, variants.*.{id, stock_change}).
     * @return void
     * @throws InsufficientStockException When more pieces should be taken than there are.
     * @note A product with variants has no stock of its own (the sum of the variants) - its own
     *   stock_change is ignored; a variant of another product too (IDOR, see header).
     */
    private function changeStock(ShopProduct $product, array $validated): void
    {
        $variantIds = $product->variants()->pluck('id')->all();
        $place = WarehouseAccess::home(request());
        if (!$variantIds) {
            Stock::change($product->id, null, (int) ($validated['stock_change'] ?? 0), ShopStockMovement::CORRECTION, $place);
        }
        foreach ($validated['variants'] ?? [] as $variant) {
            if (in_array((int) ($variant['id'] ?? 0), $variantIds, true)) {
                Stock::change($product->id, (int) $variant['id'], (int) ($variant['stock_change'] ?? 0), ShopStockMovement::CORRECTION, $place);
            }
        }
    }

    /**
     * @description Stores the images of a product or a variant: a new file as a new image, a new file
     *   of an existing image in its place, and without a file the alt text, the order and the primary
     *   flag of an existing image (only the sent ones).
     * @param ShopProduct $product Owner product.
     * @param array<int|string, array<string, mixed>> $images Image data {id?, alt_text, sort_order, is_primary, variant_id?}.
     * @param Request $request Request with the files.
     * @param string $prefix Path of the images in the request.
     * @return void
     */
    private function storeImages(ShopProduct $product, array $images, Request $request, string $prefix = 'images'): void
    {
        foreach ($images as $index => $imageData) {
            if (! empty($imageData['id']) && ! $request->hasFile("{$prefix}.{$index}.file")) {
                // Only images of THIS product (IDOR, see header).
                $stored = ShopProductImage::where('product_id', $product->id)->find($imageData['id']);
                $stored?->update(array_filter([
                    'alt_text'   => array_key_exists('alt_text', $imageData) ? ($imageData['alt_text'] ?? $product->name) : null,
                    'sort_order' => $imageData['sort_order'] ?? null,
                    'is_primary' => array_key_exists('is_primary', $imageData) ? filter_var($imageData['is_primary'], FILTER_VALIDATE_BOOLEAN) : null,
                ], fn ($value) => $value !== null));
                continue;
            }
            $file = $request->file("{$prefix}.{$index}.file");
            if (! $file || ! $file->isValid()) {
                continue;
            }

            // Replacing an existing image: only images of THIS product (IDOR, see header).
            $oldImage = null;
            if (! empty($imageData['id'])) {
                $oldImage = ShopProductImage::where('product_id', $product->id)->find($imageData['id']);
                if (! $oldImage) {
                    continue;
                }
            }

            // Always written anew by us: a WebP without the hidden data of the photo, whatever the client called the file.
            $fileName = ProductImages::store($file, "{$prefix}.{$index}.file");
            $this->newFiles[] = $fileName;

            if ($oldImage) {
                $this->oldFiles[] = $oldImage->image_path;
                $oldImage->update([
                    'image_path' => $fileName,
                    'alt_text'   => $imageData['alt_text']   ?? $product->name,
                    'sort_order' => $imageData['sort_order'] ?? $index,
                    'is_primary' => filter_var($imageData['is_primary'] ?? false, FILTER_VALIDATE_BOOLEAN),
                ]);
            } else {
                ShopProductImage::create([
                    'product_id' => $product->id,
                    'variant_id' => $imageData['variant_id'] ?? null,
                    'image_path' => $fileName,
                    'alt_text'   => $imageData['alt_text']   ?? $product->name,
                    'is_primary' => filter_var($imageData['is_primary'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'sort_order' => $imageData['sort_order'] ?? $index,
                ]);
            }
        }
    }

    /**
     * @description Removes images of the product (file + row); ids of other products'
     *   images are ignored (IDOR, see header).
     * @param ShopProduct $product Owner product.
     * @param array $imageIds Image ids to delete.
     * @return void
     */
    private function deleteImages(ShopProduct $product, array $imageIds): void
    {
        $images = ShopProductImage::where('product_id', $product->id)->whereIn('id', $imageIds)->get();
        foreach ($images as $image) {
            $this->oldFiles[] = $image->image_path;
            $image->delete();
        }
    }

    /**
     * Creates new variants for a product and associates them with prices and images.
     */
    private function storeVariants(ShopProduct $product, array $variants, ?Request $request = null): void
    {
        Stock::splitToVariants($product);
        foreach ($variants as $idx => $variantData) {
            $variant = ShopProductVariant::create([
                'product_id'        => $product->id,
                'variant_name'      => $variantData['variant_name'],
                ...VariantValues::columns($variantData),
                'sku_variant'       => $variantData['sku_variant']       ?? null,
                ...Arr::only($variantData, ['ean']),
                'stock_warning_level' => $variantData['stock_warning_level'] ?? null,
                'supplier_code'     => $variantData['supplier_code'] ?? null,
                'weight'            => $variantData['weight'] ?? null,
                'unit_quantity'     => $variantData['unit_quantity'] ?? null,
                'translations'      => $variantData['translations'] ?? null,
            ]);
            Stock::change($product->id, $variant->id, (int) ($variantData['stock_quantity'] ?? 0), ShopStockMovement::OPENING, WarehouseAccess::home($request ?? request()));

            if (isset($variantData['prices']) && is_array($variantData['prices'])) {
                $prices = $this->filterPriceData($variantData['prices']);
                $variant->prices()->create(array_merge($prices, ['product_id' => $product->id]));
            }

            if (isset($variantData['images']) && is_array($variantData['images']) && $request) {
                $variantImages = array_map(fn($img) => array_merge($img, ['variant_id' => $variant->id]), $variantData['images']);
                $this->storeImages($product, $variantImages, $request, "variants.{$idx}.images");
            }
        }
    }

    /**
     * Updates existing product variants, including nested prices and images; their stock moves in
     * changeStock().
     */
    private function updateVariants(ShopProduct $product, array $variants, Request $request): void
    {
        foreach ($variants as $idx => $variantData) {
            if (isset($variantData['id']) && $variantData['id'] > 0) {
                // Only variants of THIS product (IDOR, see header) - a foreign id is skipped.
                $variant = $product->variants()->find($variantData['id']);
                if (! $variant) {
                    continue;
                }
                $variant->update([
                    'variant_name'      => $variantData['variant_name'],
                ...VariantValues::columns($variantData),
                    'sku_variant'       => $variantData['sku_variant']       ?? null,
                    ...Arr::only($variantData, ['ean']),
                ] + \Illuminate\Support\Arr::only($variantData, ['supplier_code', 'stock_warning_level', 'weight', 'unit_quantity', 'translations']));

                if (isset($variantData['prices']) && is_array($variantData['prices'])) {
                    $prices = $this->filterPriceData($variantData['prices']);
                    $variant->prices()->updateOrCreate(
                        ['variant_id' => $variant->id],
                        array_merge($prices, ['product_id' => $product->id])
                    );
                }

                if (isset($variantData['delete_images']) && is_array($variantData['delete_images'])) {
                    $this->deleteImages($product, $variantData['delete_images']);
                }

                if (isset($variantData['images']) && is_array($variantData['images'])) {
                    $variantImages = array_map(fn($img) => array_merge($img, ['variant_id' => $variant->id]), $variantData['images']);
                    $this->storeImages($product, $variantImages, $request, "variants.{$idx}.images");
                }
            } else {
                // Under its own index - its image files are read by it.
                $this->storeVariants($product, [$idx => $variantData], $request);
            }
        }
    }

    /**
     * Syncs the total stock quantity of a product based on its variants.
     */
    private function syncProductStock(ShopProduct $product): void
    {
        $totalStock = ShopProductVariant::where('product_id', $product->id)
            ->whereNull('deleted_at')
            ->sum('stock_quantity');
        $product->update(['stock_quantity' => $totalStock]);
    }
}
