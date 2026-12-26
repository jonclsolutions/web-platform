<?php

/**
 * @file 2027_01_01_000005_shop_favorites_and_cart_reminders.php
 * @path app/Apps/Shop/Database/Migrations/2027_01_01_000005_shop_favorites_and_cart_reminders.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reminders of an unfinished purchase the customer asked for, and two new parts of the e-shop, off at first. Favourite goods need no table, they stay in the browser.
 * @dependencies shop_site_settings
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<int, string> */
    private const PARTS = ['favorites', 'cart-reminders'];

    /**
     * @description Creates the table; an e-shop that already chose its parts gets the new ones switched off.
     * @return void
     */
    public function up(): void
    {
        Schema::create('shop_cart_reminders', function (Blueprint $table) {
            $table->increments('id');
            $table->string('email', 150)->unique();
            $table->char('token_hash', 64)->index()->comment('SHA-256 of the secret of the links');
            $table->json('items')->comment('[{product_id, product_variant_id, quantity}]');
            $table->string('lang', 10);
            $table->dateTime('consent_at')->comment('When the customer asked for the reminder');
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();
        });
        $this->rewrite(fn (array $off) => array_values(array_unique([...$off, ...self::PARTS])));
    }

    /**
     * @description Removes them.
     * @return void
     */
    public function down(): void
    {
        $this->rewrite(fn (array $off) => array_values(array_diff($off, self::PARTS)));
        Schema::dropIfExists('shop_cart_reminders');
    }

    /** @description Rewrites the stored choice. */
    private function rewrite(callable $change): void
    {
        foreach (DB::table('shop_site_settings')->whereNotNull('switched_off')->get(['id', 'switched_off']) as $row) {
            DB::table('shop_site_settings')->where('id', $row->id)->update(['switched_off' => json_encode($change((array) json_decode($row->switched_off, true)))]);
        }
    }
};
