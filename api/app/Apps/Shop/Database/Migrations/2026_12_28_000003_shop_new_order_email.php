<?php

/**
 * @file 2026_12_28_000003_shop_new_order_email.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_28_000003_shop_new_order_email.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Address the shop gets an e-mail about every new order at (empty = off, the default). The attributes the migration of the
 *   variants made are marked as made by the system.
 * @dependencies shop_site_settings, shop_attributes
 */

use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the column and names the author of the attributes that have none.
     * @return void
     */
    public function up(): void
    {
        if (!Schema::hasColumn('shop_site_settings', 'new_order_email')) {
            Schema::table('shop_site_settings', fn (Blueprint $table) => $table->string('new_order_email', 150)->nullable());
        }
        DB::table('shop_attributes')->whereNull('created_by_type')->update(['created_by_type' => Actor::SYSTEM, 'created_by_label' => Actor::SYSTEM]);
        DB::table('shop_attributes')->whereNull('updated_by_type')->update(['updated_by_type' => Actor::SYSTEM, 'updated_by_label' => Actor::SYSTEM]);
    }

    /**
     * @description Drops the column; the author of the attributes stays, it is true.
     * @return void
     */
    public function down(): void
    {
        Schema::table('shop_site_settings', fn (Blueprint $table) => $table->dropColumn('new_order_email'));
    }
};
