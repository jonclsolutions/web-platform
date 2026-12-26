<?php

/**
 * @file 2027_01_01_000001_shop_new_parts_are_off.php
 * @path app/Apps/Shop/Database/Migrations/2027_01_01_000001_shop_new_parts_are_off.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description New parts of the e-shop start switched off: an e-shop that already chose its parts gets nothing new by itself.
 * @dependencies shop_site_settings.switched_off, ShopFeatures
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var array<int, string> */
    private const PARTS = ['transfers'];

    /**
     * @description Adds the parts to the switched-off ones; without a choice ShopFeatures::OFF_AT_FIRST applies.
     * @return void
     */
    public function up(): void
    {
        $this->rewrite(fn (array $off) => array_values(array_unique([...$off, ...self::PARTS])));
    }

    /**
     * @description Takes them out again.
     * @return void
     */
    public function down(): void
    {
        $this->rewrite(fn (array $off) => array_values(array_diff($off, self::PARTS)));
    }

    /** @description Rewrites the stored choice. */
    private function rewrite(callable $change): void
    {
        foreach (DB::table('shop_site_settings')->whereNotNull('switched_off')->get(['id', 'switched_off']) as $row) {
            DB::table('shop_site_settings')->where('id', $row->id)->update(['switched_off' => json_encode($change((array) json_decode($row->switched_off, true)))]);
        }
    }
};
