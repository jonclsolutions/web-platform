<?php
/**
 * @file AvailabilityTest.php
 * @path api/tests/Apps/Booking/Unit/AvailabilityTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The free times of an event (Availability): the weekly rules and the exceptions,
 *   both modes (fixed slots / a start with a length of stay), the window of booking, the capacity
 *   counted in reservations or persons at the busiest moment of a time, cancelled reservations,
 *   back-to-back stays, the changes of the clock and the check of one time before saving.
 * @dependencies Tests\TestCase (database), BookingFixtures.
 */

namespace Tests\Apps\Booking\Unit;

use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingReservation;
use App\Apps\Booking\Support\Availability;
use Illuminate\Support\Carbon;
use Tests\Apps\Booking\Support\BookingFixtures;
use Tests\TestCase;

/**
 * @description App\Apps\Booking\Support\Availability.
 */
class AvailabilityTest extends TestCase
{
    use BookingFixtures;

    /** @description Clears the fixed moment. */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @description The mode `slots` offers each weekly rule of the weekday as one slot; the times
     *   are local, the moments UTC (Prague is UTC+1 in winter).
     * @input Friday 2026-12-04 08:00; Monday 09:00 (60) and 10:30 (60), Wednesday 14:00 (30);
     *   days Mon 7 – Wed 9 December.
     * @output Mon: 09:00-10:00, 10:30-11:30; Tue: none; Wed: 14:00-14:30; first starts_at
     *   2026-12-07T08:00Z.
     */
    public function test_slots_follow_the_weekly_rules(): void
    {
        $this->atLocal('2026-12-04 08:00');
        $event = $this->event([], [
            ['weekday' => 1, 'start_time' => '10:30', 'duration_minutes' => 60],
            ['weekday' => 1, 'start_time' => '09:00', 'duration_minutes' => 60],
            ['weekday' => 3, 'start_time' => '14:00', 'duration_minutes' => 30],
        ]);

        $days = (new Availability($event))->days('2026-12-07', '2026-12-09');

        $this->assertSame(['2026-12-07', '2026-12-08', '2026-12-09'], array_column($days, 'date'));
        $this->assertSame(['09:00-10:00:1:y', '10:30-11:30:1:y'], $this->slotsOf($days, '2026-12-07'));
        $this->assertSame([], $this->slotsOf($days, '2026-12-08'));
        $this->assertSame(['14:00-14:30:1:y'], $this->slotsOf($days, '2026-12-09'));
        $this->assertSame('2026-12-07T08:00:00.000000Z', $days[0]['slots'][0]['starts_at']);
        $this->assertSame([], (new Availability($event))->days('2026-12-09', '2026-12-07'));
    }

    /**
     * @description An exception closes a day or replaces its weekly times by its own.
     * @input Mondays 09:00 (60); 2026-12-07 closed; 2026-12-14 own times 12:00 (45); 2026-12-15
     *   (Tuesday, no rule) own times 08:00 (30).
     * @output 7th: none; 14th: 12:00-12:45 only; 15th: 08:00-08:30; 21st: 09:00-10:00.
     */
    public function test_exceptions_close_or_replace_a_day(): void
    {
        $this->atLocal('2026-12-04 08:00');
        $event = $this->event([], [['weekday' => 1, 'start_time' => '09:00', 'duration_minutes' => 60]], [
            ['date' => '2026-12-07', 'closed' => true],
            ['date' => '2026-12-14', 'closed' => false, 'rules' => [['start_time' => '12:00', 'duration_minutes' => 45]]],
            ['date' => '2026-12-15', 'closed' => false, 'rules' => [['start_time' => '08:00', 'duration_minutes' => 30]]],
        ]);

        $days = (new Availability($event))->days('2026-12-07', '2026-12-21');

        $this->assertSame([], $this->slotsOf($days, '2026-12-07'));
        $this->assertSame(['12:00-12:45:1:y'], $this->slotsOf($days, '2026-12-14'));
        $this->assertSame(['08:00-08:30:1:y'], $this->slotsOf($days, '2026-12-15'));
        $this->assertSame(['09:00-10:00:1:y'], $this->slotsOf($days, '2026-12-21'));
    }

