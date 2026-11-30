<?php
/**
 * @file 2026_11_30_000013_users_ui_theme.php
 * @path api/database/migrations/2026_11_30_000013_users_ui_theme.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description `users.ui_theme` - colour mode of the administration the account chose for itself
 *   (My account → Preferences): `light` (default, every existing account) or `dark` (App\Support\Ui\UiTheme).
 * @note down() drops the column (the choices are lost, everybody is back in the light mode).
 * @dependencies Schema (table users)
 */

use App\Support\Ui\UiTheme;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'ui_theme')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('ui_theme', UiTheme::MAX_LENGTH)->default(UiTheme::LIGHT)->after('notify_security_alerts');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'ui_theme')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('ui_theme');
            });
        }
    }
};
