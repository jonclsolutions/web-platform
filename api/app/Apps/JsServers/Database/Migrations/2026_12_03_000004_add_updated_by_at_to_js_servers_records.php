<?php
/**
 * @file 2026_12_03_000004_add_updated_by_at_to_js_servers_records.php
 * @path api/app/Apps/JsServers/Database/Migrations/2026_12_03_000004_add_updated_by_at_to_js_servers_records.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The time of the last author of a record (`updated_by_at`, issue #82, audit
 *   2026-12-03 #1) on the tables of js servers with an author: "Naposledy upravil" shows when
 *   that author changed it - `updated_at` moves also with what the application changes by itself.
 *   Older rows stay null (the time of their last author is not known).
 * @note down() removes the column again.
 * @dependencies Authorship
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @description Tables with an author (the same as the migration of the author). */
    private const TABLES = [
        'js_servers_servers',
        'js_servers_recipients',
    ];

    /**
     * @description Adds the column.
     * @return void
     */
    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Authorship::addUpdatedAt($table);
        }
    }

    /**
     * @description Removes the column.
     * @return void
     */
    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Authorship::dropUpdatedAt($table);
        }
    }
};
