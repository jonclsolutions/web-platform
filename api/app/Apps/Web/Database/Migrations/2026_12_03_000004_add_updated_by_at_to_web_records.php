<?php
/**
 * @file 2026_12_03_000004_add_updated_by_at_to_web_records.php
 * @path api/app/Apps/Web/Database/Migrations/2026_12_03_000004_add_updated_by_at_to_web_records.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The time of the last author of a record (`updated_by_at`, issue #82, audit
 *   2026-12-03 #1) on the tables of web with an author: "Naposledy upravil" shows when
 *   that author changed it - `updated_at` moves also with what the application changes by itself.
 *   Older rows stay null (the time of their last author is not known).
 * @note down() removes the column again.
 * @dependencies Authorship
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @description Tables with an author (the same as the migration of the author). */
    private const TABLES = [
        'web_faq_categories',
        'web_faq_items',
        'web_jobs',
        'web_job_sections',
        'web_kb_items',
        'web_kb_sections',
        'web_references',
        'web_reference_features',
        'web_reference_stack',
        'web_job_applications',
        'web_raw_request_commissions',
    ];

    /**
     * @description Adds the column.
     * @return void
     */
    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Authorship::addUpdatedAt($table);
        }
    }

    /**
     * @description Removes the column.
     * @return void
     */
    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Authorship::dropUpdatedAt($table);
        }
    }
};
