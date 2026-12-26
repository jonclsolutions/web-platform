<?php

/**
 * @file 2026_12_27_000004_shop_order_email_delivery_days.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_27_000004_shop_order_email_delivery_days.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Completes the Czech texts of the e-mails with the label of the delivery time.
 * @dependencies ShopOrderEmailTemplate
 */

use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * @description Completes the missing texts; the edited ones stay.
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
     * @description Nothing to take back - an unused text is harmless.
     * @return void
     */
    public function down(): void
    {
    }
};
