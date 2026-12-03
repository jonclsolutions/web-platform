<?php
/**
 * @file 2026_12_03_000001_add_authorship_to_project_portal_records.php
 * @path api/app/Apps/ProjectPortal/Database/Migrations/2026_12_03_000001_add_authorship_to_project_portal_records.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Author of a record (issue #82): the columns `created_by_type / _label / _id` and
 *   `updated_by_type / _label / _id` (Authorship) on the tables of the application ProjectPortal people work
 *   with. The existing rows are marked `unknown` (created before the authorship existed - decision
 *   of the owner); new and changed rows are filled by the model (HasAuthorship).
 * @note down() removes the columns again (the authors are lost, the records stay).
 * @dependencies Authorship
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @description Tables of the application ProjectPortal with an author. */
    private const TABLES = [
        'project_portal_projects',
        'project_portal_project_accounts',
        'project_portal_project_approvals',
        'project_portal_project_approval_decisions',
        'project_portal_project_checkpoints',
        'project_portal_project_templates',
        'project_portal_project_template_checkpoints',
        'project_portal_project_threads',
        'project_portal_project_thread_messages',
        'project_portal_project_updates',
        'project_portal_sales_leads',
        'project_portal_sales_orders',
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
