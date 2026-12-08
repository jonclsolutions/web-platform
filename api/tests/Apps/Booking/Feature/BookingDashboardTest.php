<?php

/**
 * @file BookingDashboardTest.php
 * @path api/tests/Apps/Booking/Feature/BookingDashboardTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the dashboard of JS Rezervace (BookingDashboardSource through the
 *   shared endpoints core/dashboard/trends|attention, module=booking): new reservations with the
 *   filter of their origin, the appointments and their persons by the start, cancellations by
 *   the moment of the cancellation, no-shows, the log metrics (the changes by the own event types
 *   of the log - BookingLog::changeEvents), the
 *   permissions, the attention (reservations waiting for their result, the pause, errors) and
 *   today's reservations of the dashboard (GET booking/dashboard/today - only the columns shown).
 * @dependencies
 * - Tests\TestCase, BookingFixtures; now Monday 7 December 2026 10:00 in Prague.
 */

namespace Tests\Apps\Booking\Feature;

use App\Apps\Booking\Http\Controllers\BookingDashboardController;
use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingReservation;
use App\Apps\Booking\Models\BookingSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Apps\Booking\Support\BookingFixtures;
use Tests\TestCase;

/**
 * @description GET /api/core/dashboard/trends|attention?module=booking.
 */
class BookingDashboardTest extends TestCase
{
    use BookingFixtures;

    /** @description Every page of the dashboard. */
    private const ALL = ['view-booking', 'booking-view-dashboard', 'booking-reservations-view', 'booking-view-logs', 'booking-settings-view'];

    /** @description Monday 7 December 2026 10:00 in Prague. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->atLocal('2026-12-07 10:00');
    }

    /** @description Clears the fixed moment. */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @description The reservation metrics: made in the period (public and from the
     *   administration - the filter of the origin narrows the chart), the appointments that took
     *   place with their persons, a cancellation by its moment, a no-show; the changes of data
     *   of the log by its own event types (also the preset `changes` of the log list).
     * @input Sysadmin; reservations (made now): 3. 12. confirmed 2 persons (public), 4. 12.
     *   attended 3 persons (admin), 5. 12. no_show 1, 6. 12. cancelled_client (cancelled 2. 12.);
     *   range 1m, filter_source=admin; log rows reservation_created, event_updated, notifications_on.
     * @output reservations, visits, persons, cancellations, no_shows (reservations), changes,
     *   log_entries, errors (operation); reservations 4 with options [admin, public] and the
     *   narrowed series 1; visits 3, persons 6, cancellations 1, no_shows 1 (up_bad); changes 2 of
     *   3 rows; booking/logs?preset=changes the same two rows.
     */
    public function test_metrics_of_the_reservations(): void
    {
        $this->signIn($this->sysadmin());
        $event = $this->event();
        $this->reserve($event, '2026-12-03 09:00', 60, ['persons' => 2]);
        $this->reserve($event, '2026-12-04 09:00', 60, ['persons' => 3, 'status' => BookingReservation::STATUS_ATTENDED, 'source' => 'admin']);
        $this->reserve($event, '2026-12-05 09:00', 60, ['status' => BookingReservation::STATUS_NO_SHOW]);
        $cancelled = $this->reserve($event, '2026-12-06 09:00', 60, ['status' => BookingReservation::STATUS_CANCELLED_CLIENT]);
        DB::table('booking_reservations')->where('id', $cancelled->id)->update(['cancelled_at' => '2026-12-02 12:00:00']);

        foreach (['reservation_created', 'event_updated', 'notifications_on'] as $type) {
            BookingLog::query()->insert(['origin' => 'admin', 'event_type' => $type, 'module' => 'BookingReservation', 'description' => $type, 'created_at' => now()->subDay()]);
        }

        $data = $this->getJson('/api/core/dashboard/trends?module=booking&range=1m&filter_source=admin')->assertOk()->json('data');
        $metrics = collect($data['metrics'])->keyBy('key');

        $this->assertSame(['reservations', 'visits', 'persons', 'cancellations', 'no_shows', 'changes', 'log_entries', 'errors'], array_column($data['metrics'], 'key'));
        $this->assertSame(['reservations', 'reservations', 'reservations', 'reservations', 'reservations', 'operation', 'operation', 'operation'], array_column($data['metrics'], 'group'));
        $this->assertSame([2, 3], [$metrics['changes']['current_sum'], $metrics['log_entries']['current_sum']]);
        $changes = collect($this->getJson('/api/booking/logs?preset=changes')->assertOk()->json('data'))->pluck('event_type')->sort()->values()->all();
        $this->assertSame(['event_updated', 'reservation_created'], $changes);
        $this->assertSame([4, ['admin', 'public'], 'admin', 1], [$metrics['reservations']['current_sum'], $metrics['reservations']['filter']['options'],
            $metrics['reservations']['filter']['value'], $metrics['reservations']['filtered']['current_sum']]);
        $this->assertSame([3, 6, 1, 1], [$metrics['visits']['current_sum'], $metrics['persons']['current_sum'], $metrics['cancellations']['current_sum'], $metrics['no_shows']['current_sum']]);
        $this->assertSame(['count', 'up_bad'], [$metrics['persons']['unit'], $metrics['no_shows']['tone']]);
    }

