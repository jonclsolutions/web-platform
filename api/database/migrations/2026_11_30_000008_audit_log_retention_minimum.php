<?php
/**
 * @file 2026_11_30_000008_audit_log_retention_minimum.php
 * @path api/database/migrations/2026_11_30_000008_audit_log_retention_minimum.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The audit logs always have a period of at least a year (audit LG-01 / LG-05): a
 *   stored period shorter than CoreRetentionSetting::AUDIT_LOGS_MIN_DAYS becomes that minimum, a
 *   switched off one (null) becomes the longest period MAX_DAYS - the migration never makes the
 *   purge delete more than before; the admin can shorten it afterwards.
 * @note down(): nothing to restore (the previous values are not kept, the new ones are valid).
 * @dependencies core_retention_settings, CoreRetentionSetting, RetentionPurgeService::AUDIT_LOGS.
 */

use App\Models\Core\CoreRetentionSetting;
use App\Services\Retention\RetentionPurgeService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Raises a too short and fills a switched off audit log period.
     * @return void
     */
    public function up(): void
    {
        if (!Schema::hasTable('core_retention_settings')) {
            return;
        }
        $rows = DB::table('core_retention_settings')->where('data_key', RetentionPurgeService::AUDIT_LOGS);
        (clone $rows)->whereNull('retention_days')->update(['retention_days' => CoreRetentionSetting::MAX_DAYS]);
        (clone $rows)->where('retention_days', '<', CoreRetentionSetting::AUDIT_LOGS_MIN_DAYS)
            ->update(['retention_days' => CoreRetentionSetting::AUDIT_LOGS_MIN_DAYS]);
    }

    /**
     * @description Nothing to restore.
     * @return void
     */
    public function down(): void
    {
    }
};
