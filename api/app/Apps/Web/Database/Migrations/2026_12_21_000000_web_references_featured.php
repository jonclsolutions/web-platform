<?php
/**
 * @file 2026_12_21_000000_web_references_featured.php
 * @path app/Apps/Web/Database/Migrations/2026_12_21_000000_web_references_featured.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A reference can be highlighted (`is_featured`): the highlighted shown references
 *   (at most 3, checked on save) appear in "Examples of our work" on the Services page.
 * @note Non-destructive: existing references are not highlighted; down() drops the column.
 * @dependencies none
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds `is_featured` (false) after `is_active`.
     * @return void
     */
    public function up(): void
    {
        if (Schema::hasColumn('web_references', 'is_featured')) {
            return;
        }
        Schema::table('web_references', function (Blueprint $table) {
            $table->boolean('is_featured')->default(false)->after('is_active');
        });
    }

    /**
     * @description Drops `is_featured`.
     * @return void
     */
    public function down(): void
    {
        if (!Schema::hasColumn('web_references', 'is_featured')) {
            return;
        }
        Schema::table('web_references', function (Blueprint $table) {
            $table->dropColumn('is_featured');
        });
    }
};
