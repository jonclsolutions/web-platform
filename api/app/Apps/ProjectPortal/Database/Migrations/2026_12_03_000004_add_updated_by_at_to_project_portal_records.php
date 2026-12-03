<?php
/**
 * @file 2026_12_03_000004_add_updated_by_at_to_project_portal_records.php
 * @path api/app/Apps/ProjectPortal/Database/Migrations/2026_12_03_000004_add_updated_by_at_to_project_portal_records.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The time of the last author of a record (`updated_by_at`, issue #82, audit
 *   2026-12-03 #1) on the tables of project portal with an author: "Naposledy upravil" shows when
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