    /**
     * @description The reservation metrics need the reservations, the log ones the log; nothing
     *   without the dashboard page.
     * @input Tab + dashboard + log; tab + every page but the dashboard.
     * @output [changes, log_entries, errors]; nothing.
     */
    public function test_permissions(): void
    {
        $this->signIn($this->userWith(['view-booking', 'booking-view-dashboard', 'booking-view-logs']));
        $this->assertSame(['changes', 'log_entries', 'errors'], array_column($this->getJson('/api/core/dashboard/trends?module=booking')->json('data.metrics'), 'key'));

        $this->signIn($this->userWith(array_values(array_diff(self::ALL, ['booking-view-dashboard']))));
        $this->getJson('/api/core/dashboard/trends?module=booking')->assertOk()->assertJsonPath('data.metrics', []);
        $this->getJson('/api/core/dashboard/attention?module=booking')->assertOk()->assertJsonPath('data.items', []);
    }

    /**
     * @description Attention: confirmed reservations that ended and wait for their result, the
     *   global pause (a state without a count) and errors of the log of the last day.
     * @input An account with every page; a confirmed reservation that ended yesterday, one
     *   attended; the reservations paused; an error 3 hours ago.
     * @output unresolved 1 (warning, preset unresolved), paused (warning, countable false, the
     *   settings), errors_recent 1.
     */
    public function test_attention(): void
    {
        $this->signIn($this->userWith(self::ALL));
        $this->getJson('/api/core/dashboard/attention?module=booking')->assertOk()->assertJsonPath('data.items', []);

        $event = $this->event();
        $this->reserve($event, '2026-12-06 09:00', 60);
        $this->reserve($event, '2026-12-05 09:00', 60, ['status' => BookingReservation::STATUS_ATTENDED]);
        BookingSetting::current()->update(['is_accepting' => false]);
        BookingLog::query()->insert(['origin' => 'system', 'event_type' => 'error', 'module' => 'BookingReservation', 'description' => 'Mail failed', 'created_at' => now()->subHours(3)]);

        $items = collect($this->getJson('/api/core/dashboard/attention?module=booking')->assertOk()->json('data.items'))->keyBy('key');
        $this->assertSame(['unresolved', 'paused', 'errors_recent'], $items->keys()->all());
        $this->assertSame([1, 'warning', '/admin/booking/reservations?preset=unresolved'], [$items['unresolved']['count'], $items['unresolved']['severity'], $items['unresolved']['link']]);
        $this->assertSame([false, '/admin/booking/settings'], [$items['paused']['countable'], $items['paused']['link']]);
        $this->assertSame([1, '/admin/booking/logs?preset=errors'], [$items['errors_recent']['count'], $items['errors_recent']['link']]);
    }