    /**
     * @description The window: no start in the past, none sooner than the notice, none on a day
     *   after the furthest day; the administration ignores the notice and the furthest day, never
     *   the past.
     * @input Monday 2026-12-07 10:00; daily rules 09:00, 11:00, 12:00 (30); notice 90 min; 7 days
     *   ahead; days 7th–15th; then ignoring the window.
     * @output 7th: 12:00 only (09:00 past, 11:00 within the notice); 14th offered, 15th not;
     *   ignored: 7th 11:00 + 12:00, 15th offered.
     */
    public function test_window_of_booking(): void
    {
        $this->atLocal('2026-12-07 10:00');
        $rules = [];
        foreach (range(1, 7) as $weekday) {
            foreach (['09:00', '11:00', '12:00'] as $start) {
                $rules[] = ['weekday' => $weekday, 'start_time' => $start, 'duration_minutes' => 30];
            }
        }
        $event = $this->event(['min_notice_minutes' => 90, 'max_days_ahead' => 7], $rules);
        $availability = new Availability($event);

        $days = $availability->days('2026-12-07', '2026-12-15');
        $this->assertSame(['12:00-12:30:1:y'], $this->slotsOf($days, '2026-12-07'));
        $this->assertCount(3, $this->slotsOf($days, '2026-12-14'));
        $this->assertSame([], $this->slotsOf($days, '2026-12-15'));

        $admin = $availability->days('2026-12-07', '2026-12-15', null, 1, true);
        $this->assertSame(['11:00-11:30:1:y', '12:00-12:30:1:y'], $this->slotsOf($admin, '2026-12-07'));
        $this->assertCount(3, $this->slotsOf($admin, '2026-12-15'));
    }

    /**
     * @description Capacity in reservations: every reservation that is not cancelled takes one
     *   place (also an attended one); a full time is offered as not free with 0 places.
     * @input Monday 09:00 (60), capacity 2; on the 7th one confirmed + one cancelled by the client
     *   + one cancelled by the admin; on the 14th one confirmed + one attended.
     * @output 7th: 1 place free; 14th: 0 places, not free.
     */
    public function test_capacity_in_reservations(): void
    {
        $this->atLocal('2026-12-04 08:00');
        $event = $this->event(['capacity' => 2], [['weekday' => 1, 'start_time' => '09:00', 'duration_minutes' => 60]]);
        $this->reserve($event, '2026-12-07 09:00', 60);
        $this->reserve($event, '2026-12-07 09:00', 60, ['status' => BookingReservation::STATUS_CANCELLED_CLIENT]);
        $this->reserve($event, '2026-12-07 09:00', 60, ['status' => BookingReservation::STATUS_CANCELLED_ADMIN]);
        $this->reserve($event, '2026-12-14 09:00', 60);
        $this->reserve($event, '2026-12-14 09:00', 60, ['status' => BookingReservation::STATUS_ATTENDED]);

        $days = (new Availability($event))->days('2026-12-07', '2026-12-14');

        $this->assertSame(['09:00-10:00:1:y'], $this->slotsOf($days, '2026-12-07'));
        $this->assertSame(['09:00-10:00:0:n'], $this->slotsOf($days, '2026-12-14'));
    }

    /**
     * @description A time over midnight counts the reservations of both days (the reservations are
     *   looked up by their local days - audit B10): a slot Monday 23:00 (120 min) taken blocks the
     *   Tuesday 00:30 slot; a reservation of another week does not.
     * @input Monday 23:00 (120) and Tuesday 00:30 (30), capacity 1; Monday 7th 23:00 taken;
     *   Monday 14th free; days 7th–15th.
     * @output Tuesday 8th 00:30: 0 places; Tuesday 15th 00:30: 1 place.
     */
    public function test_times_over_midnight(): void
    {
        $this->atLocal('2026-12-04 08:00');
        $event = $this->event([], [
            ['weekday' => 1, 'start_time' => '23:00', 'duration_minutes' => 120],
            ['weekday' => 2, 'start_time' => '00:30', 'duration_minutes' => 30],
        ]);
        $this->reserve($event, '2026-12-07 23:00', 120);

        $days = (new Availability($event))->days('2026-12-07', '2026-12-15');

        $this->assertSame(['23:00-01:00:0:n'], $this->slotsOf($days, '2026-12-07'));
        $this->assertSame(['00:30-01:00:0:n'], $this->slotsOf($days, '2026-12-08'));
        $this->assertSame(['00:30-01:00:1:y'], $this->slotsOf($days, '2026-12-15'));
    }

