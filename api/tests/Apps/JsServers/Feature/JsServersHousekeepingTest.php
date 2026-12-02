<?php

/**
 * @file JsServersHousekeepingTest.php
 * @path api/tests/Apps/JsServers/Feature/JsServersHousekeepingTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Keeping the data of JS Servery in order: its audit log is deleted by the core
 *   `audit_logs` retention like every other log (GDPR storage limitation), and the migration
 *   2026_12_02_000004 fills the new columns of the existing servers.
 * @dependencies Tests\TestCase.
 */

namespace Tests\Apps\JsServers\Feature;

use App\Apps\JsServers\Models\JsServersLog;
use App\Apps\JsServers\Models\JsServersReport;
use App\Apps\JsServers\Models\JsServersServer;
use App\Apps\JsServers\Services\JsServersRetentionSource;
use App\Services\Retention\RetentionPurgeService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * @description JsServersRetentionSource and the migration of the tracking columns.
 */
class JsServersHousekeepingTest extends TestCase
{
    /**
     * @description The audit log of JS Servery is part of the `audit_logs` retention: counted and
     *   deleted before the cut-off, newer rows kept; the source has no data of its own.
     * @input Two log rows 800 and 10 days old; countAuditLogs and purge('audit_logs') with the
     *   cut-off 730 days ago.
     * @output The source registered (auditLogModels [JsServersLog], defaults [], cleanUp [],
     *   purge 0); counted 1; deleted 1; the newer row stays.
     */
    public function test_its_log_follows_the_retention(): void
    {
        $source = new JsServersRetentionSource();
        $this->assertSame([[JsServersLog::class], [], [], 0], [$source->auditLogModels(), $source->defaults(), $source->cleanUp(), $source->purge('x', now())]);
        $this->assertContains(JsServersRetentionSource::class, array_map(fn ($s) => $s::class, RetentionPurgeService::sources()));

        $row = fn (int $days) => DB::table('js_servers_logs')->insertGetId([
            'created_at' => now()->subDays($days), 'origin' => '10.0.0.1', 'event_type' => 'create', 'module' => 'JsServersServer',
            'description' => 'Server added', 'user_id_plain' => '1', 'user_plain' => 'admin@example.cz',
        ]);
        $row(800);
        $kept = $row(10);
        $service = app(RetentionPurgeService::class);
        $cutoff = now()->subDays(730);

        $this->assertSame(1, DB::table('js_servers_logs')->where('created_at', '<', $cutoff)->count());
        $this->assertGreaterThanOrEqual(1, $service->countAuditLogs($cutoff));
        $service->purge('audit_logs', $cutoff);
        $this->assertSame([$kept], DB::table('js_servers_logs')->pluck('id')->all());
    }

    /**
     * @description The migration adds the tracking columns and fills them: the first report from
     *   the kept reports (else the last report), blocked_at from the last change of a blocked
     *   server; a server without reports stays empty; running it again changes nothing.
     * @input The table without the 4 columns; servers: with reports at 10:00 and 11:00 (last report
     *   11:00); without kept reports but a last report 09:00; blocked (updated 08:00); never
     *   reported; up() twice.
     * @output first_report_at 10:00 / 09:00 / null / null; blocked_at only the blocked one 08:00;
     *   refused_* null.
     */
    public function test_the_migration_fills_the_columns(): void
    {
        Schema::table('js_servers_servers', function (Blueprint $t) {
            $t->dropColumn(['first_report_at', 'blocked_at', 'refused_at', 'refused_reason']);
        });
        $server = function (string $suffix, array $columns): int {
            return DB::table('js_servers_servers')->insertGetId($columns + [
                'name' => $suffix, 'domain' => "{$suffix}.cz", 'report_id' => 'srv_' . str_pad($suffix, 24, '0', STR_PAD_LEFT),
                'secret' => 'x', 'is_blocked' => false, 'created_at' => '2026-12-01 07:00:00', 'updated_at' => '2026-12-01 07:00:00',
            ]);
        };
        $reported = $server('aaaa', ['last_report_at' => '2026-12-01 11:00:00']);
        foreach (['10:00', '11:00'] as $time) {
            DB::table('js_servers_reports')->insert([
                'server_id' => $reported, 'nonce' => bin2hex(random_bytes(16)), 'received_at' => "2026-12-01 {$time}:00", 'status' => 'ok',
                'trigger' => 'schedule', 'run_id' => 1, 'duration_ms' => 1, 'version' => '1', 'environment' => 'production',
                'failed' => 0, 'warnings' => 0, 'checks' => '[]',
            ]);
        }
        $pruned = $server('bbbb', ['last_report_at' => '2026-12-01 09:00:00']);
        $blocked = $server('cccc', ['is_blocked' => true, 'updated_at' => '2026-12-01 08:00:00']);
        $never = $server('dddd', []);

        $migration = require base_path('app/Apps/JsServers/Database/Migrations/2026_12_02_000004_add_tracking_to_js_servers_servers.php');
        $migration->up();
        $migration->up();

        $value = fn (int $id, string $column) => DB::table('js_servers_servers')->where('id', $id)->value($column);
        $this->assertSame(['2026-12-01 10:00:00', '2026-12-01 09:00:00', null, null],
            array_map(fn ($id) => $value($id, 'first_report_at'), [$reported, $pruned, $blocked, $never]));
        $this->assertSame([null, null, '2026-12-01 08:00:00', null],
            array_map(fn ($id) => $value($id, 'blocked_at'), [$reported, $pruned, $blocked, $never]));
        $this->assertSame([null, null], [$value($reported, 'refused_at'), $value($reported, 'refused_reason')]);
        $this->assertSame(2, JsServersReport::count());
        $this->assertSame('2026-12-01 10:00:00', (string) JsServersServer::find($reported)->first_report_at);
        $this->assertInstanceOf(Carbon::class, JsServersServer::find($pruned)->first_report_at);
    }
}
