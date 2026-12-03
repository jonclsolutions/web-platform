<?php
/**
 * @file 2026_12_03_000001_add_authorship_to_core_records.php
 * @path api/database/migrations/2026_12_03_000001_add_authorship_to_core_records.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Author of a record (issue #82): the columns `created_by_type / _label / _id` and
 *   `updated_by_type / _label / _id` (Authorship) on the tables of the core people work
 *   with. The existing rows are marked `unknown` (created before the authorship existed - decision
 *   of the owner); new and changed rows are filled by the model (HasAuthorship).
 * @note down() removes the columns again (the authors are lost, the records stay).
 * @dependencies Authorship
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @description Tables of the core with an author. */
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

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Authorship::addTo($table);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Authorship::dropFrom($table);
        }
    }
};
