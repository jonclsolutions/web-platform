<?php

/**
 * @file 2026_12_31_000001_shop_invoices.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_31_000001_shop_invoices.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Invoices of the e-shop: the issued documents with a copy of everything printed on them, the settings, and the regular price of goods sold in a sale.
 * @dependencies none
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the table; nothing is issued until the shop switches it on.
     * @return void
     */
    public function up(): void
    {
        Schema::table('shop_site_settings', function (Blueprint $table) {
            $table->json('invoicing')->nullable()->comment('InvoiceSettings');
            $table->timestamp('invoicing_from')->nullable()->comment('Orders from this moment get their documents automatically');
        });
        Schema::table('shop_order_items', function (Blueprint $table) {
            $table->decimal('regular_price', 10, 2)->nullable()->comment('Price of one piece before the sale, NULL = it was not in a sale');
        });
        Schema::create('shop_invoices', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('order_id');
            $table->string('kind', 20)->comment('invoice | payment | credit');
            $table->string('number', 40)->unique();
            $table->string('order_number', 50)->comment('For the search');
            $table->string('customer', 255)->nullable()->comment('For the search');
            $table->date('issued_on');
            $table->date('supplied_on')->comment('Day of the supply, of the payment or of the correction');
            $table->date('due_on')->nullable();
            $table->string('currency', 3);
            $table->decimal('total', 12, 2)->comment('What the document adds to the ones before it');
            $table->json('data')->comment('Everything printed on the document as it was');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['issued_on', 'id']);
            $table->foreign('order_id')->references('id')->on('shop_orders')->restrictOnDelete();
        });
    }

    /**
     * @description Removes the invoices.
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('shop_invoices');
        Schema::table('shop_order_items', fn (Blueprint $table) => $table->dropColumn('regular_price'));
        Schema::table('shop_site_settings', fn (Blueprint $table) => $table->dropColumn(['invoicing', 'invoicing_from']));
    }
};
