<?php

/**
 * @file WarehouseAccess.php
 * @path app/Apps/Shop/Support/WarehouseAccess.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Warehouses the signed-in account may work with. An account in none (and every sysadmin) works with all of them.
 * @dependencies shop_warehouse_users, AccountAuthority
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopWarehouse;
use App\Models\User;
use App\Support\Auth\AccountAuthority;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class WarehouseAccess
{
    /** @var string Permission to move goods between all places. */
    public const MOVES = 'shop-stock-transfers';

    /**
     * @description Ids of the warehouses of the account; read once per request.
     * @param Request $request The request.
     * @return array<int, int>|null Null = all.
     */
    public static function ids(Request $request): ?array
    {
        $user = $request->user();
        if (!$user instanceof User || !ShopFeatures::on(ShopFeatures::WAREHOUSES)) {
            return null;
        }
        $key = "shop_warehouses_of_{$user->id}";
        if (!$request->attributes->has($key)) {
            $ids = AccountAuthority::isSysadmin($user) ? [] : DB::table('shop_warehouse_users as u')->join('shop_warehouses as w', 'w.id', '=', 'u.warehouse_id')
                ->where('u.user_id', $user->id)->whereNull('w.deleted_at')->pluck('w.id')->map(fn ($id) => (int) $id)->all();
            $request->attributes->set($key, $ids ?: null);
        }

        return $request->attributes->get($key);
    }

    /**
     * @description Places the account may work with, in the order they are used.
     * @param Request $request The request.
     * @return Collection<int, ShopWarehouse>
     */
    public static function places(Request $request): Collection
    {
        $ids = self::ids($request);

        return ShopWarehouse::places()->when($ids !== null, fn ($places) => $places->whereIn('id', $ids)->values());
    }

    /**
     * @description The places of a limited account as they are written in the documents.
     * @param Request $request The request.
     * @return array<int, int|null>|null NULL = the main one; null instead of the array = the account is not limited.
     */
    public static function references(Request $request): ?array
    {
        return self::ids($request) === null ? null : self::places($request)->map(fn (ShopWarehouse $place) => $place->reference())->values()->all();
    }

    /**
     * @description Whether the account may move goods also from the places it does not work in.
     * @param Request $request The request.
     * @return bool
     */
    public static function movesAnywhere(Request $request): bool
    {
        return self::ids($request) === null || in_array(self::MOVES, $request->user()?->permissions ?? [], true);
    }

    /**
     * @description Where pieces changed outside the stock pages (the form and the table of the goods) belong.
     * @param Request $request The request.
     * @return array{warehouse_id?: int|null} Details for Stock::change(): the first place of a limited account; [] = the usual order of the places.
     */
    public static function home(Request $request): array
    {
        $mine = self::references($request);

        return $mine ? ['warehouse_id' => $mine[0]] : [];
    }

    /**
     * @description Whether the account may work with a place.
     * @param Request $request The request.
     * @param int|null $reference The place as in the documents, NULL = the main one.
     * @return bool
     */
    public static function allows(Request $request, ?int $reference): bool
    {
        $mine = self::references($request);

        return $mine === null || in_array($reference, $mine, true);
    }
}
