<?php

/**
 * @file ShopWarehouseController.php
 * @path app/Apps/Shop/Http/Controllers/ShopWarehouseController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Warehouses and stores in the administration: list, record, trash. The main one always stays; a place with goods, waiting orders or open documents cannot be
 *   closed and one the books name is never deleted for good.
 * @dependencies SaveShopWarehouseRequest, ShopWarehouseResource, ShopWarehouse; permissions shop-stock-view, shop-warehouses-update (routes.php)
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Http\Requests\ShopWarehouse\SaveShopWarehouseRequest;
use App\Apps\Shop\Http\Resources\ShopWarehouseResource;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopWarehouse;
use App\Apps\Shop\Support\Refusal;
use App\Apps\Shop\Support\StockPlaces;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Auth\AccountAuthority;
use App\Support\Database\Like;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\Http\PerPage;
use App\Support\Http\RequestText;
use App\Traits\AppliesSafeSorting;
use App\Traits\LogsActivity;
use App\Traits\RefusesStaleEdit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * @description /api/shop/warehouses.
 */
class ShopWarehouseController extends Controller
{
    use LogsActivity, AppliesSafeSorting, RefusesStaleEdit;

    /** @description Module of the log rows. */
    private const LOG_MODULE = 'ShopWarehouse';

    /**
     * @description List with the pieces that lie in each place; `no_pagination` for the choices of the forms.
     * @param Request $request search, conditions, sorting, `only_trashed`, `no_pagination`.
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $query = ShopWarehouse::query()->select('shop_warehouses.*')
            // The main one has the rest of all pieces for sale (Support/StockPlaces).
            ->selectRaw('CASE WHEN is_main = 1 THEN (SELECT COALESCE(SUM(stock_quantity), 0) FROM shop_products) - (SELECT COALESCE(SUM(pieces), 0) FROM ' . StockPlaces::TABLE . ')
                ELSE (SELECT COALESCE(SUM(ws.pieces), 0) FROM ' . StockPlaces::TABLE . ' ws WHERE ws.warehouse_id = shop_warehouses.id) END AS pieces');
        $query->with('users:id,full_name');
        if ($request->boolean('only_trashed')) {
            $query->onlyTrashed();
        }
        if ($search = RequestText::of($request, 'search')) {
            $query->where(fn ($q) => $q->whereRaw(Like::sql('name'), [Like::pattern($search)])->orWhereRaw(Like::sql('address'), [Like::pattern($search)]));
        }
        ListFilter::apply($query, $request, [
            'name'    => ListField::text('name'),
            'address' => ListField::text('address'),
            'type'    => ListField::choice('type', ShopWarehouse::TYPES),
            'pickup'  => ListField::choice('pickup', ['1', '0']),
        ]);
        $this->applySorting($query, $request, 'sort_order', 'asc');
        $query->orderByDesc('is_main')->orderBy('id');

        return $request->boolean('no_pagination')
            ? $this->respond(ShopWarehouseResource::collection($query->get()))
            : $this->respondPaginated($query->paginate(PerPage::of($request)), ShopWarehouseResource::class);
    }

    /**
     * @description One warehouse, from the trash too.
     * @param int $id Id.
     * @return JsonResponse 200 | 404.
     */
    public function show(int $id): JsonResponse
    {
        return $this->respond(new ShopWarehouseResource(ShopWarehouse::withTrashed()->with('users:id,full_name')->findOrFail($id)));
    }

    /**
     * @description New warehouse.
     * @param SaveShopWarehouseRequest $request Values.
     * @return JsonResponse 201 | 422.
     */
    public function store(SaveShopWarehouseRequest $request): JsonResponse
    {
        $warehouse = DB::transaction(function () use ($request): ShopWarehouse {
            $warehouse = ShopWarehouse::create($request->values());
            $this->assign($request, $warehouse);

            return $warehouse;
        });
        $this->log($request, 'create', "Created warehouse: {$warehouse->name}", $warehouse);

        return $this->respond(new ShopWarehouseResource($warehouse->load('users:id,full_name')), 201);
    }

    /**
     * @description Edited warehouse, also the main one.
     * @param SaveShopWarehouseRequest $request Values, edit_version.
     * @param int $id Id.
     * @return JsonResponse 200 | 404 | 409 changed meanwhile | 422.
     */
    public function update(SaveShopWarehouseRequest $request, int $id): JsonResponse
    {
        $warehouse = ShopWarehouse::findOrFail($id);
        if ($stale = $this->staleEdit($request, $warehouse)) {
            return $stale;
        }
        DB::transaction(function () use ($request, $warehouse): void {
            $warehouse->update($request->values());
            $this->assign($request, $warehouse);
        });
        $this->log($request, 'update', "Updated warehouse: {$warehouse->name}", $warehouse);

        return $this->respond(new ShopWarehouseResource($warehouse->load('users:id,full_name')));
    }

