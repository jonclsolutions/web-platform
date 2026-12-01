<?php
/**
 * @file 2026_12_01_000002_create_js_servers_reports.php
 * @path app/Apps/JsServers/Database/Migrations/2026_12_01_000002_create_js_servers_reports.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reports of the servers received by JS Servery (js_servers_reports): one row per
 *   accepted report - the server, when it came, its nonce (unique per server - a report is accepted
 *   once, ReportReceiver), the run of the system status it carries (state, trigger, its id and time
 *   at the server, length, the checks - states, codes and safe values only) and the version and
 *   environment of the installation. Kept 7 days (js-servers:prune).
 * @note Deleting a server deletes its reports (foreign key, cascade).
 * @dependencies js_servers_servers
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
        if (Schema::hasTable('js_servers_reports')) {
            return;
        }
        Schema::create('js_servers_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained('js_servers_servers')->cascadeOnDelete();
            $table->char('nonce', 32);
            $table->timestamp('received_at')->index();
            $table->string('status', 8);
            $table->string('trigger', 16);
            $table->unsignedBigInteger('run_id');
            $table->timestamp('run_at')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('version', 40);
            $table->string('environment', 40);
            $table->json('checks');
            $table->unsignedSmallInteger('failed')->default(0);
            $table->unsignedSmallInteger('warnings')->default(0);
            $table->unique(['server_id', 'nonce']);
            $table->index(['server_id', 'received_at']);
        });
    }

    /**
     * @description Drops the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('js_servers_reports');
    }
};
