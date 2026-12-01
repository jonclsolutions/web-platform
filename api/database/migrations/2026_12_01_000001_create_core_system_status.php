<?php
/**
 * @file 2026_12_01_000001_create_core_system_status.php
 * @path api/database/migrations/2026_12_01_000001_create_core_system_status.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description System status of the installation (Core → Stav systému, sysadmin only):
 *   - `core_system_checks` - one row per run of the checks (every 10 minutes by the scheduler or
 *     "Zkontrolovat teď"): the overall state, the result of every check (key, state, code and a
 *     few numbers - never a secret, a path or an error text), how long the run took and the
 *     checks whose problem e-mail is still open (`open_alerts`, SystemStatusAlerts::state()). Kept 7 days (the run prunes).
 *   - `core_system_heartbeats` - the last sign of life of a background process (`queue` written
 *     by the queue worker, `scheduler` by the scheduler every minute).
 *   - `users.notify_system_status` - the sysadmin wants an e-mail when a check fails (own
 *     choice, off for every account; My account → Preferences).
 * @note No personal data in the checks (who ran a check by hand is in the core log).
 * @note down() drops both tables and the column.
 * @dependencies Schema
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('core_system_checks')) {
            Schema::create('core_system_checks', function (Blueprint $table) {
                $table->id();
                $table->string('status', 8);
                $table->string('trigger', 16);
                $table->json('checks');
                $table->json('open_alerts')->nullable();
                $table->unsignedInteger('duration_ms')->default(0);
                $table->timestamp('created_at')->nullable()->index();
            });
        }

        if (!Schema::hasTable('core_system_heartbeats')) {
            Schema::create('core_system_heartbeats', function (Blueprint $table) {
                $table->string('name', 32)->primary();
                $table->timestamp('beat_at')->nullable();
            });
        }

        if (!Schema::hasColumn('users', 'notify_system_status')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('notify_system_status')->default(false)->after('notify_security_alerts');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('core_system_checks');
        Schema::dropIfExists('core_system_heartbeats');
        if (Schema::hasColumn('users', 'notify_system_status')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('notify_system_status');
            });
        }
    }
};
