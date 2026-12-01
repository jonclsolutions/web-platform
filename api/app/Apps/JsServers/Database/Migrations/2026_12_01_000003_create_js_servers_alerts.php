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
 * @note `user_id` is an unsigned integer like `users.id` (a big integer cannot reference it on
 *   MySQL); a table left without its foreign key by the first version of this migration is made
 *   again (it could hold nothing - the migration never finished).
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
        // a table left by the first version of this migration: on MySQL its foreign key failed
        // (a big integer column against the unsigned integer users.id) after the table was made -
        // empty, without the key; it is made again
        if (Schema::hasTable('js_servers_recipients') && Schema::getForeignKeys('js_servers_recipients') === []) {
            Schema::drop('js_servers_recipients');
        }
        if (!Schema::hasTable('js_servers_recipients')) {
            Schema::create('js_servers_recipients', function (Blueprint $table) {
                $table->id();
                // the same type as users.id (unsigned integer)
                $table->unsignedInteger('user_id')->unique();
                $table->timestamp('created_at')->nullable();
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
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
