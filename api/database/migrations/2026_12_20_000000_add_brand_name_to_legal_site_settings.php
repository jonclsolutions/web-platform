<?php
/**
 * @file 2026_12_20_000000_add_brand_name_to_legal_site_settings.php
 * @path api/database/migrations/2026_12_20_000000_add_brand_name_to_legal_site_settings.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Company details get a second name: `brand_name` - the name customers know the
 *   company by (e.g. "JonclSolutions"), next to `company_name`, the registered name from the
 *   commercial register (e.g. "RegioPartner s.r.o."). The registered name stays in the footers,
 *   the legal documents and the billing details; the company name is used in the e-mail headings
 *   and subjects, on the Contact page, in the browser tab title and for search engines.
 * @note Optional and empty for existing rows: an empty company name means the registered name is
 *   used everywhere (SiteSetting::displayName()), so nothing changes until the admin fills it.
 *   Non-destructive; down() drops the column.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the nullable `brand_name` column after `company_name`.
     * @return void
     */
    public function up(): void
    {
        if (Schema::hasColumn('legal_site_settings', 'brand_name')) {
            return;
        }
        Schema::table('legal_site_settings', function (Blueprint $table) {
            $table->string('brand_name', 255)->nullable()->after('company_name');
        });
    }

    /**
     * @description Drops `brand_name`.
     * @return void
     */
    public function down(): void
    {
        if (!Schema::hasColumn('legal_site_settings', 'brand_name')) {
            return;
        }
        Schema::table('legal_site_settings', function (Blueprint $table) {
            $table->dropColumn('brand_name');
        });
    }
};
