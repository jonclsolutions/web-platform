<?php

/**
 * @file 2026_12_29_000002_shop_sent_unpaid.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_29_000002_shop_sent_unpaid.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description After how many days the shop is told about orders that were sent and nobody has paid them: the cash of a carrier takes longer than a
 *   transfer. 0 = never.
 * @dependencies shop_site_settings
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Adds the two deadlines. @return void */
    public function up(): void
    {
        if (Schema::hasColumn('shop_site_settings', 'sent_unpaid_days')) {
            return;
        }
        Schema::table('shop_site_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('sent_unpaid_days_cod')->default(14)->comment('Days after sending to the report of an unpaid cash on delivery order, 0 = off');
            $table->unsignedTinyInteger('sent_unpaid_days')->default(7)->comment('Days after sending to the report of any other unpaid order, 0 = off');
        });
    }

    /** @description Drops them. @return void */
    public function down(): void
    {
        Schema::table('shop_site_settings', fn (Blueprint $table) => $table->dropColumn(['sent_unpaid_days_cod', 'sent_unpaid_days']));
    }
};
