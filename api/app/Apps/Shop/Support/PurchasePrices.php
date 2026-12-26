<?php

/**
 * @file PurchasePrices.php
 * @path app/Apps/Shop/Support/PurchasePrices.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Who sees and changes the purchase prices of the goods (a trade secret). Orders of goods at the suppliers have their own permission and always show the prices in them.
 * @dependencies AccountAuthority
 */

namespace App\Apps\Shop\Support;

use App\Models\User;
use App\Support\Auth\AccountAuthority;
use Illuminate\Http\Request;

final class PurchasePrices
{
    public const PERMISSION = 'shop-costs-view';

    /**
     * @description Whether the signed-in person may see and change them.
     * @param Request $request Request.
     * @return bool
     */
    public static function visibleTo(Request $request): bool
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return false;
        }
        // Asked for every row of a list, answered once per request and account.
        $key = 'shop_costs_visible_' . $user->getKey();
        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, AccountAuthority::isSysadmin($user) || in_array(self::PERMISSION, $user->permissions ?? [], true));
        }

        return $request->attributes->get($key);
    }
}
