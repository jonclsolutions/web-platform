<?php
/**
 * @file 2026_12_01_000001_create_js_servers_servers.php
 * @path app/Apps/JsServers/Database/Migrations/2026_12_01_000001_create_js_servers_servers.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The servers of the clients registered in JS Servery (js_servers_servers): the name
 *   and the domain of the installation, its public id (`report_id`, sent with every report) and its
 *   own key (`secret`, encrypted with APP_KEY - the central installation needs it to check the
 *   signature, so it cannot be a hash), whether it is blocked, and the state of its last report
 *   (filled by the reports, 0370).
 * @note Technical data only - the name of a client is a company / installation name, no personal
 *   data of its users.
 * @dependencies none
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the table.
     */
    public function up(): void
    {
        if (Schema::hasTable('js_servers_servers')) {
            return;
        }
        Schema::create('js_servers_servers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('domain', 253)->unique();
            $table->string('report_id', 40)->unique();
            $table->text('secret');
            $table->timestamp('secret_rotated_at')->nullable();
            $table->boolean('is_blocked')->default(false);
            $table->timestamp('last_report_at')->nullable()->index();
            $table->string('last_status', 8)->nullable();
            $table->string('last_version', 40)->nullable();
            $table->unsignedSmallInteger('last_failed')->default(0);
            $table->unsignedSmallInteger('last_warnings')->default(0);
            $table->timestamps();
        });
    }

    /**
     * @description Drops the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('js_servers_servers');
    }
};
