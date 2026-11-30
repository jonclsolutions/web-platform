<?php
/**
 * @file 2026_11_30_000007_security_monitoring_review_and_alerts.php
 * @path api/database/migrations/2026_11_30_000007_security_monitoring_review_and_alerts.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Security monitoring audit 2026-11-29:
 *   - `core_security_events.reviewed_by` / `reviewed_at` - who evaluated the event and when (SE-06);
 *     also the start of the retention of a closed attack (status `attack_closed`, SE-02);
 *   - index on `status` (the triage lists, the purge keeping the confirmed attacks);
 *   - `users.notify_security_alerts` - the account wants an e-mail about a critical security event
 *     (SE-03, decision of the owner: chosen in My account, OFF for every account - new and existing).
 * @note down() drops the columns (the review data and the choices are lost).
 * @dependencies Schema (tables core_security_events, users)
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('core_security_events', 'reviewed_by')) {
            Schema::table('core_security_events', function (Blueprint $table) {
                $table->unsignedInteger('reviewed_by')->nullable()->after('notes');
                $table->dateTime('reviewed_at')->nullable()->after('reviewed_by');
                $table->index('status');
                $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete();
            });
        }
        if (!Schema::hasColumn('users', 'notify_security_alerts')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('notify_security_alerts')->default(false)->after('two_fa_forced_by_admin');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('core_security_events', 'reviewed_by')) {
            Schema::table('core_security_events', function (Blueprint $table) {
                $table->dropForeign(['reviewed_by']);
                $table->dropIndex(['status']);
                $table->dropColumn(['reviewed_by', 'reviewed_at']);
            });
        }
        if (Schema::hasColumn('users', 'notify_security_alerts')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('notify_security_alerts');
            });
        }
    }
};
