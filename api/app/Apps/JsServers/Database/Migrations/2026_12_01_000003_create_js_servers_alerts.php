<?php
/**
 * @file 2026_12_01_000003_create_js_servers_alerts.php
 * @path app/Apps/JsServers/Database/Migrations/2026_12_01_000003_create_js_servers_alerts.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The e-mails of JS Servery (ServerAlerts):
 *   - js_servers_recipients - the sysadmins who switched the e-mails on (one row per account, gone
 *     with the account - foreign key, cascade);
 *   - js_servers_alerts - the alert state of a server with a problem: for every open problem the
 *     accounts its problem e-mail was delivered to, for every fixed one the accounts whose resolved
 *     e-mail is still to be delivered. One row per server, only while something is open or waiting;
 *     NO foreign key - the row of a deleted server stays (with its name and domain) until its
 *     resolved e-mails are delivered.
 * @note Technical data only (names of the checks, account ids of the sysadmins).
 * @dependencies users
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Creates the tables.
     */
    public function up(): void
    {
        if (!Schema::hasTable('js_servers_recipients')) {
            Schema::create('js_servers_recipients', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
                $table->timestamp('created_at')->nullable();
            });
        }
        if (!Schema::hasTable('js_servers_alerts')) {
            Schema::create('js_servers_alerts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('server_id')->unique();
                $table->string('name', 120);
                $table->string('domain', 253);
                $table->json('open');
                $table->json('resolved');
                $table->timestamps();
            });
        }
    }

    /**
     * @description Drops the tables.
     */
    public function down(): void
    {
        Schema::dropIfExists('js_servers_alerts');
        Schema::dropIfExists('js_servers_recipients');
    }
};