    /**
     * @description Closes a warehouse (to the trash), or deletes it for good (`force_delete`).
     * @param Request $request {force_delete?}.
     * @param int $id Id.
     * @return JsonResponse 204 | 404 | 422 SHOP_WAREHOUSE_MAIN, SHOP_WAREHOUSE_USED, SHOP_WAREHOUSE_STAFF, SHOP_WAREHOUSE_HISTORY.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $force = $request->boolean('force_delete');
        $warehouse = DB::transaction(function () use ($id, $force): ShopWarehouse {
            $warehouse = ShopWarehouse::withTrashed()->lockForUpdate()->findOrFail($id);
            if ($warehouse->is_main) {
                throw Refusal::because('SHOP_WAREHOUSE_MAIN', 'id', 'The main warehouse always stays.');
            }
            if ($warehouse->isUsed()) {
                throw Refusal::because('SHOP_WAREHOUSE_USED', 'id', 'There are goods, waiting orders or open documents in the warehouse.');
            }
            // An account without a place sees all of them - closing one must not open the others to its staff.
            if (!$warehouse->trashed() && $warehouse->isOnlyPlaceOfSomebody()) {
                throw Refusal::because('SHOP_WAREHOUSE_STAFF', 'id', 'Some accounts work only here; without it they would see all the warehouses.');
            }
            if ($force && $warehouse->hasHistory()) {
                throw Refusal::because('SHOP_WAREHOUSE_HISTORY', 'id', 'The books of the stock name the warehouse.');
            }
            if ($force) {
                DB::table(StockPlaces::TABLE)->where('warehouse_id', $warehouse->id)->delete();
                $warehouse->forceDelete();
            } else {
                $warehouse->delete();
            }

            return $warehouse;
        });
        $this->log($request, $force ? 'hard_delete' : 'soft_delete', "Deleted warehouse: {$warehouse->name}", $warehouse);

        return response()->json(null, 204);
    }

    /**
     * @description Back from the trash.
     * @param Request $request Request.
     * @param int $id Id.
     * @return JsonResponse 200 | 404.
     */
    public function restore(Request $request, int $id): JsonResponse
    {
        $warehouse = ShopWarehouse::withTrashed()->findOrFail($id);
        $warehouse->restore();
        $this->log($request, 'restore', "Restored warehouse: {$warehouse->name}", $warehouse);

        return $this->respond(new ShopWarehouseResource($warehouse));
    }

    /**
     * @description Empties the trash; the ones the books name stay there.
     * @param Request $request Request.
     * @return JsonResponse 204 | 200 {deleted_count, skipped_count}.
     */
    public function forceDeleteAllTrashed(Request $request): JsonResponse
    {
        [$kept, $free] = ShopWarehouse::onlyTrashed()->get()->partition(fn (ShopWarehouse $warehouse) => $warehouse->hasHistory());
        DB::transaction(function () use ($free): void {
            DB::table(StockPlaces::TABLE)->whereIn('warehouse_id', $free->modelKeys())->delete();
            $free->each->forceDelete();
        });
        $this->logAction($request, ShopLog::class, 'force_delete_all', self::LOG_MODULE, "Emptied the trash of warehouses. Count: {$free->count()}, kept: {$kept->count()}");

        return $kept->isEmpty() ? response()->json(null, 204) : $this->respond(['deleted_count' => $free->count(), 'skipped_count' => $kept->count()]);
    }

    /**
     * @description Accounts that can be limited to a warehouse: the ones that may open the e-shop, without the sysadmins - those see everything.
     * @return JsonResponse 200 [{id, name}].
     */
    public function users(): JsonResponse
    {
        $users = User::with(['roles.permissions', 'explicitPermissions'])->where('is_blocked', false)->orderBy('full_name')->get()
            ->filter(fn (User $user) => !AccountAuthority::isSysadmin($user) && in_array('view-eshop', $user->permissions, true));

        return $this->respond($users->map(fn (User $user) => ['id' => $user->id, 'name' => $user->full_name])->values());
    }

    /**
     * @description Stores the accounts of a warehouse, when the form sent them.
     * @param SaveShopWarehouseRequest $request {user_ids?}.
     * @param ShopWarehouse $warehouse The warehouse.
     * @return void
     */
    private function assign(SaveShopWarehouseRequest $request, ShopWarehouse $warehouse): void
    {
        if (!$request->has('user_ids')) {
            return;
        }
        $changes = $warehouse->users()->sync($request->input('user_ids') ?? []);
        if (array_filter($changes)) {
            $this->log($request, 'update', "Accounts of warehouse {$warehouse->name}: " . count($changes['attached']) . ' added, ' . count($changes['detached']) . ' removed.', $warehouse);
        }
    }

    /**
     * @description Row of the e-shop log.
     * @param Request $request Request.
     * @param string $event Event.
     * @param string $text Text.
     * @param ShopWarehouse $warehouse The warehouse.
     * @return void
     */
    private function log(Request $request, string $event, string $text, ShopWarehouse $warehouse): void
    {
        $this->logAction($request, ShopLog::class, $event, self::LOG_MODULE, $text, $warehouse->id, 'ShopWarehouse');
    }
}
