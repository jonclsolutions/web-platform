<?php

/**
 * @file LimitToWarehouses.php
 * @path app/Apps/Shop/Http/Middleware/LimitToWarehouses.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Middleware of the orders, stock-takings and purchase orders: an account that takes care only of some warehouses gets 404 for a document of another one, and
 *   of more documents at once only its own ones are left.
 * @dependencies WarehouseAccess, ShopOrder::scopeInWarehouses()
 */

namespace App\Apps\Shop\Http\Middleware;

use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPurchaseOrder;
use App\Apps\Shop\Models\ShopStocktake;
use App\Apps\Shop\Support\WarehouseAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LimitToWarehouses
{
    /**
     * @description Lets the request through when the document belongs to a place of the account.
     * @param Request $request Request with the id in the route or `ids` in the body.
     * @param Closure $next Next step.
     * @param string $kind order | stocktake | purchase.
     * @return Response
     */
    public function handle(Request $request, Closure $next, string $kind): Response
    {
        $places = WarehouseAccess::references($request);
        if ($places === null) {
            return $next($request);
        }
        $mine = fn (array $ids): array => match ($kind) {
            'order'     => ShopOrder::withTrashed()->whereKey($ids)->inWarehouses($places)->pluck('id')->all(),
            'stocktake' => ShopStocktake::whereKey($ids)->get(['id', 'warehouse_id'])->filter(fn ($row) => in_array($row->warehouse_id, $places, true))->modelKeys(),
            'purchase'  => ShopPurchaseOrder::whereKey($ids)->get(['id', 'warehouse_id'])->filter(fn ($row) => in_array($row->warehouse_id, $places, true))->modelKeys(),
        };
        $id = $request->route('id');
        if ($id !== null && !$mine([(int) $id])) {
            return response()->json(['message' => 'Not found.'], 404);
        }
        if (is_array($request->input('ids'))) {
            $ids = $mine(array_map('intval', array_filter($request->input('ids'), 'is_scalar')));
            if (!$ids) {
                return response()->json(['message' => 'Not found.'], 404);
            }
            $request->merge(['ids' => $ids]);
        }
        if ($request->is('api/shop/*/force-delete-all')) {
            return response()->json(['message' => 'The trash is emptied by an account that takes care of all warehouses.'], 403);
        }

        return $next($request);
    }
}
