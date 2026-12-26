<?php

/**
 * @file ShopFeatures.php
 * @path app/Apps/Shop/Support/ShopFeatures.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Parts of the e-shop an installation uses: one person selling what he makes needs neither suppliers nor a stock-taking, a company does. A part that is
 *   switched off is not in the menu, its endpoints answer 404 and the forms do not ask about it; its data stay for the day it is switched on again.
 * @dependencies ShopSiteSetting (switched_off)
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopCoupon;
use App\Apps\Shop\Models\ShopManufacturer;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopPurchaseOrder;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Models\ShopStocktake;
use App\Apps\Shop\Models\ShopWarehouse;

final class ShopFeatures
{
    /** @description Products in more versions (sizes, colours) and the attributes they differ in. */
    public const VARIANTS = 'variants';
    /** @description Suppliers and the orders of goods at them. */
    public const SUPPLIERS = 'suppliers';
    /** @description Overview of the stock, its movements and the stock-taking; without it the pieces are entered at the product. */
    public const STOCK = 'stock';
    /** @description Goods of other manufacturers; without it everything is made by the shop itself (ShopManufacturer::own()). */
    public const MANUFACTURERS = 'manufacturers';
    /** @description Discount coupons. */
    public const COUPONS = 'coupons';

    /** @description More warehouses and stores; without it all goods are in the main one. */
    public const WAREHOUSES = 'warehouses';

    /** @description Invoices issued by the e-shop; without them the documents are made in another program. */
    public const INVOICES = 'invoices';

    /** @description Export and import of the goods in a table. */
    public const TRANSFERS = 'transfers';

    /** @description Overviews of the goods: best-selling, idle, value of the stock. */
    public const REPORTS = 'reports';

    /** @description Goods offered with other goods. */
    public const RELATED = 'related';

    /** @description Table of parameters of the goods. */
    public const PARAMETERS = 'parameters';

    /** @description Files for the customers at the goods (instructions, data sheets). */
    public const DOWNLOADS = 'downloads';

    /** @description Reviews of the goods written by the buyers. */
    public const REVIEWS = 'reviews';

    /** @description Favourite goods, kept in the browser of the visitor. */
    public const FAVORITES = 'favorites';

    /** @description Reminder of an unfinished purchase for who asked for it. */
    public const CART_REMINDERS = 'cart-reminders';

    /** @var array<string, array<int, string>> Feature => its admin pages; a part without a page of its own has its key, for the forms and the endpoints. */
    public const PAGES = [
        self::VARIANTS      => ['attributes'],
        self::SUPPLIERS     => ['suppliers', 'purchase-orders'],
        self::STOCK         => ['stock', 'stock-movements', 'stocktakes'],
        self::MANUFACTURERS => ['manufacturers'],
        self::COUPONS       => ['coupons'],
        self::WAREHOUSES    => ['warehouses'],
        self::INVOICES      => ['invoices'],
        self::TRANSFERS     => ['transfers'],
        self::REPORTS       => ['reports'],
        self::RELATED       => ['related'],
        self::PARAMETERS    => ['parameters'],
        self::DOWNLOADS     => ['downloads'],
        self::REVIEWS       => ['reviews'],
        self::FAVORITES     => ['favorites'],
        self::CART_REMINDERS => ['cart-reminders'],
    ];

    /** @var array<string, string> Feature => the one it cannot be without. */
    public const NEEDS = [self::WAREHOUSES => self::STOCK];

    /** @var array<int, string> Off until somebody chooses the kind of the e-shop. */
    public const OFF_AT_FIRST = [self::WAREHOUSES, self::TRANSFERS, self::REPORTS, self::RELATED, self::PARAMETERS, self::DOWNLOADS, self::REVIEWS, self::FAVORITES, self::CART_REMINDERS];

    /** @var array<string, array<int, string>> Kind of the e-shop => what it has on; the administrator may change every part. */
    public const PRESETS = [
        'maker'    => [self::VARIANTS, self::INVOICES],
        'retailer' => [self::VARIANTS, self::SUPPLIERS, self::STOCK, self::MANUFACTURERS, self::COUPONS, self::INVOICES, self::TRANSFERS, self::REPORTS, self::RELATED, self::PARAMETERS, self::DOWNLOADS, self::REVIEWS, self::FAVORITES],
        'company'  => [self::VARIANTS, self::SUPPLIERS, self::STOCK, self::MANUFACTURERS, self::COUPONS, self::WAREHOUSES, self::INVOICES, self::TRANSFERS, self::REPORTS, self::RELATED, self::PARAMETERS, self::DOWNLOADS, self::REVIEWS, self::FAVORITES],
    ];

    /**
     * @description Whether a part is used. Without a setting everything but OFF_AT_FIRST is.
     * @param string $feature One of the constants.
     * @return bool
     */
    public static function on(string $feature): bool
    {
        return !in_array($feature, self::off(), true);
    }

    /**
     * @description Parts that are switched off.
     * @return array<int, string>
     */
    public static function off(): array
    {
        return self::withDependent(ShopSiteSetting::first()?->switched_off ?? self::OFF_AT_FIRST);
    }

    /**
     * @description Parts to be off with the ones that cannot be without them.
     * @param array<int, string> $off Chosen parts.
     * @return array<int, string>
     */
    public static function withDependent(array $off): array
    {
        return array_values(array_filter(array_keys(self::PAGES), fn (string $part) => in_array($part, $off, true) || in_array(self::NEEDS[$part] ?? null, $off, true)));
    }

    /**
     * @description Admin pages of the parts that are switched off.
     * @return array<int, string>
     */
    public static function offPages(): array
    {
        return array_merge([], ...array_map(fn (string $feature) => self::PAGES[$feature], self::off()));
    }

    /**
     * @description Records a part is used by. Switching it off would leave them without the page they are settled on, so all but the coupons block it.
     * @param string $feature One of the constants.
     * @return int
     */
    public static function uses(string $feature): int
    {
        return match ($feature) {
            self::VARIANTS      => ShopProduct::whereHas('variants')->count(),
            self::SUPPLIERS     => ShopPurchaseOrder::whereIn('status', ShopPurchaseOrder::OPEN)->count(),
            self::STOCK         => ShopStocktake::where('status', ShopStocktake::OPEN)->count(),
            self::MANUFACTURERS => ShopProduct::whereHas('manufacturer', fn ($maker) => $maker->where('is_own', false))->count(),
            self::COUPONS       => ShopCoupon::where('is_active', true)->count(),
            self::WAREHOUSES    => ShopWarehouse::where('is_main', false)->get()->filter(fn (ShopWarehouse $place) => $place->isUsed())->count(),
            default             => 0,
        };
    }

    /**
     * @description Parts that cannot be switched off now.
     * @param array<int, string> $off Parts to be off.
     * @return array<string, int> Feature => records that use it.
     */
    public static function blockedBy(array $off): array
    {
        $new = array_diff($off, self::off(), [self::COUPONS]);

        return array_filter(array_combine($new, array_map(self::uses(...), $new)));
    }

    /**
     * @description Everything the goods without a manufacturer need once the shop makes them itself.
     * @return void
     */
    public static function giveGoodsToOwnManufacturer(): void
    {
        ShopProduct::withTrashed()->whereNull('manufacturer_id')->where('gpsr_exempt', false)->update(['manufacturer_id' => ShopManufacturer::own()->id]);
    }
}
