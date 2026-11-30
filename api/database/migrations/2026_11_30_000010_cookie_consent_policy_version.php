<?php
/**
 * @file 2026_11_30_000010_cookie_consent_policy_version.php
 * @path api/database/migrations/2026_11_30_000010_cookie_consent_policy_version.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Audit of the public part (2026-11, VP-13): a cookie consent record names the
 *   published cookie policy it was given to (`policy_version_id` = document_versions.id). The
 *   cookie bar asks again when a newer cookie policy takes effect.
 * @note No foreign key: a consent record is evidence and must outlive any change of the documents.
 *   down() drops the column.
 * @dependencies legal_cookie_consents, document_versions
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the column of the cookie policy version.
     * @return void
     */
    public function up(): void
    {
        if (Schema::hasTable('legal_cookie_consents') && !Schema::hasColumn('legal_cookie_consents', 'policy_version_id')) {
            Schema::table('legal_cookie_consents', function (Blueprint $table) {
                $table->unsignedInteger('policy_version_id')->nullable()->after('version');
            });
        }
    }

    /**
     * @description Drops the column.
     * @return void
     */
    public function down(): void
    {
        if (Schema::hasTable('legal_cookie_consents') && Schema::hasColumn('legal_cookie_consents', 'policy_version_id')) {
            Schema::table('legal_cookie_consents', function (Blueprint $table) {
                $table->dropColumn('policy_version_id');
            });
        }
    }
};
