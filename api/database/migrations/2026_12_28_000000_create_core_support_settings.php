<?php
/**
 * @file 2026_12_28_000000_create_core_support_settings.php
 * @path api/database/migrations/2026_12_28_000000_create_core_support_settings.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Key of the button "Nahlásit chybu" of the administration (one row, encrypted).
 * @dependencies Authorship.
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Creates the table (skipped when it exists). */
    public function up(): void
    {
        if (Schema::hasTable('core_support_settings')) {
            return;
        }
        Schema::create('core_support_settings', function (Blueprint $table) {
            $table->id();
            $table->text('secret')->nullable()->comment('Key of the support, encrypted (APP_KEY)');
            $table->timestamp('secret_changed_at')->nullable();
            Authorship::columns($table);
            $table->timestamps();
        });
    }

    /** @description Drops the table. */
    public function down(): void
    {
        Schema::dropIfExists('core_support_settings');
    }
};
