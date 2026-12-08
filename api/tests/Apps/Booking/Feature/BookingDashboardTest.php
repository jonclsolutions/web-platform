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
 *   the moment of the cancellation, no-shows, the log metrics without the changes, the
 *   permissions, and the attention (reservations waiting for their result, the pause, errors).
 * @dependencies
 * - Tests\TestCase, BookingFixtures; now Monday 7 December 2026 10:00 in Prague.
 */

namespace Tests\Apps\Booking\Feature;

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
     *   place with their persons, a cancellation by its moment, a no-show; the log without the
     *   changes of data.
     * @input Sysadmin; reservations (made now): 3. 12. confirmed 2 persons (public), 4. 12.
     *   attended 3 persons (admin), 5. 12. no_show 1, 6. 12. cancelled_client (cancelled 2. 12.);
     *   range 1m, filter_source=admin.
     * @output reservations, visits, persons, cancellations, no_shows (reservations), log_entries,
     *   errors (operation); reservations 4 with options [admin, public] and the narrowed series 1;
     *   visits 3, persons 6, cancellations 1, no_shows 1 (up_bad).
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

        $data = $this->getJson('/api/core/dashboard/trends?module=booking&range=1m&filter_source=admin')->assertOk()->json('data');
        $metrics = collect($data['metrics'])->keyBy('key');

        $this->assertSame(['reservations', 'visits', 'persons', 'cancellations', 'no_shows', 'log_entries', 'errors'], array_column($data['metrics'], 'key'));
        $this->assertSame(['reservations', 'reservations', 'reservations', 'reservations', 'reservations', 'operation', 'operation'], array_column($data['metrics'], 'group'));
        $this->assertSame([4, ['admin', 'public'], 'admin', 1], [$metrics['reservations']['current_sum'], $metrics['reservations']['filter']['options'],
            $metrics['reservations']['filter']['value'], $metrics['reservations']['filtered']['current_sum']]);
        $this->assertSame([3, 6, 1, 1], [$metrics['visits']['current_sum'], $metrics['persons']['current_sum'], $metrics['cancellations']['current_sum'], $metrics['no_shows']['current_sum']]);
        $this->assertSame(['count', 'up_bad'], [$metrics['persons']['unit'], $metrics['no_shows']['tone']]);
    }

    /**
     * @description The reservation metrics need the reservations, the log ones the log; nothing
     *   without the dashboard page.
     * @input Tab + dashboard + log; tab + every page but the dashboard.
     * @output [log_entries, errors]; nothing.
     */
    public function test_permissions(): void
    {
        $this->signIn($this->userWith(['view-booking', 'booking-view-dashboard', 'booking-view-logs']));
        $this->assertSame(['log_entries', 'errors'], array_column($this->getJson('/api/core/dashboard/trends?module=booking')->json('data.metrics'), 'key'));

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
}
