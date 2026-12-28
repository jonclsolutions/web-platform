<?php
/**
 * @file 2026_12_28_000001_helpdesk_button.php
 * @path app/Apps/Helpdesk/Database/Migrations/2026_12_28_000001_helpdesk_button.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Entry by the button of the client's administration: who clicked and where.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Adds the columns (skipped when they exist). */
    public function up(): void
    {
        if (!Schema::hasColumn('helpdesk_sessions', 'reporter_name')) {
            Schema::table('helpdesk_sessions', function (Blueprint $table) {
                $table->string('reporter_name', 160)->nullable()->comment('Of the button: the signed-in account');
                $table->string('place', 300)->nullable()->comment('Of the button: the page of the administration');
                $table->string('version', 60)->nullable()->comment('Of the button: version of the installation');
            });
        }
    }

    /** @description Removes the columns. */
    public function down(): void
    {
        Schema::table('helpdesk_sessions', fn (Blueprint $table) => $table->dropColumn(['reporter_name', 'place', 'version']));
    }
};
