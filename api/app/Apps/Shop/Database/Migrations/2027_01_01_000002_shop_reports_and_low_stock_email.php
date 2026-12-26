<?php

/**
 * @file 2027_01_01_000002_shop_reports_and_low_stock_email.php
 * @path app/Apps/Shop/Database/Migrations/2027_01_01_000002_shop_reports_and_low_stock_email.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reports of the goods (a new part, off at first) and the address for the e-mail about goods that are running out.
 * @dependencies shop_site_settings
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<int, string> */
    private const PARTS = ['reports'];

    /**
     * @description Adds the columns; an e-shop that already chose its parts gets the new one switched off.
     * @return void
     */
    public function up(): void
    {
        Schema::table('shop_site_settings', function (Blueprint $table) {
            $table->string('low_stock_email', 150)->nullable()->comment('NULL = no e-mail');
            $table->json('low_stock_told')->nullable()->comment('Goods with low stock the last e-mail knew about');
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
        Schema::table('shop_site_settings', fn (Blueprint $table) => $table->dropColumn(['low_stock_email', 'low_stock_told']));
    }

    /** @description Rewrites the stored choice. */
    private function rewrite(callable $change): void
    {
        foreach (DB::table('shop_site_settings')->whereNotNull('switched_off')->get(['id', 'switched_off']) as $row) {
            DB::table('shop_site_settings')->where('id', $row->id)->update(['switched_off' => json_encode($change((array) json_decode($row->switched_off, true)))]);
        }
    }
};
