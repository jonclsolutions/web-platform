<?php
/**
 * @file 2026_12_03_000004_add_updated_by_at_to_core_records.php
 * @path api/database/migrations/2026_12_03_000004_add_updated_by_at_to_core_records.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The time of the last author of a record (`updated_by_at`, issue #82, audit
 *   2026-12-03 #1) on the tables of core with an author: "Naposledy upravil" shows when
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
        'users',
        'core_roles',
        'core_external_links',
        'core_calendar_events',
        'core_email_access_rules',
        'core_media',
        'core_attachments',
        'document_types',
        'document_sections',
        'document_versions',
        'legal_social_links',
        'legal_page_titles',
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
