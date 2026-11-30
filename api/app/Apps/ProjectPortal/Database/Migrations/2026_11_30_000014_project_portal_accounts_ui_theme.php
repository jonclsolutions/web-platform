<?php
/**
 * @file 2026_11_30_000014_project_portal_accounts_ui_theme.php
 * @path app/Apps/ProjectPortal/Database/Migrations/2026_11_30_000014_project_portal_accounts_ui_theme.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description `project_portal_project_accounts.ui_theme` - colour mode of the project portal the
 *   client account chose for itself (portal My account): `light` (default, every existing account)
 *   or `dark` (App\Support\Ui\UiTheme).
 * @note down() drops the column (the choices are lost).
 * @dependencies Schema (table project_portal_project_accounts)
 */

use App\Support\Ui\UiTheme;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('project_portal_project_accounts') && !Schema::hasColumn('project_portal_project_accounts', 'ui_theme')) {
            Schema::table('project_portal_project_accounts', function (Blueprint $table) {
                $table->string('ui_theme', UiTheme::MAX_LENGTH)->default(UiTheme::LIGHT)->after('language');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('project_portal_project_accounts', 'ui_theme')) {
            Schema::table('project_portal_project_accounts', function (Blueprint $table) {
                $table->dropColumn('ui_theme');
            });
        }
    }
};
