<?php
/**
 * @file 2026_11_30_000006_drop_user_dpp_hours.php
 * @path api/database/migrations/2026_11_30_000006_drop_user_dpp_hours.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Removes `users.dpp_hours_spent` (accounts audit AC-08, 2026-11-29): hours worked under
 *   an agreement (DPP) were never shown nor used in the administration, yet the API accepted and
 *   returned them - an employment record without a purpose does not belong to the admin accounts
 *   (GDPR art. 5(1)(c), data minimisation). The values are dropped with the column.
 * @note down() restores the column empty (0) - the dropped values cannot come back.
 * @dependencies Schema (table users)
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'dpp_hours_spent')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('dpp_hours_spent');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasColumn('users', 'dpp_hours_spent')) {
            Schema::table('users', function (Blueprint $table) {
                $table->integer('dpp_hours_spent')->default(0)->after('full_name');
            });
        }
    }
};
