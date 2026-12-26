<?php

/**
 * @file 2026_12_24_000010_shop_order_page_link.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_24_000010_shop_order_page_link.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Czech text of the link to the page of an order in the e-mails (an edited text is never overwritten).
 */

use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * @description Completes the texts of an existing installation.
     * @return void
     */
    public function up(): void
    {
        $settings = ShopSiteSetting::query()->first();
        if ($settings && ShopOrderEmailTemplate::completeDefaults($settings)) {
            $settings->save();
        }
    }

    /**
     * @description The text stays (harmless).
     * @return void
     */
    public function down(): void
    {
    }
};
