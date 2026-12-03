<?php
/**
 * @file 2026_12_02_000006_add_notify_security_probing_to_users.php
 * @path api/database/migrations/2026_12_02_000006_add_notify_security_probing_to_users.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Security monitoring "who tries what" (issue #84, patch 2): `users.notify_security_probing`
 *   - the account wants an e-mail when one IP keeps trying to inject attack code (a repeated
 *   `injection_attempt`, SecurityAlerts::probing()). Its own choice in My account → Preferences,
 *   OFF for every account (new and existing) - decision of the owner, like notify_security_alerts.
 * @note down() drops the column (the choices are lost).
 * @dependencies Schema (table users)
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'notify_security_probing')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('notify_security_probing')->default(false)->after('notify_security_alerts');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'notify_security_probing')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('notify_security_probing');
            });
        }
    }
};
