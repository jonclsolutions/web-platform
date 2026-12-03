<?php
/**
 * @file 2026_12_03_000001_add_authorship_to_web_records.php
 * @path api/app/Apps/Web/Database/Migrations/2026_12_03_000001_add_authorship_to_web_records.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Author of a record (issue #82): the columns `created_by_type / _label / _id` and
 *   `updated_by_type / _label / _id` (Authorship) on the tables of the application Web people work
 *   with. The existing rows are marked `unknown` (created before the authorship existed - decision
 *   of the owner); new and changed rows are filled by the model (HasAuthorship).
 * @note down() removes the columns again (the authors are lost, the records stay).
 * @dependencies Authorship
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @description Tables of the application Web with an author. */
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