    /**
     * @description Capacity in persons: a reservation takes its persons; a time is free only for a
     *   reservation that fits into the rest.
     * @input Monday 18:00 (120), capacity 10 persons; reservations of 4 and 5 persons on the 7th.
     * @output 1 place left: free for 1 person, not for 2.
     */
    public function test_capacity_in_persons(): void
    {
        $this->atLocal('2026-12-04 08:00');
        $event = $this->event(['capacity' => 10, 'capacity_unit' => BookingEvent::UNIT_PERSONS, 'max_persons' => 6],
            [['weekday' => 1, 'start_time' => '18:00', 'duration_minutes' => 120]]);
        $this->reserve($event, '2026-12-07 18:00', 120, ['persons' => 4]);
        $this->reserve($event, '2026-12-07 18:00', 120, ['persons' => 5]);
        $availability = new Availability($event);

        $this->assertSame(['18:00-20:00:1:y'], $this->slotsOf($availability->days('2026-12-07', '2026-12-07', null, 1), '2026-12-07'));
        $this->assertSame(['18:00-20:00:1:n'], $this->slotsOf($availability->days('2026-12-07', '2026-12-07', null, 2), '2026-12-07'));
    }

    /**
     * @description The mode `duration`: starts every step inside the opening hours so that the
     *   stay ends by their end; a stay takes a place in every time it overlaps, a stay ending at
     *   11:00 does not overlap one starting at 11:00.
     * @input Monday 10:00–12:00, step 30, lengths 60 / 90, capacity 2; stays 10:00–11:00 and
     *   11:00–12:00 on the 7th; lengths 60 and 90 asked.
     * @output 60: 10:00 (1), 10:30 (1), 11:00 (1) - never 0 though two stays exist; 90: 10:00,
     *   10:30 (1 each).
     */
    public function test_length_of_stay_and_overlaps(): void
    {
        $this->atLocal('2026-12-04 08:00');
        $event = $this->event(['mode' => BookingEvent::MODE_DURATION, 'slot_step_minutes' => 30, 'durations' => [90, 60], 'capacity' => 2],
            [['weekday' => 1, 'start_time' => '10:00', 'end_time' => '12:00']]);
        $this->reserve($event, '2026-12-07 10:00', 60);
        $this->reserve($event, '2026-12-07 11:00', 60);
        $availability = new Availability($event);

        $this->assertSame(['10:00-11:00:1:y', '10:30-11:30:1:y', '11:00-12:00:1:y'], $this->slotsOf($availability->days('2026-12-07', '2026-12-07', 60), '2026-12-07'));
        $this->assertSame(['10:00-11:30:1:y', '10:30-12:00:1:y'], $this->slotsOf($availability->days('2026-12-07', '2026-12-07', 90), '2026-12-07'));
        // no length asked: the shortest offered one
        $this->assertCount(3, $this->slotsOf($availability->days('2026-12-07', '2026-12-07'), '2026-12-07'));
    }

    /**
     * @description With capacity 1 a long stay blocks every time it overlaps.
     * @input Monday 10:00–13:00, step 30, length 60, capacity 1; stay 10:30–12:00.
     * @output 10:00, 10:30, 11:00, 11:30 full; 12:00 free.
     */
    public function test_long_stay_blocks_the_overlapping_times(): void
    {
        $this->atLocal('2026-12-04 08:00');
        $event = $this->event(['mode' => BookingEvent::MODE_DURATION, 'slot_step_minutes' => 30, 'durations' => [60]],
            [['weekday' => 1, 'start_time' => '10:00', 'end_time' => '13:00']]);
        $this->reserve($event, '2026-12-07 10:30', 90);

        $slots = $this->slotsOf((new Availability($event))->days('2026-12-07', '2026-12-07', 60), '2026-12-07');

        $this->assertSame(['10:00-11:00:0:n', '10:30-11:30:0:n', '11:00-12:00:0:n', '11:30-12:30:0:n', '12:00-13:00:1:y'], $slots);
    }

    /**
     * @description The changes of the clock: a local time keeps its local time (other UTC), a local
     *   time skipped by the clock is not offered.
     * @input Daily 02:30 and 09:00 (30); Saturday 28 / Sunday 29 March 2026 (clock 02:00 → 03:00);
     *   Sunday 25 October 2026 (03:00 → 02:00).
     * @output 28th: 02:30 (01:30Z), 09:00 (08:00Z); 29th: 09:00 only (07:00Z); 25 Oct: 02:30
     *   (01:30Z - the later of the two 02:30, ending 03:00) and 09:00 (08:00Z).
     */
    public function test_changes_of_the_clock(): void
    {
        $this->atLocal('2026-03-01 08:00');
        $rules = [];
        foreach (range(1, 7) as $weekday) {
            $rules[] = ['weekday' => $weekday, 'start_time' => '02:30', 'duration_minutes' => 30];
            $rules[] = ['weekday' => $weekday, 'start_time' => '09:00', 'duration_minutes' => 30];
        }
        $event = $this->event(['max_days_ahead' => 400], $rules);
        $availability = new Availability($event);

        $march = $availability->days('2026-03-28', '2026-03-29');
        $this->assertSame(['2026-03-28T01:30:00.000000Z', '2026-03-28T08:00:00.000000Z'], array_column($march[0]['slots'], 'starts_at'));
        $this->assertSame(['09:00-09:30:1:y'], $this->slotsOf($march, '2026-03-29'));
        $this->assertSame('2026-03-29T07:00:00.000000Z', $march[1]['slots'][0]['starts_at']);

        $october = $availability->days('2026-10-25', '2026-10-25');
        $this->assertSame(['02:30-03:00:1:y', '09:00-09:30:1:y'], $this->slotsOf($october, '2026-10-25'));
        $this->assertSame('2026-10-25T01:30:00.000000Z', $october[0]['slots'][0]['starts_at']);
    }

