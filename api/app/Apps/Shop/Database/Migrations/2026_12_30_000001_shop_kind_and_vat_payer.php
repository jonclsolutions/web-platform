<?php

/**
 * @file 2026_12_30_000001_shop_kind_and_vat_payer.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_30_000001_shop_kind_and_vat_payer.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The e-shop of one person as well as of a company: parts that are switched off, whether the seller is a VAT payer (an order remembers it), and the
 *   manufacturer that is the shop itself. An existing e-shop stays as it was: everything on, a VAT payer.
 * @dependencies shop_site_settings, shop_orders, shop_manufacturers
 */

use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Adds the columns. @return void */
    public function up(): void
    {
        if (Schema::hasColumn('shop_site_settings', 'switched_off')) {
            return;
        }
        Schema::table('shop_site_settings', function (Blueprint $table) {
            $table->json('switched_off')->nullable()->comment('Parts of the e-shop that are not used (ShopFeatures), null = everything is');
            $table->boolean('is_vat_payer')->default(true)->comment('0 = the seller charges no VAT and the shop shows none');
        });
        Schema::table('shop_orders', fn (Blueprint $table) => $table->boolean('without_vat')->default(false)->comment('Sold while the seller was no VAT payer'));
        Schema::table('shop_manufacturers', fn (Blueprint $table) => $table->boolean('is_own')->default(false)->comment('The shop itself, its data come from the company profile'));
        // The e-mails have a new text; the edited ones stay.
        $settings = ShopSiteSetting::query()->first();
        if ($settings && ShopOrderEmailTemplate::completeDefaults($settings)) {
            $settings->save();
        }
    }

    /** @description Drops them. @return void */
    public function down(): void
    {
        Schema::table('shop_manufacturers', fn (Blueprint $table) => $table->dropColumn('is_own'));
        Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn('without_vat'));
        Schema::table('shop_site_settings', fn (Blueprint $table) => $table->dropColumn(['switched_off', 'is_vat_payer']));
    }
};
