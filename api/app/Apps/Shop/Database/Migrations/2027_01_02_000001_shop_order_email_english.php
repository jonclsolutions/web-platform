<?php

/**
 * @file 2027_01_02_000001_shop_order_email_english.php
 * @path app/Apps/Shop/Database/Migrations/2027_01_02_000001_shop_order_email_english.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Completes the texts of the e-mails about orders with the English ones of the release.
 * @dependencies ShopOrderEmailTemplate
 */

use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * @description Fills only the empty English texts; the ones of the administrator stay.
     * @return void
     */
    public function up(): void
    {
        $settings = ShopSiteSetting::query()->first();
        if ($settings && ShopOrderEmailTemplate::completeLanguage($settings, 'en', ShopOrderEmailTemplate::ENGLISH)) {
            $settings->save();
        }
    }

    /**
     * @description Nothing to take back - it cannot be told from the texts of the administrator, and an unused text is harmless.
     * @return void
     */
    public function down(): void
    {
    }
};
