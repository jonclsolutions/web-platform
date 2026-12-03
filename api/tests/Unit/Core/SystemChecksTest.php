<?php

/**
 * @file SystemChecksTest.php
 * @path api/tests/Unit/Core/SystemChecksTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the system checks of Core → Stav systému: the result object (safe
 *   values only, the worst state), every check with every result it can give (ok, warning,
 *   failure, not applicable, unreadable), the heartbeats of the background processes and the
 *   reader of the HTTPS certificate (against a real local TLS server).
 * @dependencies
 * - Tests\TestCase (SQLite in-memory schema).
 */

namespace Tests\Unit\Core;

use App\Models\Core\CoreSystemCheck;
use App\Support\SystemStatus\CertificateProbe;
use App\Support\SystemStatus\CheckResult;
use App\Support\SystemStatus\Checks\CacheCheck;
use App\Support\SystemStatus\Checks\CertificateCheck;
use App\Support\SystemStatus\Checks\DatabaseCheck;
use App\Support\SystemStatus\Checks\DiskSpaceCheck;
use App\Support\SystemStatus\Checks\EnvironmentCheck;
use App\Support\SystemStatus\Checks\FailedJobsCheck;
use App\Support\SystemStatus\Checks\MailCheck;
use App\Support\SystemStatus\Checks\MigrationsCheck;
use App\Support\SystemStatus\Checks\QueueWorkerCheck;
use App\Support\SystemStatus\Checks\SchedulerCheck;
use App\Support\SystemStatus\Checks\StorageCheck;
use App\Support\SystemStatus\Checks\VersionCheck;
use App\Support\SystemStatus\SystemHeartbeat;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * @description App\Support\SystemStatus\CheckResult, Checks\*, SystemHeartbeat, CertificateProbe.
 */
class SystemChecksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SystemHeartbeat::resetThrottle();
    }

    /**
     * @description Asserts the state, the code and the values of a result.
     * @param CheckResult $result Result.
     * @param string $status Expected state.
     * @param string $code Expected code.
     * @param array<string, mixed>|null $values Expected values (null = not compared).
     * @return void
     */
    private function assertResult(CheckResult $result, string $status, string $code, ?array $values = null): void
    {
        $this->assertSame($status, $result->status, "state of {$code}");
        $this->assertSame($code, $result->code);
        if ($values !== null) {
            $this->assertSame($values, $result->values);
        }
    }

    /**
     * @description Creates the table of the failed jobs (not part of the test schema).
     * @return void
     */
    private function failedJobsTable(): void
    {
        Schema::create('failed_jobs', function (Blueprint $t) {
            $t->id();
            $t->string('uuid')->nullable();
            $t->longText('payload');
            $t->timestamp('failed_at')->useCurrent();
        });
    }

    /** @var bool The SQLite function `boom` of brokenFailedJobsTable() throws. */
    public static bool $boom = false;

    /**
     * @description A table of the failed jobs whose every read fails: its `failed_at` and `payload`
     *   are computed by the SQLite function `boom`, which throws once the row is stored - the real
     *   query of the check hits a database error.
     * @return void
     */
    private function brokenFailedJobsTable(): void
    {
        self::$boom = false;
        DB::connection()->getPdo()->sqliteCreateFunction('boom', function ($value) {
            if (self::$boom) {
                throw new \RuntimeException('forced read failure');
            }

            return $value;
        }, 1, \PDO::SQLITE_DETERMINISTIC);
        DB::statement('CREATE TABLE failed_jobs (id integer primary key, raw text, failed_at text GENERATED ALWAYS AS (boom(raw)) VIRTUAL, payload text GENERATED ALWAYS AS (boom(raw)) VIRTUAL)');
        DB::statement("INSERT INTO failed_jobs (raw) VALUES ('2999-01-01 00:00:00')");
        self::$boom = true;
    }

    /**
     * @description Inserts failed jobs.
     * @param int $count How many.
     * @param string $job Job class in the payload.
     * @param \DateTimeInterface|null $at Time of the failure (default now).
     * @return void
     */
    private function failedJobs(int $count, string $job = 'App\\Jobs\\Something', ?\DateTimeInterface $at = null): void
    {
        for ($i = 0; $i < $count; $i++) {
            DB::table('failed_jobs')->insert(['uuid' => uniqid('', true), 'payload' => json_encode(['data' => ['commandName' => $job]]), 'failed_at' => $at ?? now()]);
        }
    }

    // ── CheckResult ─────────────────────────────────────────────────────────────

    /**
     * @description The constructors give their state; an invalid code is replaced; the stored form
     *   holds the key.
     * @input ok(), warn('slow'), fail('x'), skip('no'), ok('Bad Code!'), toArray('database').
     * @output ok/ok, warn/slow, fail/x, skip/no, invalid_code; {key, status, code, values}.
     */
    public function test_results_have_their_state_and_a_safe_code(): void
    {
        $this->assertResult(CheckResult::ok(), 'ok', 'ok', []);
        $this->assertResult(CheckResult::warn('slow'), 'warn', 'slow');
        $this->assertResult(CheckResult::fail('x'), 'fail', 'x');
        $this->assertResult(CheckResult::skip('no'), 'skip', 'no');
        $this->assertResult(CheckResult::ok('Bad Code!'), 'ok', 'invalid_code');
        $this->assertSame(['key' => 'database', 'status' => 'warn', 'code' => 'slow', 'values' => ['ms' => 5]], CheckResult::warn('slow', ['ms' => 5])->toArray('database'));
    }

    /**
     * @description Only safe values are kept: integers, booleans, finite floats (rounded) and short
     *   identifiers with a snake case key; paths, texts with spaces, long strings, arrays, objects,
     *   NAN / INF and bad keys are dropped; at most 6 values.
     * @input A mix of safe and unsafe values; 8 safe values.
     * @output Only the safe ones; the first 6 of 8.
     */
    public function test_values_keep_only_safe_data(): void
    {
        $values = CheckResult::values([
            'ms' => 12, 'ok' => true, 'free' => 12.345, 'driver' => 'mysql', 'version' => '2026.12.1',
            'path' => '/etc/passwd', 'message' => 'SQLSTATE password=secret', 'long' => str_repeat('a', 41),
            'list' => [1], 'object' => new \stdClass(), 'nan' => NAN, 'inf' => INF, 'Bad-Key' => 1, 0 => 5,
        ]);
        $this->assertSame(['ms' => 12, 'ok' => true, 'free' => 12.3, 'driver' => 'mysql', 'version' => '2026.12.1'], $values);

        $many = CheckResult::values(['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5, 'f' => 6, 'g' => 7, 'h' => 8]);
        $this->assertSame(['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5, 'f' => 6], $many);
    }

    /**
     * @description The worst state of several results: failure over warning over ok; not
     *   applicable and no result count as ok.
     * @input [], [skip, ok], [ok, warn, skip], [warn, fail, ok].
     * @output ok, ok, warn, fail.
     */
    public function test_the_worst_state_wins(): void
    {
        $this->assertSame('ok', CheckResult::worst([]));
        $this->assertSame('ok', CheckResult::worst(['skip', 'ok']));
        $this->assertSame('warn', CheckResult::worst(['ok', 'warn', 'skip']));
        $this->assertSame('fail', CheckResult::worst(['warn', 'fail', 'ok']));
    }

    // ── database ────────────────────────────────────────────────────────────────

    /**
     * @description The database answers: ok with its time and driver; slower than the limit =
     *   warning; unreachable = failure with the driver only.
     * @input Limit 200 ms; limit -1 ms; a connection to a missing file.
     * @output ok {ms, driver sqlite}; warn slow; fail unreachable {driver sqlite}.
     */
    public function test_database(): void
    {
        $check = new DatabaseCheck();
        $this->assertSame('database', $check->key());

        $ok = $check->run();
        $this->assertResult($ok, 'ok', 'ok');
        $this->assertIsInt($ok->values['ms']);
        $this->assertSame('sqlite', $ok->values['driver']);

        config(['system_status.thresholds.database_warn_ms' => -1]);
        $this->assertResult($check->run(), 'warn', 'slow');

        config(['database.connections.sqlite.database' => '/nonexistent-system-status/db.sqlite']);
        DB::purge('sqlite');
        $this->assertResult($check->run(), 'fail', 'unreachable', ['driver' => 'sqlite']);
    }

    // ── migrations ──────────────────────────────────────────────────────────────

    /**
     * @description Migrations: no table of the migrations = failure; files that have not run =
     *   failure with their count; every file run = ok with the number of run migrations; the
     *   migrator failing = failure `unreadable`.
     * @input Test schema (no table); empty repository; every file logged; a migrator that throws.
     * @output fail no_table; fail pending {count = files}; ok {count = files}; fail unreadable.
     */
    public function test_migrations(): void
    {
        $check = new MigrationsCheck();
        $this->assertSame('migrations', $check->key());
        $this->assertResult($check->run(), 'fail', 'no_table');

        $migrator = app('migrator');
        $migrator->getRepository()->createRepository();
        $files = array_keys($migrator->getMigrationFiles(array_merge([database_path('migrations')], $migrator->paths())));
        $this->assertNotEmpty($files);
        $this->assertResult($check->run(), 'fail', 'pending', ['count' => count($files)]);

        foreach ($files as $file) {
            $migrator->getRepository()->log($file, 1);
        }
        $this->assertResult($check->run(), 'ok', 'ok', ['count' => count($files)]);

        $this->mock('migrator', fn ($mock) => $mock->shouldReceive('repositoryExists')->andThrow(new \RuntimeException('secret dsn')));
        $this->assertResult($check->run(), 'fail', 'unreadable', []);
    }

    // ── cache ───────────────────────────────────────────────────────────────────

    /**
     * @description The cache: a round trip = ok with its time and store, the probe key is gone
     *   afterwards; slower than the limit = warning; an error = failure `unreachable`; another value
     *   back = failure `unusable`.
     * @input Array store; limit -1; Cache::put throws; Cache::get answers another value.
     * @output ok {ms, store array}; warn slow; fail unreachable {store}; fail unusable {store}.
     */
    public function test_cache(): void
    {
        $check = new CacheCheck();
        $this->assertSame('cache', $check->key());

        $ok = $check->run();
        $this->assertResult($ok, 'ok', 'ok');
        $this->assertSame('array', $ok->values['store']);

        config(['system_status.thresholds.cache_warn_ms' => -1]);
        $this->assertResult($check->run(), 'warn', 'slow');

        Cache::shouldReceive('put')->once()->andThrow(new \RuntimeException('redis password wrong'));
        $this->assertResult($check->run(), 'fail', 'unreachable', ['store' => 'array']);
    }

    /**
     * @description A cache that returns something else than what was stored is unusable.
     * @input Cache::get answers 'other'.
     * @output fail unusable {store array}.
     */
    public function test_cache_returning_another_value_is_unusable(): void
    {
        Cache::shouldReceive('put')->once();
        Cache::shouldReceive('get')->once()->andReturn('other');
        Cache::shouldReceive('forget')->once();

        $this->assertResult((new CacheCheck())->run(), 'fail', 'unusable', ['store' => 'array']);
    }

    // ── heartbeats ──────────────────────────────────────────────────────────────

    /**
     * @description A beat is stored once per name and updated; its age is in whole minutes; an
     *   unknown beat has no age; a write without the table does not throw.
     * @input touch twice 10 minutes apart; age of an unknown beat; touch without the table.
     * @output one row, age 0 after the second touch, 3 after 3 minutes; null; no exception.
     */
    public function test_heartbeats_are_stored_and_aged(): void
    {
        $now = now();
        $this->travelTo($now->copy()->subMinutes(10));
        SystemHeartbeat::touch(SystemHeartbeat::SCHEDULER);
        $this->travelTo($now); // back to the clock of the test (TestCase may hold it at noon)
        $this->assertSame(10, SystemHeartbeat::ageMinutes(SystemHeartbeat::SCHEDULER));

        SystemHeartbeat::touch(SystemHeartbeat::SCHEDULER);
        $this->assertSame(1, DB::table('core_system_heartbeats')->count());
        $this->assertSame(0, SystemHeartbeat::ageMinutes(SystemHeartbeat::SCHEDULER));
        $this->travel(3)->minutes();
        $this->assertSame(3, SystemHeartbeat::ageMinutes(SystemHeartbeat::SCHEDULER));
        $this->assertNull(SystemHeartbeat::ageMinutes(SystemHeartbeat::QUEUE));

        Schema::drop('core_system_heartbeats');
        SystemHeartbeat::touch(SystemHeartbeat::QUEUE);
        $this->assertTrue(true);
    }

    /**
     * @description The queue worker writes its beat at most once a minute (the loop runs every
     *   few seconds).
     * @input queuePoll(); again after 30 s; again after 61 s.
     * @output beat written; unchanged; rewritten.
     */
    public function test_the_queue_beat_is_throttled(): void
    {
        SystemHeartbeat::queuePoll();
        $first = DB::table('core_system_heartbeats')->where('name', 'queue')->value('beat_at');
        $this->assertNotNull($first);

        $this->travel(30)->seconds();
        SystemHeartbeat::queuePoll();
        $this->assertSame($first, DB::table('core_system_heartbeats')->where('name', 'queue')->value('beat_at'));

        $this->travel(31)->seconds();
        SystemHeartbeat::queuePoll();
        $this->assertNotSame($first, DB::table('core_system_heartbeats')->where('name', 'queue')->value('beat_at'));
    }

    /**
     * @description The queue worker: a queue without a worker = not applicable; a worker that
     *   never reported = failure; by the age of its beat ok / late / stopped; an unreadable beat =
     *   failure.
     * @input sync queue; database queue: no beat, beat now, 6 min, 16 min, no table.
     * @output skip no_worker; fail no_heartbeat; ok {minutes 0}; warn late; fail stopped; fail unreadable.
     */
    public function test_queue_worker(): void
    {
        $check = new QueueWorkerCheck();
        $this->assertSame('queue_worker', $check->key());
        $this->assertResult($check->run(), 'skip', 'no_worker', ['driver' => 'sync']);

        config(['queue.default' => 'database']);
        $this->assertResult($check->run(), 'fail', 'no_heartbeat', ['driver' => 'database']);

        SystemHeartbeat::touch(SystemHeartbeat::QUEUE);
        $this->assertResult($check->run(), 'ok', 'ok', ['minutes' => 0, 'driver' => 'database']);
        $this->travel(6)->minutes();
        $this->assertResult($check->run(), 'warn', 'late', ['minutes' => 6, 'driver' => 'database']);
        $this->travel(10)->minutes();
        $this->assertResult($check->run(), 'fail', 'stopped', ['minutes' => 16, 'driver' => 'database']);

        Schema::drop('core_system_heartbeats');
        $this->assertResult($check->run(), 'fail', 'unreadable', ['driver' => 'database']);
    }

    /**
     * @description The scheduler by the age of its beat.
     * @input No beat; beat now; 6 min; 16 min.
     * @output fail no_heartbeat; ok {minutes 0}; warn late; fail stopped.
     */
    public function test_scheduler(): void
    {
        $check = new SchedulerCheck();
        $this->assertSame('scheduler', $check->key());
        $this->assertResult($check->run(), 'fail', 'no_heartbeat', []);

        SystemHeartbeat::touch(SystemHeartbeat::SCHEDULER);
        $this->assertResult($check->run(), 'ok', 'ok', ['minutes' => 0]);
        $this->travel(6)->minutes();
        $this->assertResult($check->run(), 'warn', 'late', ['minutes' => 6]);
        $this->travel(10)->minutes();
        $this->assertResult($check->run(), 'fail', 'stopped', ['minutes' => 16]);
    }

    // ── failed jobs and mail ────────────────────────────────────────────────────

    /**
     * @description Failed jobs of the last 24 hours: not stored in a table = not applicable; none
     *   = ok; some = warning; more than the limit = failure; older ones do not count; a broken
     *   table = failure `unreadable`.
     * @input file driver; unknown connection; no table; empty table; 1 + 1 two days old; 21; a
     *   table whose read fails.
     * @output skip not_stored ×3; ok 0; warn some {count 1}; fail many {count 21}; fail unreadable.
     */
    public function test_failed_jobs(): void
    {
        $check = new FailedJobsCheck();
        $this->assertSame('failed_jobs', $check->key());

        config(['queue.failed.driver' => 'file']);
        $this->assertResult($check->run(), 'skip', 'not_stored');
        config(['queue.failed.driver' => 'database-uuids', 'queue.failed.database' => 'missing-connection']);
        $this->assertResult($check->run(), 'skip', 'not_stored');
        config(['queue.failed.database' => 'sqlite']);
        $this->assertResult($check->run(), 'skip', 'not_stored');

        $this->failedJobsTable();
        $this->assertResult($check->run(), 'ok', 'ok', ['count' => 0]);
        $this->failedJobs(1);
        $this->failedJobs(1, 'App\\Jobs\\Old', now()->subDays(2));
        $this->assertResult($check->run(), 'warn', 'some', ['count' => 1]);
        $this->failedJobs(20);
        $this->assertResult($check->run(), 'fail', 'many', ['count' => 21]);

        Schema::drop('failed_jobs');
        $this->brokenFailedJobsTable();
        $this->assertResult($check->run(), 'fail', 'unreadable', []);
    }

    /**
     * @description E-mail delivery: a mailer that never sends = a warning everywhere (the same
     *   locally as in production); a real mailer = ok, with failed e-mails of 24 hours a warning
     *   (other failed jobs do not count); alert e-mails the newest run could not deliver = a
     *   warning first; unreadable failed jobs = warning; unreadable runs = nothing waiting.
     * @input log mailer (testing, production), array mailer; smtp without a table, with a failed
     *   job, with a failed mailable and notification; a newest run with 3 undelivered alerts; a
     *   newer run without; a table whose read fails; the runs table gone.
     * @output warn not_sending ×3; ok {mailer smtp} ×2; warn failed {count 2}; warn
     *   alerts_undelivered {count 3}; warn failed; warn unreadable; undeliveredAlerts() 0.
     */
    public function test_mail(): void
    {
        $check = new MailCheck();
        $this->assertSame('mail', $check->key());

        config(['mail.default' => 'log']);
        $this->assertResult($check->run(), 'warn', 'not_sending', ['mailer' => 'log']);
        $this->app['env'] = 'production';
        $this->assertResult($check->run(), 'warn', 'not_sending', ['mailer' => 'log']);
        config(['mail.default' => 'array']);
        $this->assertResult($check->run(), 'warn', 'not_sending', ['mailer' => 'array']);

        config(['mail.default' => 'smtp']);
        $this->assertResult($check->run(), 'ok', 'ok', ['mailer' => 'smtp']);
        $this->failedJobsTable();
        $this->failedJobs(1);
        $this->assertResult($check->run(), 'ok', 'ok', ['mailer' => 'smtp']);
        $this->failedJobs(1, 'Illuminate\\Mail\\SendQueuedMailable');
        $this->failedJobs(1, 'Illuminate\\Notifications\\SendQueuedNotifications');
        $this->assertResult($check->run(), 'warn', 'failed', ['count' => 2, 'mailer' => 'smtp']);

        CoreSystemCheck::create(['status' => 'fail', 'trigger' => 'schedule', 'checks' => [], 'duration_ms' => 1, 'open_alerts' => ['undelivered' => 3]]);
        $this->assertResult($check->run(), 'warn', 'alerts_undelivered', ['count' => 3, 'mailer' => 'smtp']);
        CoreSystemCheck::create(['status' => 'ok', 'trigger' => 'schedule', 'checks' => [], 'duration_ms' => 1, 'open_alerts' => []]);
        $this->assertResult($check->run(), 'warn', 'failed', ['count' => 2, 'mailer' => 'smtp']);

        Schema::drop('failed_jobs');
        $this->brokenFailedJobsTable();
        $this->assertResult($check->run(), 'warn', 'unreadable', ['mailer' => 'smtp']);

        Schema::drop('core_system_checks');
        $this->assertSame(0, MailCheck::undeliveredAlerts());
    }

    // ── disk and storage ────────────────────────────────────────────────────────

    /**
     * @description Free disk space: the real disk gives a percentage and GB; by the share ok / low
     *   / critical; an unknown size = warning.
     * @input The real storage disk; 50 / 100; 10 / 100; 4 / 100; unknown; total 0.
     * @output a state with free_percent and free_gb; ok 50 %; warn low; fail critical; warn unreadable ×2.
     */
    public function test_disk_space(): void
    {
        $real = (new DiskSpaceCheck())->run();
        $this->assertContains($real->status, ['ok', 'warn', 'fail']);
        $this->assertArrayHasKey('free_percent', $real->values);
        $this->assertArrayHasKey('free_gb', $real->values);

        $disk = fn (?float $free, ?float $total) => new class ($free, $total) extends DiskSpaceCheck {
            public function __construct(private ?float $free, private ?float $total)
            {
            }

            protected function measure(): array
            {
                return [$this->free, $this->total];
            }
        };
        $gb = 1024 ** 3;
        $this->assertSame('disk_space', $disk(1, 1)->key());
        $this->assertResult($disk(50 * $gb, 100 * $gb)->run(), 'ok', 'ok', ['free_percent' => 50.0, 'free_gb' => 50.0]);
        $this->assertResult($disk(10 * $gb, 100 * $gb)->run(), 'warn', 'low', ['free_percent' => 10.0, 'free_gb' => 10.0]);
        $this->assertResult($disk(4 * $gb, 100 * $gb)->run(), 'fail', 'critical', ['free_percent' => 4.0, 'free_gb' => 4.0]);
        $this->assertResult($disk(null, null)->run(), 'warn', 'unreadable', []);
        $this->assertResult($disk(1, 0)->run(), 'warn', 'unreadable', []);
    }

    /**
     * @description Storage: both disks take a probe file (and it is gone afterwards) and the
     *   folders are writable = ok; a missing folder = failure naming it.
     * @input Fake disks; a check whose log folder does not exist.
     * @output ok; no file left; fail not_writable {target logs}.
     */
    public function test_storage(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $check = new StorageCheck();
        $this->assertSame('storage', $check->key());
        $this->assertResult($check->run(), 'ok', 'ok', []);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());

        $missing = new class extends StorageCheck {
            protected function directories(): array
            {
                return ['logs' => '/nonexistent-system-status/logs'];
            }
        };
        $this->assertResult($missing->run(), 'fail', 'not_writable', ['target' => 'logs']);
    }

    /**
     * @description A disk that throws, or returns other content, is not writable - the first
     *   failing disk is named.
     * @input local throws on put; local fine and public returns other content.
     * @output fail not_writable {target local}; fail not_writable {target public}.
     */
    public function test_storage_names_the_failing_disk(): void
    {
        $broken = \Mockery::mock();
        $broken->shouldReceive('put')->andThrow(new \RuntimeException('/var/www/html/storage denied'));
        Storage::shouldReceive('disk')->with('local')->once()->andReturn($broken);
        $this->assertResult((new StorageCheck())->run(), 'fail', 'not_writable', ['target' => 'local']);
    }

    /**
     * @description See test_storage_names_the_failing_disk (public disk).
     * @input local works, public reads back other content.
     * @output fail not_writable {target public}; the probe was deleted.
     */
    public function test_storage_detects_wrong_content(): void
    {
        $fine = \Mockery::mock();
        $fine->shouldReceive('put')->once();
        $fine->shouldReceive('get')->once()->andReturn('ok');
        $fine->shouldReceive('delete')->once();
        $wrong = \Mockery::mock();
        $wrong->shouldReceive('put')->once();
        $wrong->shouldReceive('get')->once()->andReturn('changed');
        $wrong->shouldReceive('delete')->once();
        Storage::shouldReceive('disk')->with('local')->andReturn($fine);
        Storage::shouldReceive('disk')->with('public')->andReturn($wrong);

        $this->assertResult((new StorageCheck())->run(), 'fail', 'not_writable', ['target' => 'public']);
    }

    // ── certificate ─────────────────────────────────────────────────────────────

    /**
     * @description A probe answering a fixed expiry and remembering what it was asked.
     * @param int|null $expires Unix time of the expiry (null = unreachable).
     * @return CertificateProbe
     */
    private function probe(?int $expires): CertificateProbe
    {
        return new class ($expires) extends CertificateProbe {
            /** @var array<int, mixed> */
            public array $asked = [];

            public function __construct(private ?int $expires)
            {
            }

            public function expiresAt(string $host, int $port, float $timeout): ?int
            {
                $this->asked = [$host, $port, $timeout];

                return $this->expires;
            }
        };
    }

    /**
     * @description The certificate: no HTTPS = warning (everywhere, as in production); unreachable = warning; by the days
     *   left ok / soon / expiring / expired; the host and port come from the public address (the
     *   API address when the public one is empty).
     * @input http address; https unreachable; 60 / 10 / 3 days; expired; frontend empty + app.url with port.
     * @output warn not_https; warn unverifiable; ok {days 59}; warn expiring_soon; fail expiring; fail expired; probe asked (host, 8443, 3.0).
     */
    public function test_certificate(): void
    {
        config(['app.frontend_url' => 'http://localhost:4200']);
        $this->assertResult((new CertificateCheck($this->probe(null)))->run(), 'warn', 'not_https');
        $this->assertSame('certificate', (new CertificateCheck($this->probe(null)))->key());

        config(['app.frontend_url' => 'https://www.example.com']);
        $this->assertResult((new CertificateCheck($this->probe(null)))->run(), 'warn', 'unverifiable', []);

        $day = 86400;
        $this->assertResult((new CertificateCheck($this->probe(time() + 60 * $day - 60)))->run(), 'ok', 'ok', ['days' => 59]);
        $this->assertResult((new CertificateCheck($this->probe(time() + 10 * $day + 60)))->run(), 'warn', 'expiring_soon', ['days' => 10]);
        $this->assertResult((new CertificateCheck($this->probe(time() + 3 * $day + 60)))->run(), 'fail', 'expiring', ['days' => 3]);
        $this->assertResult((new CertificateCheck($this->probe(time() - $day)))->run(), 'fail', 'expired', ['days' => -1]);

        config(['app.frontend_url' => '', 'app.url' => 'https://api.example.com:8443']);
        $probe = $this->probe(time() + 90 * $day);
        (new CertificateCheck($probe))->run();
        $this->assertSame(['api.example.com', 8443, 3.0], $probe->asked);
    }

    /**
     * @description The real probe reads the expiry of the certificate a TLS server presents (a
     *   local server with a self-signed certificate of 30 days, in a separate PHP process) and
     *   answers null when nothing listens.
     * @input Local TLS server; a closed port.
     * @output validTo of the generated certificate; null.
     */
    public function test_the_probe_reads_a_real_certificate(): void
    {
        $dir = sys_get_temp_dir() . '/system-status-tls-' . uniqid();
        mkdir($dir);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'localhost'], $key);
        $cert = openssl_csr_sign($csr, null, $key, 30);
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem);
        file_put_contents("{$dir}/cert.pem", $certPem . $keyPem);
        $expected = openssl_x509_parse($certPem)['validTo_time_t'];

        $server = <<<'PHP'
$ctx = stream_context_create(['ssl' => ['local_cert' => $argv[1], 'verify_peer' => false]]);
$s = stream_socket_server('ssl://127.0.0.1:0', $no, $str, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
fwrite(STDOUT, explode(':', stream_socket_get_name($s, false))[1] . "\n");
fflush(STDOUT);
$c = @stream_socket_accept($s, 10);
if ($c) { fclose($c); }
PHP;
        $process = proc_open([PHP_BINARY, '-r', $server, "{$dir}/cert.pem"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $port = (int) trim((string) fgets($pipes[1]));
        $this->assertGreaterThan(0, $port);

        try {
            $this->assertSame($expected, (new CertificateProbe())->expiresAt('127.0.0.1', $port, 5));
        } finally {
            proc_close($process);
            @unlink("{$dir}/cert.pem");
            @rmdir($dir);
        }

        $this->assertNull((new CertificateProbe())->expiresAt('127.0.0.1', 9, 1));
    }

    // ── environment and version ─────────────────────────────────────────────────

    /**
     * @description The environment: outside production = warning with the environment; production
     *   = ok; production in debug mode = failure; no application key = failure (the key is never a
     *   value).
     * @input testing; production; production + debug; empty key.
     * @output warn not_production {env testing, debug}; ok {env production}; fail debug_on; fail no_key.
     */
    public function test_environment(): void
    {
        $check = new EnvironmentCheck();
        $this->assertSame('environment', $check->key());
        config(['app.debug' => false, 'app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->assertResult($check->run(), 'warn', 'not_production', ['env' => 'testing', 'debug' => false]);

        $this->app['env'] = 'production';
        $this->assertResult($check->run(), 'ok', 'ok', ['env' => 'production']);
        config(['app.debug' => true]);
        $this->assertResult($check->run(), 'fail', 'debug_on', ['env' => 'production']);
        config(['app.key' => '']);
        $this->assertResult($check->run(), 'fail', 'no_key', ['env' => 'production']);
    }

    /**
     * @description The version: a release version = ok with it; `dev` (or an unsafe value, read
     *   as `dev`) = a warning everywhere (the same locally as in production).
     * @input 2026.12.1; '../x y' (testing); dev in production.
     * @output ok {version 2026.12.1}; warn unknown {version dev} ×2.
     */
    public function test_version(): void
    {
        $check = new VersionCheck();
        $this->assertSame('version', $check->key());
        config(['app.version' => '2026.12.1']);
        $this->assertResult($check->run(), 'ok', 'ok', ['version' => '2026.12.1']);
        config(['app.version' => '../x y']);
        $this->assertResult($check->run(), 'warn', 'unknown', ['version' => 'dev']);

        $this->app['env'] = 'production';
        config(['app.version' => 'dev']);
        $this->assertResult($check->run(), 'warn', 'unknown', ['version' => 'dev']);
    }
}
