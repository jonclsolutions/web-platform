<?php
/**
 * @file ShopCategoryController.php
 * @path app/Apps/Shop/Http/Controllers/ShopCategoryController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manages CRUD operations for shop product categories, including hierarchical relationships, validation logic for deletion, and audit logging.
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Apps\Shop\Models\ShopCategory;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Http\Resources\ShopCategoryResource;
use App\Apps\Shop\Http\Requests\ShopCategory\StoreShopCategoryRequest;
use App\Apps\Shop\Http\Requests\ShopCategory\UpdateShopCategoryRequest;
use App\Traits\LogsActivity;
use App\Traits\RefusesStaleEdit;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use App\Traits\AppliesSafeSorting;
use App\Support\Http\PerPage;
use App\Support\Media\MediaFileException;
use App\Apps\Shop\Services\CategoryImage;
use App\Support\Database\Like;

/**
 * @description Controller responsible for maintaining the shop category tree structure.
 * @note Implements guard clauses during deletion to ensure referential integrity for child categories and associated products.
 */
class ShopCategoryController extends Controller
{
    use LogsActivity, AppliesSafeSorting, RefusesStaleEdit;

    /**
     * Retrieves a list of categories, optionally paginated for the administrative interface.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = PerPage::of($request);
        $query = ShopCategory::with('parent')->withCount(['products', 'products as trashed_products_count' => fn ($q) => $q->onlyTrashed()]);

        if ($s = $request->input('search')) {
            $query->where(fn($q) => $q->whereRaw(Like::sql('name'), [Like::pattern((string) $s)])
                ->orWhereRaw(Like::sql('slug'), [Like::pattern((string) $s)]));
        }

        foreach (['parent_id', 'is_active'] as $f) {
            if ($request->filled($f)) $query->where($f, $request->input($f));
        }

        $this->applySorting($query, $request, 'sort_order', 'asc');
        $query->orderBy('name');

        $data = filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN)
            ? $query->get()
            : $query->paginate($perPage);

        if ($data instanceof \Illuminate\Support\Collection) {
            return $this->respond(ShopCategoryResource::collection($data));
        }

        return $this->respondPaginated($data, ShopCategoryResource::class);
    }

    /**
     * @description Public category list of the storefront (open finding #27): only active
     *   categories with every category above them active too, always the whole list (it is the
     *   navigation of the catalogue), ordered like the admin tree.
     * @param Request $request Current request (sorting parameters are ignored).
     * @return JsonResponse Array of categories.
     * @note Before, the public route used the admin `index()`: inactive categories were listed
     *   and only 15 per page without `no_pagination`.
     */
    public function publicIndex(Request $request): JsonResponse
    {
        $categories = ShopCategory::with('parent')->withCount('products')->whereIn('id', ShopCategory::shownIds())
            ->orderBy('sort_order')->orderBy('name')
            ->get();

        return $this->respond(ShopCategoryResource::collection($categories));
    }

    /**
     * Persists a new category entry.
     */
    public function store(StoreShopCategoryRequest $request): JsonResponse
    {
        try {
            // A new one goes to the end of its level.
            $last = ShopCategory::query()->where('parent_id', $request->validated('parent_id'))->max('sort_order');
            $category = ShopCategory::create($request->validated() + ['sort_order' => (int) $last + 1]);
            $this->logAction($request, ShopLog::class, 'create', 'ShopCategory', "Created category: {$category->name}", $category->id, 'ShopCategory');
            return $this->respond(new ShopCategoryResource($category), 201);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopCategory', "Failed to create category: " . $e->getMessage());
            return response()->json(['message' => 'Failed to create category.'], 500);
        }
    }

    /**
     * Returns a specific category with its parent and nested children.
     */
    public function show($id): JsonResponse
    {
        $category = ShopCategory::with(['parent', 'children'])->findOrFail($id);
        return $this->respond(new ShopCategoryResource($category));
    }

