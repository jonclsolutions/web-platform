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
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductImage;
use App\Apps\Shop\Models\ShopProductVariant;
use App\Apps\Shop\Models\ShopProductPrice;
use App\Apps\Shop\Support\Currencies;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Http\Resources\ShopProductResource;
use App\Apps\Shop\Http\Requests\ShopProduct\StoreShopProductRequest;
use App\Apps\Shop\Http\Requests\ShopProduct\UpdateShopProductRequest;
use App\Apps\Shop\Support\InsufficientStockException;
use App\Apps\Shop\Support\Stock;
use App\Traits\LogsActivity;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Traits\AppliesSafeSorting;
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

    /**
     * @description Extensions a stored product image may get - the extension is taken from the
     *   content of the upload (guessExtension()), never from the client's file name: the public
     *   disk is served from the application's origin, where a `.html` / `.js` name would turn an
     *   uploaded file into a page or a script.
     */
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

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
            'variants' => fn($q) => $q->with(['images', 'prices']),
        ]);

        $onlyTrashed ? $query->onlyTrashed() : $query->withoutTrashed();

        if ($s = $request->input('search')) {
            $query->where(fn($q) => $q
                ->whereRaw(Like::sql('name'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('name_en'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('slug'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('sku'), [Like::pattern((string) $s)])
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
        Log::info('ShopProduct Store started');

        try {
            $validated   = $request->validated();
            $productData = collect($validated)->except(['prices', 'variants', 'images', 'category_ids'])->toArray();

            if (empty($productData['category_id'])) {
                $productData['is_active'] = false;
            }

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
            if ($request->has('variants')) {
                $this->storeVariants($product, $request->input('variants', []), $request);
                $this->syncProductStock($product);
            }

            $product->load($this->defaultRelations());
            $this->logAction($request, ShopLog::class, 'create', 'ShopProduct', "Created product: {$product->name}", $product->id, 'ShopProduct');

            return $this->respond(new ShopProductResource($product), 201);

        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopProduct', "Product creation failed: " . $e->getMessage());
            return response()->json(['message' => 'Product creation failed.'], 500);
        }
    }

    /**
     * Returns details of a specific product.
     */
    public function show($id): JsonResponse
    {
        $product = ShopProduct::with($this->defaultRelations())->findOrFail($id);
        return $this->respond(new ShopProductResource($product));
    }

    /**
     * Updates an existing product and its related associations - as one whole. The stock changes only
     * by the difference sent in `stock_change` (changeStock()).
     */
    public function update(UpdateShopProductRequest $request, $id): JsonResponse
    {
        Log::info('ShopProduct Update started', ['id' => $id]);
        $product = ShopProduct::findOrFail($id);

        try {
            DB::beginTransaction();
            $validated  = $request->validated();
            // The stock first: when it cannot be changed, nothing else is.
            $this->changeStock($product, $validated);
            $updateData = collect($validated)
                ->except(['prices', 'images', 'variants', 'delete_images', 'delete_variants', 'category_ids', 'stock_change'])
                ->toArray();

            $sendsCategory = array_key_exists('category_id', $updateData);
            if ($sendsCategory && empty($updateData['category_id'])) {
                $updateData['is_active'] = false;
            }

            $product->update($updateData);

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
                    $variant->prices()->delete();
                    $variant->delete();
                }
            }
            if ($request->has('variants')) {
                $this->updateVariants($product, $request->input('variants', []), $request);
            }

            // Stock of a product with variants = sum of the variants; a product without
            // variants keeps its own stock_quantity.
            if ($request->has('variants') || $request->has('delete_variants') || $product->variants()->exists()) {
                $this->syncProductStock($product);
            }
            DB::commit();
            $this->clearProductCache($product);

            $product->refresh()->load($this->defaultRelations());
            $this->logAction($request, ShopLog::class, 'update', 'ShopProduct', "Updated product: {$product->name}", $product->id, 'ShopProduct');

            return $this->respond(new ShopProductResource($product));

        } catch (InsufficientStockException $e) {
            DB::rollBack();
            return $e->toResponse();
        } catch (\Exception $e) {
            DB::rollBack();
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopProduct', "Update failed for ID {$id}: " . $e->getMessage(), (int) $id, 'ShopProduct');
            return response()->json(['message' => 'Update failed.'], 500);
        }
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

            $product->syncCategories($categoryIds, $primaryId);
            $this->clearProductCache($product);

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

        try {

            if ($forceDelete) {
                foreach ($product->images as $image) {
                    Storage::disk('public')->delete('products/' . $image->image_path);
                }
                foreach ($product->variants as $variant) {
                    foreach ($variant->images as $image) {
                        Storage::disk('public')->delete('products/' . $image->image_path);
                    }
                    $variant->prices()->delete();
                }
                $product->prices()->delete();
                $product->forceDelete();
            } else {
                $product->delete();
            }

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
            $product->restore();
            $product->load($this->defaultRelations());
            $this->logAction($request, ShopLog::class, 'restore', 'ShopProduct', "Restored product ID: $id", (int) $id, 'ShopProduct');
            return $this->respond(new ShopProductResource($product));
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopProduct', "Restore failed for ID {$id}: " . $e->getMessage(), (int) $id, 'ShopProduct');
            return response()->json(['message' => 'Product restore failed.'], 500);
        }
    }

    /**
     * Clears all soft-deleted items from the database permanently.
     */
    public function forceDeleteAllTrashed(Request $request): JsonResponse
    {
        try {
            $trashedProducts = ShopProduct::onlyTrashed()->with(['variants', 'images'])->get();
            $count = $trashedProducts->count();

            foreach ($trashedProducts as $product) {
                foreach ($product->images as $image) {
                    Storage::disk('public')->delete('products/' . $image->image_path);
                }
                foreach ($product->variants as $variant) {
                    foreach ($variant->images as $image) {
                        Storage::disk('public')->delete('products/' . $image->image_path);
                    }
                    $variant->prices()->delete();
                }
                $product->prices()->delete();
                $product->forceDelete();
            }

            $this->logAction($request, ShopLog::class, 'force_delete_all', 'ShopProduct', "Emptied product trash. Count: $count");
            return response()->json(null, 204);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopProduct', "Emptying trash failed: " . $e->getMessage());
            return response()->json(['message' => 'Emptying trash failed.'], 500);
        }
    }

    /**
     * Publicly accessible endpoint to browse active products.
     */
    public function publicIndex(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->input('per_page', 20), 1), 100);
        $currency = Currencies::of($request);
        // Price of the product in the currency: a column for EUR, else a key of the JSON prices.
        $price = $currency === Currencies::BASE ? 'price_eur_with_vat' : "currency_prices->{$currency}";
        $query = ShopProduct::active()->with(['primaryImage', 'category', 'categories', 'prices'])
            // What has no price in the currency is not offered in it.
            ->when($currency !== Currencies::BASE, fn ($q) => $q->whereHas('prices', fn ($p) => $p->whereNotNull($price)));

        if ($s = $request->input('search')) {
            $query->where(fn($q) => $q->whereRaw(Like::sql('name'), [Like::pattern((string) $s)])->orWhereRaw(Like::sql('name_en'), [Like::pattern((string) $s)])->orWhereRaw(Like::sql('description'), [Like::pattern((string) $s)]));
        }
        if ($request->filled('category_id')) {
            $query->inCategory((int) $request->input('category_id'));
        }
        if ($request->filled('price_from')) {
            $query->whereHas('prices', fn($q) => $q->where($price, '>=', (float) $request->input('price_from')));
        }
        if ($request->filled('price_to')) {
            $query->whereHas('prices', fn($q) => $q->where($price, '<=', (float) $request->input('price_to')));
        }

        $this->applySorting($query, $request, 'created_at', 'desc');
        $products = $query->paginate($perPage);

        return $this->respondPaginated($products, ShopProductResource::class);
    }

    /**
     * Retrieves details for a product by slug or ID for public storefront.
     */
    public function publicShow($slugOrId): JsonResponse
    {
        $query = ShopProduct::active()->with([
            'category', 'categories', 'prices',
            'images'   => fn($q) => $q->orderBy('sort_order'),
            'variants' => fn($q) => $q->with(['images', 'prices']),
        ]);

        $product = is_numeric($slugOrId) ? $query->find($slugOrId) : $query->where('slug', $slugOrId)->first();

        if (! $product) {
            return response()->json(['message' => 'Product not found or not active.'], 404);
        }

        return $this->respond(new ShopProductResource($product));
    }

    /**
     * Defines the default relations to load for standard product responses.
     */
    private function defaultRelations(): array
    {
        return [
            'category', 'categories', 'supplier', 'primaryImage', 'images', 'prices',
            'variants' => fn($q) => $q->with(['images', 'prices']),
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
     * @description Keeps only the validated price fields (EUR prices + VAT rate); anything
     *   else sent in `prices` is dropped.
     * @param array $prices Raw `prices` object of a product or variant.
     * @return array Price attributes for ShopProductPrice.
     */
    private function filterPriceData(array $prices): array
    {
        return array_intersect_key($prices, array_flip(['vat_rate', 'price_eur_without_vat', 'price_eur_with_vat', 'cost_price_eur', 'currency_prices']));
    }

    /**
     * Clears cached stock levels upon product update.
     */
    private function clearProductCache(ShopProduct $product): void
    {
        \Illuminate\Support\Facades\Cache::forget("product_stock_{$product->id}");
        foreach ($product->variants as $variant) {
            \Illuminate\Support\Facades\Cache::forget("product_stock_{$product->id}_v{$variant->id}");
        }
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
        if (!$variantIds) {
            Stock::change($product->id, null, (int) ($validated['stock_change'] ?? 0));
        }
        foreach ($validated['variants'] ?? [] as $variant) {
            if (in_array((int) ($variant['id'] ?? 0), $variantIds, true)) {
                Stock::change($product->id, (int) $variant['id'], (int) ($variant['stock_change'] ?? 0));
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

            // Extension of the real content (see IMAGE_EXTENSIONS) - anything else is not stored.
            $extension = $file->guessExtension();
            if (! in_array($extension, self::IMAGE_EXTENSIONS, true)) {
                continue;
            }

            $fileName = Str::uuid() . '.' . $extension;
            $file->storeAs('products', $fileName, 'public');

            if ($oldImage) {
                Storage::disk('public')->delete('products/' . $oldImage->image_path);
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
            if (Storage::disk('public')->exists('products/' . $image->image_path)) {
                Storage::disk('public')->delete('products/' . $image->image_path);
            }
            $image->delete();
        }
    }

    /**
     * Creates new variants for a product and associates them with prices and images.
     */
    private function storeVariants(ShopProduct $product, array $variants, ?Request $request = null): void
    {
        foreach ($variants as $idx => $variantData) {
            $variant = ShopProductVariant::create([
                'product_id'        => $product->id,
                'variant_name'      => $variantData['variant_name'],
                'attribute_1_name'  => $variantData['attribute_1_name']  ?? null,
                'attribute_1_value' => $variantData['attribute_1_value'] ?? null,
                'attribute_2_name'  => $variantData['attribute_2_name']  ?? null,
                'attribute_2_value' => $variantData['attribute_2_value'] ?? null,
                'sku_variant'       => $variantData['sku_variant']       ?? null,
                'stock_quantity'    => $variantData['stock_quantity']    ?? 0,
            ]);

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
                    'attribute_1_name'  => $variantData['attribute_1_name']  ?? null,
                    'attribute_1_value' => $variantData['attribute_1_value'] ?? null,
                    'attribute_2_name'  => $variantData['attribute_2_name']  ?? null,
                    'attribute_2_value' => $variantData['attribute_2_value'] ?? null,
                    'sku_variant'       => $variantData['sku_variant']       ?? null,
                ]);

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
