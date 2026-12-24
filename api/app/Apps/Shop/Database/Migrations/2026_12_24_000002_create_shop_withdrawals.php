<?php

/**
 * @file 2026_12_24_000002_create_shop_withdrawals.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_24_000002_create_shop_withdrawals.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Withdrawals from the contract sent online by consumers (Directive 2011/83/EU
 *   Art. 11a, § 1830a of the Czech Civil Code - from 1 January 2027) and the Czech texts of their
 *   confirmation e-mail, which belong to the e-mails of an order (ShopOrderEmailTemplate).
 * @note `created_at` is the moment the withdrawal was sent - the proof for both sides. The order is
 *   linked only when its number and the e-mail of the buyer match; a withdrawal that does not is
 *   valid too and is checked by hand.
 * @dependencies ShopWithdrawal, ShopOrderEmailTemplate::completeDefaults()
 */

use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the table and completes the Czech texts of the e-mails.
     * @return void
     */
    public function up(): void
    {
        if (!Schema::hasTable('shop_withdrawals')) {
            Schema::create('shop_withdrawals', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('order_id')->nullable();
                $table->string('order_number', 50)->comment('As written by the consumer');
                $table->string('name', 200);
                $table->string('email', 150);
                $table->string('scope', 1000)->nullable()->comment('Goods it concerns, null = the whole order');
                $table->string('lang', 10)->nullable();
                $table->string('status', 20)->default('new')->index()->comment('new, resolved');
                $table->text('note')->nullable()->comment('Internal note');
                $table->dateTime('resolved_at')->nullable();
                $table->timestamps();
                $table->foreign('order_id')->references('id')->on('shop_orders')->nullOnDelete();
            });
        }

        $settings = Schema::hasTable('shop_site_settings') ? ShopSiteSetting::query()->first() : null;
        if ($settings && ShopOrderEmailTemplate::completeDefaults($settings)) {
            $settings->save();
        }
    }

    /**
     * @description Drops the table; the completed texts of the e-mails stay (harmless).
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('shop_withdrawals');
    }
};
