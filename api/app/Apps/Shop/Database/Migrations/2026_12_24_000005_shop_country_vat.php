<?php

/**
 * @file 2026_12_24_000005_shop_country_vat.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_24_000005_shop_country_vat.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Sale only to the EU and VAT by country: the switch and the rates in the settings, the country whose
 *   VAT an order was sold with; countries outside the EU are taken from the shipping methods. A
 *   method that delivered only outside the EU is switched off (it would otherwise be offered everywhere).
 * @note Rolling back does not return the removed countries.
 * @dependencies shop_site_settings, shop_orders, shop_shipping_methods
 */

use App\Apps\Shop\Support\DeliveryCountries;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the columns and cleans the countries.
     * @return void
     */
    public function up(): void
    {
        if (Schema::hasColumn('shop_orders', 'vat_country')) {
            return;
        }
        Schema::table('shop_site_settings', function (Blueprint $table) {
            $table->boolean('oss_enabled')->default(false)->comment('VAT of the country of the customer (One Stop Shop)');
            $table->json('vat_rates')->nullable()->comment('VAT rates by country, NULL = the standard ones');
        });
        Schema::table('shop_orders', fn (Blueprint $table) => $table->char('vat_country', 2)->default('CZ')->comment('Country whose VAT rates the order has'));

        foreach (DB::table('shop_shipping_methods')->whereNotNull('countries')->get(['id', 'countries']) as $method) {
            $countries = json_decode((string) $method->countries, true) ?: [];
            $kept = array_values(array_intersect($countries, DeliveryCountries::EU));
            if ($countries !== [] && count($kept) !== count($countries)) {
                DB::table('shop_shipping_methods')->where('id', $method->id)->update($kept === [] ? ['is_active' => false] : ['countries' => json_encode($kept)]);
            }
        }
    }

    /**
     * @description Drops the columns.
     * @return void
     */
    public function down(): void
    {
        if (!Schema::hasColumn('shop_orders', 'vat_country')) {
            return;
        }
        Schema::table('shop_site_settings', fn (Blueprint $table) => $table->dropColumn(['oss_enabled', 'vat_rates']));
        Schema::table('shop_orders', fn (Blueprint $table) => $table->dropColumn('vat_country'));
    }
};