    /**
     * @description check(): a time that is not offered, outside the window or full is refused with
     *   its reason; the administration may ignore the window and the capacity; a reservation left
     *   out of the count (its own change) frees its place; offers() knows a time of the schedule.
     * @input Monday 09:00 (60), capacity 1, notice 0; now Mon 7th 08:00; one reservation on the
     *   14th; checks of 09:15, 7th 09:00 (in the window), 7th 07:00 (past), 14th 09:00.
     * @output not_offered; ok + ends_at 10:00; not_offered (07:00 is no slot); full (0 places);
     *   ignored capacity ok; except the reservation ok; offers() true for 09:00-10:00, false for
     *   09:00-09:30.
     */
    public function test_check_of_one_time(): void
    {
        $this->atLocal('2026-12-07 08:00');
        $event = $this->event([], [['weekday' => 1, 'start_time' => '09:00', 'duration_minutes' => 60]]);
        $taken = $this->reserve($event, '2026-12-14 09:00', 60);
        $availability = new Availability($event);
        $local = fn (string $time) => Carbon::createFromFormat('Y-m-d H:i', $time, $this->zone);

        $this->assertSame(Availability::NOT_OFFERED, $availability->check($local('2026-12-07 09:15'), null)['reason']);
        $ok = $availability->check($local('2026-12-07 09:00'), null);
        $this->assertTrue($ok['ok']);
        $this->assertSame('2026-12-07 10:00', $ok['ends_at']->copy()->setTimezone($this->zone)->format('Y-m-d H:i'));
        $full = $availability->check($local('2026-12-14 09:00'), null);
        $this->assertSame([false, Availability::FULL, 0], [$full['ok'], $full['reason'], $full['available']]);
        $this->assertTrue($availability->check($local('2026-12-14 09:00'), null, 1, false, true)['ok']);
        $this->assertTrue($availability->check($local('2026-12-14 09:00'), null, 1, false, false, $taken->id)['ok']);

        $this->assertTrue($availability->offers($local('2026-12-14 09:00'), $local('2026-12-14 10:00')));
        $this->assertFalse($availability->offers($local('2026-12-14 09:00'), $local('2026-12-14 09:30')));
    }

    /**
     * @description check() in the mode `duration`: only an offered length, only a start of the
     *   step, the window of the notice.
     * @input Monday 10:00–12:00, step 30, lengths 60/90, notice 120 min; now Mon 7th 09:00;
     *   checks: 10:00 + 45 min, 10:15 + 60, 10:30 + 90, 11:00 + 60, 14th 11:00 + 90.
     * @output not_offered (length), not_offered (step), outside_window (notice), ok, not_offered
     *   (would end 12:30 after closing).
     */
    public function test_check_with_a_length_of_stay(): void
    {
        $this->atLocal('2026-12-07 09:00');
        $event = $this->event(['mode' => BookingEvent::MODE_DURATION, 'slot_step_minutes' => 30, 'durations' => [60, 90], 'min_notice_minutes' => 120],
            [['weekday' => 1, 'start_time' => '10:00', 'end_time' => '12:00']]);
        $availability = new Availability($event);
        $local = fn (string $time) => Carbon::createFromFormat('Y-m-d H:i', $time, $this->zone);

        $this->assertSame(Availability::NOT_OFFERED, $availability->check($local('2026-12-07 10:00'), 45)['reason']);
        $this->assertSame(Availability::NOT_OFFERED, $availability->check($local('2026-12-07 10:15'), 60)['reason']);
        $this->assertSame(Availability::OUTSIDE_WINDOW, $availability->check($local('2026-12-07 10:30'), 90)['reason']);
        $this->assertTrue($availability->check($local('2026-12-07 11:00'), 60)['ok']);
        $this->assertSame(Availability::NOT_OFFERED, $availability->check($local('2026-12-14 11:00'), 90)['reason']);
    }
}