    /**
     * Updates an existing category.
     */
    public function update(UpdateShopCategoryRequest $request, $id): JsonResponse
    {
        $category = ShopCategory::findOrFail($id);
        if ($stale = $this->staleEdit($request, $category)) {
            return $stale;
        }

        try {
            DB::transaction(function () use ($request, $category): void {
                $data = $request->validated();
                $category->update(Arr::except($data, 'after_id'));
                if (array_key_exists('after_id', $data)) {
                    $category->placeAfter($data['after_id'] === null ? null : (int) $data['after_id']);
                }
            });
            $this->logAction($request, ShopLog::class, 'update', 'ShopCategory', "Updated category ID: {$category->id}", $category->id, 'ShopCategory');
            return $this->respond(new ShopCategoryResource($category));
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopCategory', "Failed to update category ID {$id}: " . $e->getMessage(), (int) $id, 'ShopCategory');
            return response()->json(['message' => 'Failed to update category.'], 500);
        }
    }

    /**
     * @description How many goods leave the e-shop when the category is switched off (told before it).
     * @param int $id Category.
     * @return JsonResponse {goods}
     */
    public function goodsOnlyHere(int $id): JsonResponse
    {
        return $this->respond(['goods' => ShopCategory::findOrFail($id)->goodsOnlyHere()]);
    }

    /**
     * @description Stores the image of a category (the tiles of the catalogue).
     * @param Request $request {image: JPG / PNG / WebP up to 5 MB}
     * @param int $id Category.
     * @return JsonResponse 200 the category | 404 | 422 no safe still image {error_code}.
     */
    public function storeImage(Request $request, int $id): JsonResponse
    {
        $category = ShopCategory::findOrFail($id);
        $request->validate(['image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:' . CategoryImage::MAX_KB]]);
        try {
            CategoryImage::store($category, $request->file('image'));
        } catch (MediaFileException $e) {
            return response()->json(['message' => $e->getMessage(), 'error_code' => $e->errorCode, 'errors' => ['image' => [$e->getMessage()]]], 422);
        }
        $this->logAction($request, ShopLog::class, 'update', 'ShopCategory', "Changed the image of category ID: {$category->id}", $category->id, 'ShopCategory');

        return $this->respond(new ShopCategoryResource($category));
    }

    /**
     * @description Removes the image of a category.
     * @param Request $request Current request.
     * @param int $id Category.
     * @return JsonResponse 200 the category | 404.
     */
    public function destroyImage(Request $request, int $id): JsonResponse
    {
        $category = ShopCategory::findOrFail($id);
        CategoryImage::change($category, null);
        $this->logAction($request, ShopLog::class, 'update', 'ShopCategory', "Removed the image of category ID: {$category->id}", $category->id, 'ShopCategory');

        return $this->respond(new ShopCategoryResource($category));
    }

    /**
     * Deletes a category if no child categories or products are associated with it. Goods in the trash would be left without a category after
     * their restoration, so that has to be confirmed (409 SHOP_CATEGORY_TRASH {goods}).
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        $item = ShopCategory::findOrFail($id);

        try {
            if ($item->children()->exists()) {
                return response()->json([
                    'message' => "Cannot delete '{$item->name}' because it contains subcategories. Please remove or move them first."
                ], 422);
            }

            if ($item->products()->exists()) {
                return response()->json([
                    'message' => "Cannot delete '{$item->name}' because it has assigned products. Please move or delete these products first."
                ], 422);
            }

            $trashed = $item->products()->onlyTrashed()->count();
            if ($trashed > 0 && !$request->boolean('confirmed')) {
                return response()->json(['message' => 'Goods in the trash belong to the category.', 'error_code' => 'SHOP_CATEGORY_TRASH', 'goods' => $trashed], 409);
            }

            $item->delete();
            CategoryImage::deleteFile($item->image_path);
            $this->logAction($request, ShopLog::class, 'delete', 'ShopCategory', "Deleted category: {$item->name}", (int) $id, 'ShopCategory');
            return response()->json(null, 204);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, ShopLog::class, 'error', 'ShopCategory', "Delete error ID {$id}: " . $e->getMessage(), (int) $id, 'ShopCategory');
            return response()->json(['message' => 'Deletion failed.'], 500);
        }
    }
}