    /**
     * @description Today's reservations of the dashboard: only those that take place, of today in
     *   the zone of the person, from the earliest, with only the columns shown (no e-mail, phone or
     *   note - GDPR), at most LIMIT with the number of all.
     * @input Reservations-view only; Prague, now 7. 12. 10:00; today 08:00 (attended, 3 persons),
     *   23:30 (confirmed), cancelled 12:00; 6. 12. 23:30 and 8. 12. 00:30 (other days); then
     *   X-Timezone UTC; then LIMIT + 2 more of today.
     * @output items 08:00, 23:30 with keys id, starts_at, ends_at, name, persons, status, event
     *   {id, name, capacity_unit}; total 2; in UTC also 8. 12. 00:30 Prague (= 7. 12. 23:30 UTC)
     *   and not 23:30 Prague (= 22:30 UTC is still 7. 12. UTC - both); LIMIT items, total LIMIT + 2.
     */
    public function test_reservations_of_today(): void
    {
        $this->signIn($this->userWith(['booking-reservations-view']));
        $event = $this->event(['name' => 'Sauna', 'capacity_unit' => 'persons']);
        $first = $this->reserve($event, '2026-12-07 08:00', 60, ['persons' => 3, 'status' => BookingReservation::STATUS_ATTENDED, 'phone' => '+420 777 000 111', 'note' => 'Private']);
        $late = $this->reserve($event, '2026-12-07 23:30', 30);
        $this->reserve($event, '2026-12-07 12:00', 60, ['status' => BookingReservation::STATUS_CANCELLED_CLIENT]);
        $this->reserve($event, '2026-12-06 23:30', 30);
        $next = $this->reserve($event, '2026-12-08 00:30', 30);

        $data = $this->getJson('/api/booking/dashboard/today')->assertOk()->json('data');
        $this->assertSame([$first->id, $late->id], array_column($data['items'], 'id'));
        $this->assertSame(2, $data['total']);
        $this->assertSame(['id', 'starts_at', 'ends_at', 'name', 'persons', 'status', 'event'], array_keys($data['items'][0]));
        $this->assertSame(['id' => $event->id, 'name' => 'Sauna', 'capacity_unit' => 'persons'], $data['items'][0]['event']);
        $this->assertSame([3, 'attended', '2026-12-07T07:00:00.000000Z'], [$data['items'][0]['persons'], $data['items'][0]['status'], $data['items'][0]['starts_at']]);

        $utc = $this->getJson('/api/booking/dashboard/today', ['X-Timezone' => 'UTC'])->assertOk()->json('data');
        $this->assertSame([$first->id, $late->id, $next->id], array_column($utc['items'], 'id'));

        for ($i = 0; $i < BookingDashboardController::LIMIT; $i++) {
            $this->reserve($event, '2026-12-07 15:00', 30);
        }
        $full = $this->getJson('/api/booking/dashboard/today')->assertOk()->json('data');
        $this->assertCount(BookingDashboardController::LIMIT, $full['items']);
        $this->assertSame(BookingDashboardController::LIMIT + 2, $full['total']);
    }

    /**
     * @description Today's reservations need the sign-in and the reservations (the dashboard page
     *   alone is not enough).
     * @input No sign-in; then view-booking + booking-view-dashboard.
     * @output 401; 403.
     */
    public function test_reservations_of_today_need_the_reservations(): void
    {
        $this->getJson('/api/booking/dashboard/today')->assertUnauthorized();
        $this->signIn($this->userWith(['view-booking', 'booking-view-dashboard']));
        $this->getJson('/api/booking/dashboard/today')->assertForbidden();
    }
}
