<?php

/**
 * @file LowStockWatch.php
 * @path app/Apps/Shop/Services/LowStockWatch.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mail about goods that are running out: once a day, only when something new has fallen to its level since the last one.
 * @dependencies StockOverview, ShopSiteSetting (low_stock_email, low_stock_told), ShopLowStock
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Mail\ShopLowStock;
use App\Apps\Shop\Models\ShopSiteSetting;
use Illuminate\Support\Facades\Mail;

final class LowStockWatch
{
    /** @var int The most goods named in the e-mail. */
    private const NAMED = 50;

    /**
     * @description Looks at the stock and writes to the address of the settings. Goods that were filled up and fall again are told again.
     * @return int Goods that are new in the e-mail; 0 = no e-mail.
     */
    public function run(): int
    {
        $settings = ShopSiteSetting::first();
        if (!$settings?->low_stock_email) {
            // Switched on again later, the first e-mail names everything.
            $settings?->low_stock_told && $settings->update(['low_stock_told' => null]);

            return 0;
        }
        $low = StockOverview::low(StockOverview::query())->toBase()->get()->keyBy(fn (object $row) => $row->variant_id ? "v{$row->variant_id}" : "p{$row->product_id}");
        $new = $low->except($settings->low_stock_told ?? []);
        if ($new->isNotEmpty()) {
            $rows = $new->sortBy('product_name')->take(self::NAMED)->map(fn (object $row) => ['name' => $row->product_name . ($row->variant_name ? " – {$row->variant_name}" : ''), 'pieces' => (int) $row->available])->values()->all();
            Mail::to($settings->low_stock_email)->queue(new ShopLowStock($rows, $new->count(), $low->count()));
        }
        $settings->update(['low_stock_told' => $low->keys()->all()]);

        return $new->count();
    }
}
