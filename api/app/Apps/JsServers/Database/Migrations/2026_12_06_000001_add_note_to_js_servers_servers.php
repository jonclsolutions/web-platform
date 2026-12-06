<?php
/**
 * @file 2026_12_06_000001_add_note_to_js_servers_servers.php
 * @path app/Apps/JsServers/Database/Migrations/2026_12_06_000001_add_note_to_js_servers_servers.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Own note of the administrators to a watched server (issue #89) - e.g. what runs
 *   there, who looks after it, where the hosting is; shown in the list and on the detail. Up to
 *   1000 characters (ServerRequest::NOTE_MAX), null without a note.
 * @note Internal text of the administrators; the hint of the form says not to write passwords or
 *   personal data there (the note is in the history of the record).
 * @dependencies js_servers_servers
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the column `note` after the domain.
     * @return void
     */
    public function up(): void
    {
        Schema::table('js_servers_servers', function (Blueprint $table) {
            $table->text('note')->nullable()->after('domain');
        });
    }

    /**
     * @description Drops the column `note`.
     * @return void
     */
    public function down(): void
    {
        Schema::table('js_servers_servers', function (Blueprint $table) {
            $table->dropColumn('note');
        });
    }
};
