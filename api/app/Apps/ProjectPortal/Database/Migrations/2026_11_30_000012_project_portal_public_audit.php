<?php
/**
 * @file 2026_11_30_000012_project_portal_public_audit.php
 * @path api/app/Apps/ProjectPortal/Database/Migrations/2026_11_30_000012_project_portal_public_audit.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Audit of the public part of the portal (2026-11):
 *   - orders keep the proof of both consents: when (`consent_at`) and to which published privacy
 *     policy and terms (`privacy_policy_version_id`, `terms_version_id` = document_versions.id)
 *     (VP-13);
 *   - a client account keeps a new e-mail address waiting for its confirmation
 *     (`pending_email`, `pending_email_requested_at`) - the address in use changes only after the
 *     code / link sent to the new address (VP-09);
 *   - every user of the administration chooses which e-mails about the clients' activity he gets
 *     (`project_portal_user_preferences`, missing row = everything on) (VP-16).
 * @note No foreign key to document_versions: the proof must outlive any change of the documents.
 *   down() drops the columns and the table.
 * @dependencies project_portal_sales_orders, project_portal_project_accounts, users
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the columns and the preference table.
     * @return void
     */
    public function up(): void
    {
        if (Schema::hasTable('project_portal_sales_orders') && !Schema::hasColumn('project_portal_sales_orders', 'consent_at')) {
            Schema::table('project_portal_sales_orders', function (Blueprint $table) {
                $table->timestamp('consent_at')->nullable()->after('tos_agreement');
                $table->unsignedInteger('privacy_policy_version_id')->nullable()->after('consent_at');
                $table->unsignedInteger('terms_version_id')->nullable()->after('privacy_policy_version_id');
            });
        }

        if (Schema::hasTable('project_portal_project_accounts') && !Schema::hasColumn('project_portal_project_accounts', 'pending_email')) {
            Schema::table('project_portal_project_accounts', function (Blueprint $table) {
                $table->string('pending_email')->nullable()->after('email_verified_at');
                $table->timestamp('pending_email_requested_at')->nullable()->after('pending_email');
            });
        }

        if (!Schema::hasTable('project_portal_user_preferences')) {
            Schema::create('project_portal_user_preferences', function (Blueprint $table) {
                $table->unsignedInteger('user_id')->primary();
                $table->boolean('notify_client_messages')->default(true);
                $table->boolean('notify_approval_decisions')->default(true);
                $table->timestamps();
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }
    }

    /**
     * @description Drops the columns and the preference table.
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('project_portal_user_preferences');

        if (Schema::hasTable('project_portal_project_accounts') && Schema::hasColumn('project_portal_project_accounts', 'pending_email')) {
            Schema::table('project_portal_project_accounts', function (Blueprint $table) {
                $table->dropColumn(['pending_email', 'pending_email_requested_at']);
            });
        }
        if (Schema::hasTable('project_portal_sales_orders') && Schema::hasColumn('project_portal_sales_orders', 'consent_at')) {
            Schema::table('project_portal_sales_orders', function (Blueprint $table) {
                $table->dropColumn(['consent_at', 'privacy_policy_version_id', 'terms_version_id']);
            });
        }
    }
};
