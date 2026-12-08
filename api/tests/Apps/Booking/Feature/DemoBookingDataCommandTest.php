<?php

/**
 * @file DemoBookingDataCommandTest.php
 * @path api/tests/Apps/Booking/Feature/DemoBookingDataCommandTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of `php artisan demo:booking` (DemoBookingDataCommand): it refuses to run outside a local
 *   installation; a local run writes marked demo records over the period (two archived demo events reachable only by their link, reservations of the past, today and the next week, log rows) that the
 *   dashboard shows, repeats without doubling, and `--remove` deletes only the demo records.
 * @dependencies
 * - Tests\TestCase (InteractsWithAccounts), BookingFixtures; the clock frozen at 2026-12-07 10:00 UTC.
 */

namespace Tests\Apps\Booking\Feature;

use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingReservation;
use Tests\Apps\Booking\Support\BookingFixtures;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * @description php artisan demo:booking [--days] [--remove].
 */
class DemoBookingDataCommandTest extends TestCase
{
    use BookingFixtures;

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
     * @input Environment testing; demo:booking.
     * @output Exit 1 with the reason; no demo record.
     */
    public function test_refuses_outside_a_local_installation(): void
    {
        $this->artisan('demo:booking')->expectsOutputToContain('local installation')->assertExitCode(1);
        $this->assertSame(0, BookingEvent::count() + BookingLog::count());
    }

    /**
     * @description A local run writes marked records that the dashboard shows; a second run
     *   replaces them; a bad --days is refused; --remove deletes only the demo records.
     * @input Local; a real record; demo:booking --days=30 twice; --days=3; --remove; the dashboard as
     *   the sysadmin.
     * @output two archived link-only events; reservations attended / no-show / cancelled (with the moment of the cancellation) and upcoming confirmed ones; no log row in the future; the same counts after the second run; exit 1 for 3; the dashboard has reservations, visits, persons, cancellations > 0; after --remove only the real event with its reservation and the real log row.
     */
    public function test_writes_marked_records_and_removes_only_them(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        $event = $this->event(['name' => 'Real event']);
        $this->reserve($event, '2026-12-08 09:00', 60);
        BookingLog::query()->insert(['origin' => '10.0.0.1', 'event_type' => 'event_updated', 'module' => 'BookingEvent', 'description' => 'Real row', 'created_at' => now()]);
        $this->artisan('demo:booking --days=30')->assertExitCode(0);
        $demo = BookingEvent::where('name', 'like', '[demo] %');
        $this->assertSame([2, 2, 2], [(clone $demo)->count(), (clone $demo)->where('status', 'archived')->count(), (clone $demo)->where('visibility', 'link')->count()]);
        $ids = (clone $demo)->pluck('id');
        foreach (['attended', 'no_show', 'confirmed'] as $status) {
            $this->assertGreaterThan(0, BookingReservation::whereIn('event_id', $ids)->where('status', $status)->count(), $status);
        }
        $this->assertGreaterThan(0, BookingReservation::whereIn('event_id', $ids)->where('starts_at', '>', now()->addDay())->count());
        $this->assertSame(0, BookingReservation::whereIn('event_id', $ids)->whereIn('status', BookingReservation::CANCELLED)->whereNull('cancelled_at')->count());
        $this->assertSame(0, BookingLog::where('created_at', '>', now())->count());
        $first = $this->counts();
        $this->artisan('demo:booking --days=30')->assertExitCode(0);
        $this->assertSame($first, $this->counts());
        $this->artisan('demo:booking --days=3')->assertExitCode(1);

        $this->signIn($this->sysadmin());
        $metrics = collect($this->getJson('/api/core/dashboard/trends?module=booking&range=1m')->assertOk()->json('data.metrics'))->keyBy('key');
        foreach (['reservations', 'visits', 'persons', 'cancellations'] as $key) {
            $this->assertGreaterThan(0, $metrics[$key]['current_sum'], $key);
        }
        $this->artisan('demo:booking --remove')->assertExitCode(0);
        $this->assertSame(['Real event'], BookingEvent::pluck('name')->all());
        $this->assertSame(1, BookingReservation::count());
        $this->assertSame(['Real row'], BookingLog::pluck('description')->all());
    }

    /**
     * @description Numbers of the demo records (to compare two runs).
     * @return array<int, int>
     */
    private function counts(): array
    {
        return [BookingEvent::count(), BookingReservation::count(), BookingLog::count()];
    }
}
