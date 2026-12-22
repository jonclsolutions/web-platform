<?php
/**
 * @file 2026_12_22_000002_create_surveys_settings.php
 * @path app/Apps/Surveys/Database/Migrations/2026_12_22_000002_create_surveys_settings.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Settings of JS Dotazníky (one row): the maintenance switch of the public survey
 *   pages with its message and the copyright line of their footer.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Creates the table (skipped when it exists). */
    public function up(): void
    {
        if (Schema::hasTable('surveys_settings')) {
            return;
        }
        Schema::create('surveys_settings', function (Blueprint $table) {
            $table->id();
            // Maintenance of the whole public part (503 of every public request).
            $table->boolean('is_surveys_active')->default(true);
            $table->string('maintenance_message', 500)->nullable();
            // The copyright line of the public footer.
            $table->boolean('show_footer_copyright')->default(true);
            $table->timestamps();
        });
    }

    /** @description Drops the table. */
    public function down(): void
    {
        Schema::dropIfExists('surveys_settings');
    }
};
