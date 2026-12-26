<?php

/**
 * @file 2026_12_31_000002_shop_invoice_accounting.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_31_000002_shop_invoice_accounting.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Rates of the Czech National Bank for the documents in another currency, and the handover of the documents to the accounting.
 * @dependencies 2026_12_31_000001_shop_invoices
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the table of the rates; nothing is handed over until the shop chooses a way.
     * @return void
     */
    public function up(): void
    {
        Schema::create('shop_exchange_rates', function (Blueprint $table) {
            $table->increments('id');
            $table->date('day')->comment('Day the rate is used for');
            $table->date('published')->comment('Day of the list of the bank, the last one before a weekend or 14:30');
            $table->string('currency', 3);
            $table->decimal('rate', 14, 6)->comment('CZK for one unit');
            $table->timestamps();
            $table->unique(['day', 'currency']);
        });
        Schema::table('shop_invoices', function (Blueprint $table) {
            $table->timestamp('accounted_at')->nullable()->index()->comment('Handed over to the accounting');
        });
        Schema::table('shop_site_settings', function (Blueprint $table) {
            $table->timestamp('accounting_from')->nullable()->comment('Documents from this moment are handed over to the accounting');
        });
    }

    /**
     * @description Removes the rates and the handover.
     * @return void
     */
    public function down(): void
    {
        Schema::table('shop_site_settings', fn (Blueprint $table) => $table->dropColumn('accounting_from'));
        Schema::table('shop_invoices', function (Blueprint $table) {
            $table->dropIndex(['accounted_at']);
            $table->dropColumn('accounted_at');
        });
        Schema::dropIfExists('shop_exchange_rates');
    }
};
