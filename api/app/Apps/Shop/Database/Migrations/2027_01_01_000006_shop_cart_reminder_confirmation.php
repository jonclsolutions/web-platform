<?php

/**
 * @file 2027_01_01_000006_shop_cart_reminder_confirmation.php
 * @path app/Apps/Shop/Database/Migrations/2027_01_01_000006_shop_cart_reminder_confirmation.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The reminder of an unfinished purchase waits for a confirmation from the mailbox: the secret of the link and when it was used.
 * @dependencies shop_cart_reminders
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the columns. Reminders that wait now were never confirmed, so they are not sent and are deleted within three days.
     * @return void
     */
    public function up(): void
    {
        Schema::table('shop_cart_reminders', function (Blueprint $table) {
            $table->char('confirm_hash', 64)->nullable()->index()->after('token_hash')->comment('SHA-256 of the secret of the confirmation');
            $table->dateTime('confirmed_at')->nullable()->after('consent_at')->comment('When the owner of the mailbox confirmed it');
        });
    }

    /**
     * @description Removes them.
     * @return void
     */
    public function down(): void
    {
        Schema::table('shop_cart_reminders', fn (Blueprint $table) => $table->dropColumn(['confirm_hash', 'confirmed_at']));
    }
};
