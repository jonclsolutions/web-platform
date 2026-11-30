<?php
/**
 * @file 2026_11_30_000011_web_form_consents.php
 * @path api/app/Apps/Web/Database/Migrations/2026_11_30_000011_web_form_consents.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Audit of the public part (2026-11, VP-13): the inquiry and the job application keep
 *   the proof of the consent with the processing of personal data - when it was given
 *   (`privacy_consent_at`) and to which published privacy policy (`privacy_policy_version_id` =
 *   document_versions.id, the version the visitor's language showed).
 * @note No foreign key: the proof must outlive any change of the documents. Older records keep
 *   null (their consent was not recorded). down() drops the columns.
 * @dependencies web_raw_request_commissions, web_job_applications
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Tables of the public web forms. */
    private const TABLES = ['web_raw_request_commissions', 'web_job_applications'];

    /**
     * @description Adds the consent columns.
     * @return void
     */
    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (!Schema::hasTable($name) || Schema::hasColumn($name, 'privacy_consent_at')) {
                continue;
            }
            Schema::table($name, function (Blueprint $table) {
                $table->timestamp('privacy_consent_at')->nullable();
                $table->unsignedInteger('privacy_policy_version_id')->nullable();
            });
        }
    }

    /**
     * @description Drops the consent columns.
     * @return void
     */
    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasTable($name) && Schema::hasColumn($name, 'privacy_consent_at')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->dropColumn(['privacy_consent_at', 'privacy_policy_version_id']);
                });
            }
        }
    }
};
