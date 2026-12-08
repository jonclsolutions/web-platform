<?php

/**
 * @file DemoCoreDataCommandTest.php
 * @path api/tests/Feature/Core/DemoCoreDataCommandTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of `php artisan demo:core` (DemoCoreDataCommand): it refuses to run
 *   outside a local installation, writes marked demo rows (log, security events with their
 *   requests, cookie consents, calendar of the local test account) without creating any account,
 *   repeats without doubling and `--remove` deletes only the demo rows.
 * @dependencies
 * - Tests\TestCase (InteractsWithAccounts); the clock frozen at 2026-12-07 10:00 UTC.
 */

namespace Tests\Feature\Core;

use App\Console\Commands\DemoCoreDataCommand;
use App\Models\Core\CoreLog;
use App\Models\Core\CoreSecurityEvent;
use App\Models\Legal\CookieConsent;
use App\Models\User;
use Database\Seeders\DevelopmentSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * @description php artisan demo:core [--days] [--remove].
 */
class DemoCoreDataCommandTest extends TestCase
{
    /**
     * @description Freezes the clock.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 10:00:00');
    }

    /**
     * @description Unfreezes the clock.
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @description Outside APP_ENV=local nothing is written.
     * @input Environment testing; demo:core.
     * @output Exit 1 with the reason; no log row.
     */
    public function test_refuses_outside_a_local_installation(): void
    {
        $this->artisan('demo:core')->expectsOutputToContain('local installation')->assertExitCode(1);
        $this->assertSame(0, CoreLog::count());
    }

    /**
     * @description A local run fills the core with marked rows over the period and creates no
     *   account; a second run replaces them (no doubling); a bad --days is refused; --remove
     *   deletes only the demo rows (a real log row stays).
     * @input Local; the test account + one more; a real log row; demo:core --days=14 twice;
     *   --days=3; --remove.
     * @output Log rows all "[demo] " with sign-ins naming existing accounts; security events with
     *   "demo" and a request each; consents "de300000-…"; 6 calendar events of the test account;
     *   nothing in the future; the same counts after the second run; the number of accounts unchanged; exit 1 for 3;
     *   after --remove only the real row and no demo data.
     */
    public function test_writes_marked_rows_and_removes_only_them(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        $owner = $this->user(['user_email' => DevelopmentSeeder::TEST_EMAIL]);
        $this->user();
        $accounts = User::count();
        CoreLog::query()->insert(['origin' => '10.0.0.1', 'event_type' => 'update', 'module' => 'CoreRole', 'description' => 'Real row', 'created_at' => now()]);

        $this->artisan('demo:core', ['--days' => 14])->assertExitCode(0);
        $counts = [CoreLog::count(), CoreSecurityEvent::count(), CookieConsent::count(), DB::table('core_calendar_events')->count()];
        $this->assertGreaterThan(50, $counts[0]);
        $this->assertGreaterThan(0, $counts[1]);
        $this->assertGreaterThan(0, $counts[2]);
        $this->assertSame(6, $counts[3]);
        $this->assertSame(1, CoreLog::where('description', 'not like', '[demo] %')->count());
        $this->assertTrue(CoreLog::where('event_type', 'login_success')->get()->every(fn (CoreLog $row) => $row->affected_entity_type === 'User' && User::whereKey($row->affected_entity_id)->exists()));
        $this->assertSame(CoreSecurityEvent::count(), DB::table('core_security_event_hits')->count());
        $this->assertSame(0, CookieConsent::where('consent_id', 'not like', DemoCoreDataCommand::CONSENT_PREFIX . '%')->count());
        $this->assertSame(6, DB::table('core_calendar_events')->where('user_id', $owner->id)->where('title', 'like', '[demo] %')->count());
        $this->assertTrue(CoreLog::where('created_at', '<', now()->subDays(15))->doesntExist());
        $this->assertTrue(CoreLog::where('created_at', '>', now())->doesntExist());
        $this->assertTrue(CookieConsent::where('created_at', '>', now())->doesntExist());

        $this->artisan('demo:core', ['--days' => 14])->assertExitCode(0);
        $this->assertSame($counts, [CoreLog::count(), CoreSecurityEvent::count(), CookieConsent::count(), DB::table('core_calendar_events')->count()]);
        $this->assertSame($accounts, User::count());

        $this->artisan('demo:core', ['--days' => 3])->assertExitCode(1);

        $this->artisan('demo:core', ['--remove' => true])->assertExitCode(0);
        $this->assertSame(['Real row'], CoreLog::pluck('description')->all());
        $this->assertSame([0, 0, 0, 0], [CoreSecurityEvent::count(), DB::table('core_security_event_hits')->count(), CookieConsent::count(), DB::table('core_calendar_events')->count()]);
    }
}
