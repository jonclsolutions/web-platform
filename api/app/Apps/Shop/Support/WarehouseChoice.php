<?php

/**
 * @file WarehouseChoice.php
 * @path app/Apps/Shop/Support/WarehouseChoice.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A warehouse sent by a form or a filter: a rule of the validation, its reference in the documents and the limit of accounts that take care only of some places.
 * @dependencies ShopWarehouse, WarehouseAccess
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopWarehouse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class WarehouseChoice
{
    /**
     * @description Rules of a field with the id of a warehouse the account may work with. Empty = the main one, so an account without the main one has to say which.
     * @param Request $request The request.
     * @return array<int, mixed>
     */
    public static function rules(Request $request): array
    {
        return [WarehouseAccess::allows($request, null) ? 'nullable' : 'required', 'integer', Rule::in(WarehouseAccess::places($request)->modelKeys())];
    }

    /**
     * @description Rules of a field with the id of any open warehouse, e.g. where goods are sent to.
     * @return array<int, mixed>
     */
    public static function anyRules(): array
    {
        return ['integer', Rule::in(ShopWarehouse::places()->modelKeys())];
    }

    /**
     * @description The chosen warehouse of the overview of the stock.
     * @param Request $request {warehouse_id?}.
     * @param bool $everywhere Also a place the account does not work in (goods are moved from there).
     * @return int|null|false NULL = the main one, false = all; a limited account always gets one of its places.
     */
    public static function of(Request $request, bool $everywhere = false): int|null|false
    {
        $id = $request->query('warehouse_id');
        $place = is_numeric($id) ? ShopWarehouse::withTrashed()->find((int) $id) : null;
        if ($place && ($everywhere || WarehouseAccess::allows($request, $place->reference()))) {
            return $place->reference();
        }

        return WarehouseAccess::ids($request) === null ? false : WarehouseAccess::places($request)->first()->reference();
    }

    /**
     * @description Narrows a list of documents to the chosen warehouse and to the places of the account.
     * @param \Illuminate\Database\Eloquent\Builder $query The list.
     * @param Request $request {warehouse_id?}.
     * @param string $column Column with the reference.
     * @return void
     */
    public static function narrow($query, Request $request, string $column = 'warehouse_id'): void
    {
        $chosen = $request->filled('warehouse_id') ? self::of($request) : false;
        $places = $chosen !== false ? [$chosen] : WarehouseAccess::references($request);
        if ($places !== null) {
            $query->where(fn ($q) => $q->whereIn($column, array_filter($places))->when(in_array(null, $places, true), fn ($main) => $main->orWhereNull($column)));
        }
    }
}
