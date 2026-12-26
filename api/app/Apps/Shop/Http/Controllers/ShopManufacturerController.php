<?php
/**
 * @file ShopManufacturerController.php
 * @path app/Apps/Shop/Http/Controllers/ShopManufacturerController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manufacturers of the goods in the admin: list, record, trash. A manufacturer of some goods cannot
 *   be deleted - the page of the goods would lose the data the law wants there.
 * @dependencies SaveShopManufacturerRequest, ShopManufacturerResource; permissions of the products (routes.php).
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Http\Requests\ShopManufacturer\SaveShopManufacturerRequest;
use App\Apps\Shop\Http\Resources\ShopManufacturerResource;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopManufacturer;
use App\Apps\Shop\Support\Refusal;
use App\Http\Controllers\Controller;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\Http\PerPage;
use App\Traits\AppliesSafeSorting;
use App\Traits\LogsActivity;
use App\Traits\RefusesStaleEdit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @description Admin API of the manufacturers.
 */
class ShopManufacturerController extends Controller
{
    use LogsActivity, AppliesSafeSorting, RefusesStaleEdit;

    /** @description Error of deleting a manufacturer that some goods have. */
    public const USED = 'SHOP_MANUFACTURER_USED';

    /**
     * @description Fields of the filter builder.
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        return [
            'id'             => ListField::number('id'),
            'name'           => ListField::text('name'),
            'address'        => ListField::text('address'),
            'contact'        => ListField::text('contact'),
            'eu_person_name' => ListField::text('eu_person_name'),
            'outside_eu'     => ListField::choice('outside_eu', ['1', '0']),
            'created_at'     => ListField::date('created_at'),
        ];
    }

    /**
     * @description List with the number of products; `no_pagination` for the choice in the form of a product.
     * @param Request $request Filters, search, sorting, `only_trashed`.
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $query = ShopManufacturer::query()->withCount('products');
        if ($request->boolean('only_trashed')) {
            $query->onlyTrashed();
        }
        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                foreach (['name', 'address', 'contact', 'eu_person_name'] as $field) {
                    $q->orWhereRaw(Like::sql($field), [Like::pattern((string) $search)]);
                }
            });
        }
        ListFilter::apply($query, $request, $this->filterFields());
        $this->applySorting($query, $request, 'name', 'asc');

        return $request->boolean('no_pagination')
            ? $this->respond(ShopManufacturerResource::collection($query->get()))
            : $this->respondPaginated($query->paginate(PerPage::of($request)), ShopManufacturerResource::class);
    }

    /** @description One manufacturer, from the trash too. */
    public function show(int $id): JsonResponse
    {
        return $this->respond(new ShopManufacturerResource(ShopManufacturer::withTrashed()->withCount('products')->findOrFail($id)));
    }

    /** @description New manufacturer. */
    public function store(SaveShopManufacturerRequest $request): JsonResponse
    {
        $manufacturer = ShopManufacturer::create($request->validated());
        $this->logAction($request, ShopLog::class, 'create', 'ShopManufacturer', "Created manufacturer: {$manufacturer->name}", $manufacturer->id, 'ShopManufacturer');

        return $this->respond(new ShopManufacturerResource($manufacturer), 201);
    }

    /** @description Edited manufacturer; the shop itself (`is_own`) follows the company profile: 422 SHOP_MANUFACTURER_OWN. */
    public function update(SaveShopManufacturerRequest $request, int $id): JsonResponse
    {
        $manufacturer = ShopManufacturer::findOrFail($id);
        if ($stale = $this->staleEdit($request, $manufacturer)) {
            return $stale;
        }
        if ($manufacturer->is_own) {
            throw Refusal::because('SHOP_MANUFACTURER_OWN', 'name', 'The shop itself is edited in the company profile.');
        }
        $manufacturer->update($request->validated());
        $this->logAction($request, ShopLog::class, 'update', 'ShopManufacturer', "Updated manufacturer: {$manufacturer->name}", $manufacturer->id, 'ShopManufacturer');

        return $this->respond(new ShopManufacturerResource($manufacturer));
    }

    /**
     * @description To the trash, or for good (`force_delete`); refused while some goods have it.
     * @return JsonResponse 204 | 422 SHOP_MANUFACTURER_USED.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $manufacturer = ShopManufacturer::withTrashed()->findOrFail($id);
        if ($manufacturer->products()->exists()) {
            return response()->json(['message' => 'Some products have this manufacturer.', 'error_code' => self::USED], 422);
        }
        $force = $request->boolean('force_delete');
        $force ? $manufacturer->forceDelete() : $manufacturer->delete();
        $this->logAction($request, ShopLog::class, $force ? 'hard_delete' : 'soft_delete', 'ShopManufacturer', "Deleted manufacturer: {$manufacturer->name}", $id, 'ShopManufacturer');

        return response()->json(null, 204);
    }

    /** @description Back from the trash. */
    public function restore(Request $request, int $id): JsonResponse
    {
        $manufacturer = ShopManufacturer::withTrashed()->findOrFail($id);
        $manufacturer->restore();
        $this->logAction($request, ShopLog::class, 'restore', 'ShopManufacturer', "Restored manufacturer: {$manufacturer->name}", $id, 'ShopManufacturer');

        return $this->respond(new ShopManufacturerResource($manufacturer));
    }

    /** @description Empties the trash (nothing there has goods, see destroy()). */
    public function forceDeleteAllTrashed(Request $request): JsonResponse
    {
        $count = ShopManufacturer::onlyTrashed()->whereDoesntHave('products')->forceDelete();
        $this->logAction($request, ShopLog::class, 'force_delete_all', 'ShopManufacturer', "Emptied the trash of manufacturers. Count: {$count}");

        return response()->json(null, 204);
    }
}
