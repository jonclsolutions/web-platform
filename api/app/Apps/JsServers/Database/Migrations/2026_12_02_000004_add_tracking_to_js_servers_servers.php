<?php
/**
 * @file 2026_12_02_000004_add_tracking_to_js_servers_servers.php
 * @path app/Apps/JsServers/Database/Migrations/2026_12_02_000004_add_tracking_to_js_servers_servers.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description What the history and the detail of a server need to explain it:
 *   - `first_report_at` - the first accepted report (the history marks hours without a report as
 *     silent only after it); filled from the kept reports or the last one;
 *   - `blocked_at` - since when it is blocked (no silent hours while blocked); filled with the last
 *     change of a blocked server;
 *   - `refused_at` / `refused_reason` - the last refused report of a known server (time | blocked |
 *     signature | invalid | replay), so a wrong key or clock is seen without the server log.
 * @note Technical data only.
 * @dependencies js_servers_servers, js_servers_reports
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @description Adds the columns and fills them for the existing servers.
     */
    public function up(): void
    {
        if (Schema::hasColumn('js_servers_servers', 'first_report_at')) {
            return;
        }
        Schema::table('js_servers_servers', function (Blueprint $table) {
            $table->timestamp('first_report_at')->nullable()->after('is_blocked');
            $table->timestamp('blocked_at')->nullable()->after('first_report_at');
            $table->timestamp('refused_at')->nullable()->after('last_warnings');
            $table->string('refused_reason', 16)->nullable()->after('refused_at');
        });

        foreach (DB::table('js_servers_servers')->get(['id', 'is_blocked', 'last_report_at', 'updated_at']) as $server) {
            $first = DB::table('js_servers_reports')->where('server_id', $server->id)->min('received_at') ?? $server->last_report_at;
            DB::table('js_servers_servers')->where('id', $server->id)->update([
                'first_report_at' => $first,
                'blocked_at'      => $server->is_blocked ? $server->updated_at : null,
            ]);
        }
    }

    /**
     * @description Drops the columns.
     */
    public function down(): void
    {
        if (!Schema::hasColumn('js_servers_servers', 'first_report_at')) {
            return;
        }
        Schema::table('js_servers_servers', function (Blueprint $table) {
            $table->dropColumn(['first_report_at', 'blocked_at', 'refused_at', 'refused_reason']);
        });
    }
};
