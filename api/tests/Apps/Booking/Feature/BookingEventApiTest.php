<?php
/**
 * @file BookingEventApiTest.php
 * @path api/tests/Apps/Booking/Feature/BookingEventApiTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reservation events of the administration (BookingEventController,
 *   SaveBookingEventRequest): permissions, create with a free slug, saving as one whole with the
 *   rules and the exceptions, the validation of the modes and the times, the log rows, a new link,
 *   deleting (refused with upcoming reservations) and the times of the dialog of a new
 *   reservation.
 * @dependencies Tests\TestCase, BookingFixtures.
 */

namespace Tests\Apps\Booking\Feature;

use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingReservation;
use Illuminate\Support\Carbon;
use Tests\Apps\Booking\Support\BookingFixtures;
use Tests\TestCase;

/**
 * @description /api/booking/events.
 */
class BookingEventApiTest extends TestCase
{
    use BookingFixtures;

    /** @description Friday 4 December 2026 08:00 in Prague; the address of the frontend. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->atLocal('2026-12-04 08:00');
        config(['app.frontend_url' => 'https://example.cz']);
    }

    /** @description Clears the fixed moment. */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @description Signs in an account that manages the events. */
    private function manager(): void
    {
        $this->signIn($this->userWith(['booking-events-manage']));
    }

    /**
     * @description Signed out 401; without a permission 403; with booking-reservations-view the
     *   list and the detail only; booking-events-manage everything.
     * @input The endpoints as a guest, as an account without permissions, as a viewer, as a manager.
     * @output 401; 403; viewer 200 list / detail, 403 create / save / delete / link; manager 201.
     */
    public function test_permissions(): void
    {
        $event = $this->event();
        $this->getJson('/api/booking/events')->assertStatus(401);

        $this->signIn($this->user());
        $this->getJson('/api/booking/events')->assertStatus(403);

        $this->signIn($this->userWith(['booking-reservations-view']));
        $this->getJson('/api/booking/events')->assertOk();
        $this->getJson("/api/booking/events/{$event->id}")->assertOk();
        $this->postJson('/api/booking/events', ['name' => 'X'])->assertStatus(403);
        $this->putJson("/api/booking/events/{$event->id}", ['name' => 'X'])->assertStatus(403);
        $this->deleteJson("/api/booking/events/{$event->id}")->assertStatus(403);
        $this->postJson("/api/booking/events/{$event->id}/link")->assertStatus(403);
        $this->getJson("/api/booking/events/{$event->id}/availability?from=2026-12-07&to=2026-12-07")->assertStatus(403);

        $this->manager();
        $this->postJson('/api/booking/events', ['name' => 'Nová'])->assertCreated();
    }

    /**
     * @description Create with the name only: a free slug of the name, the defaults, the public
     *   address and the link; the same name again gets "-2"; the log row.
     * @input POST "Konzultace u nás" twice.
     * @output slugs konzultace-u-nas, konzultace-u-nas-2; slots, capacity 1, private (link),
     *   active; no public_url, not in the public list; link_url with 32 hex; log event_created.
     */
    public function test_create_with_a_free_slug(): void
    {
        $this->manager();
        $first = $this->postJson('/api/booking/events', ['name' => 'Konzultace u nás'])->assertCreated()->json('data');
        $second = $this->postJson('/api/booking/events', ['name' => 'Konzultace u nás'])->assertCreated()->json('data');

        $this->assertSame(['konzultace-u-nas', 'konzultace-u-nas-2'], [$first['slug'], $second['slug']]);
        // a new event is private (only with the link) until it is published in its settings
        $this->assertSame(['slots', 1, 'link', 'active', 'reservations'], [$first['mode'], $first['capacity'], $first['visibility'], $first['status'], $first['capacity_unit']]);
        $this->assertNull($first['public_url']);
        $this->getJson('/api/booking/public/events')->assertOk()->assertJsonCount(0, 'data');
        $this->assertMatchesRegularExpression('#^https://example\.cz/booking/link/[0-9a-f]{32}$#', $first['link_url']);
        $this->assertSame([], $first['rules']);
        $this->assertSame(2, BookingLog::where('event_type', 'event_created')->count());
        $this->postJson('/api/booking/events', [])->assertStatus(422)->assertJsonValidationErrors(['name']);
    }

    /**
     * @description Saving as one whole: the sent rules and exceptions replace the stored ones (the
     *   unsent keep theirs); the log names what changed; saving the same again writes no row.
     * @input Event with one rule; PUT capacity 3 + two rules + an exception; PUT the same; PUT name only.
     * @output 2 rules sorted, 1 exception; log "capacity, rules, exceptions"; the history of the
     *   event names the times before and after ("Mon 09:00–10:00" → "Mon 10:00–10:45", "Wed
     *   14:00–14:30"; "2026-12-24 closed"; a slot over midnight "23:00–01:00", opening hours to
     *   24:00); no new row; rules kept.
     */
    public function test_save_as_one_whole(): void
    {
        $event = $this->event([], [['weekday' => 1, 'start_time' => '09:00', 'duration_minutes' => 60]]);
        $this->manager();
        $payload = [
            'capacity'   => 3,
            'rules'      => [
                ['weekday' => 3, 'start_time' => '14:00', 'duration_minutes' => 30],
                ['weekday' => 1, 'start_time' => '10:00', 'duration_minutes' => 45],
            ],
            'exceptions' => [['date' => '2026-12-24', 'closed' => true, 'note' => 'Štědrý den']],
        ];

        $data = $this->putJson("/api/booking/events/{$event->id}", $payload)->assertOk()->json('data');
        $this->assertSame([[1, '10:00', 45], [3, '14:00', 30]], array_map(fn ($r) => [$r['weekday'], $r['start_time'], $r['duration_minutes']], $data['rules']));
        $this->assertSame([['date' => '2026-12-24', 'closed' => true, 'rules' => [], 'note' => 'Štědrý den']], $data['exceptions']);
        $this->assertStringContainsString('capacity, rules, exceptions', BookingLog::where('event_type', 'event_updated')->sole()->description);
        $changes = collect(\App\Models\Core\CoreRecordHistory::query()->where('record_type', 'booking_event')->where('event', 'updated')->get()->pluck('changes')->flatten(1))
            ->keyBy('field');
        $this->assertSame(['Mon 09:00–10:00'], $changes['rules']['old']);
        $this->assertSame(['Mon 10:00–10:45', 'Wed 14:00–14:30'], $changes['rules']['new']);
        $this->assertSame(['2026-12-24 closed'], $changes['exceptions']['new']);
        $this->assertSame('23:00–01:00', \App\Apps\Booking\Support\EventTimes::timeLabel(['start_time' => '23:00', 'duration_minutes' => 120]));
        $this->assertSame('09:00–24:00', \App\Apps\Booking\Support\EventTimes::timeLabel(['start_time' => '09:00', 'end_time' => '24:00']));

        $this->putJson("/api/booking/events/{$event->id}", $payload)->assertOk();
        $this->assertSame(1, BookingLog::where('event_type', 'event_updated')->count());

        $this->putJson("/api/booking/events/{$event->id}", ['name' => 'Jiný název'])->assertOk()->assertJsonCount(2, 'data.rules');
    }

    /**
     * @description The validation of the modes, the times, the address and the limit per IP.
     * @input A slot without its length; the mode duration without the step / lengths; an interval
     *   ending before its start; an open exception without times; a slug of 32 hex, with capitals,
     *   of another event; a limit per IP of 101 / -1, then 3; persons over the capacity; another
     *   mode without its times.
     * @output 422 with the field of each problem; the limit per IP 0 by default, 3 saved; the valid
     *   mode duration saves.
     */
    public function test_validation(): void
    {
        $event = $this->event(['slug' => 'prvni'], [['weekday' => 1, 'start_time' => '09:00', 'duration_minutes' => 60]]);
        $this->event(['slug' => 'druha']);
        $this->manager();
        $put = fn (array $data) => $this->putJson("/api/booking/events/{$event->id}", $data);

        $put(['rules' => [['weekday' => 1, 'start_time' => '09:00']]])->assertStatus(422)->assertJsonValidationErrors(['rules.0.duration_minutes']);
        $put(['mode' => 'duration', 'rules' => [['weekday' => 1, 'start_time' => '09:00', 'end_time' => '12:00']]])
            ->assertStatus(422)->assertJsonValidationErrors(['slot_step_minutes', 'durations']);
        $put(['mode' => 'duration', 'slot_step_minutes' => 30, 'durations' => [60], 'rules' => [['weekday' => 1, 'start_time' => '12:00', 'end_time' => '09:00']]])
            ->assertStatus(422)->assertJsonValidationErrors(['rules.0.end_time']);
        $put(['exceptions' => [['date' => '2026-12-24', 'closed' => false]]])->assertStatus(422)->assertJsonValidationErrors(['exceptions.0.rules']);
        $put(['slug' => str_repeat('ab', 16)])->assertStatus(422)->assertJsonValidationErrors(['slug']);
        $put(['slug' => 'Velka'])->assertStatus(422)->assertJsonValidationErrors(['slug']);
        $put(['slug' => 'druha'])->assertStatus(422)->assertJsonValidationErrors(['slug']);
        $put(['max_active_per_ip' => 101])->assertStatus(422)->assertJsonValidationErrors(['max_active_per_ip']);
        $put(['max_active_per_ip' => -1])->assertStatus(422)->assertJsonValidationErrors(['max_active_per_ip']);
        // the optional limit per IP (off = 0 by default) is saved
        $this->assertSame(0, $event->fresh()->max_active_per_ip);
        $put(['max_active_per_ip' => 3])->assertOk()->assertJsonPath('data.max_active_per_ip', 3);
        $put(['capacity' => 4, 'capacity_unit' => 'persons', 'max_persons' => 5])->assertStatus(422)->assertJsonValidationErrors(['max_persons']);
        $put(['mode' => 'duration', 'slot_step_minutes' => 30, 'durations' => [60]])->assertStatus(422)->assertJsonValidationErrors(['rules']);
        $put(['exceptions' => [['date' => '2026-12-24', 'closed' => true], ['date' => '2026-12-24', 'closed' => true]]])
            ->assertStatus(422)->assertJsonValidationErrors(['exceptions.0.date']);

        $put(['mode' => 'duration', 'slot_step_minutes' => 30, 'durations' => [90, 60], 'rules' => [['weekday' => 1, 'start_time' => '10:00', 'end_time' => '24:00']]])
            ->assertOk()->assertJsonPath('data.durations', [60, 90])->assertJsonPath('data.rules.0.end_time', '24:00')
            ->assertJsonPath('data.rules.0.duration_minutes', null);
    }

    /**
     * @description A new link: the old token no longer opens the event, the new one does; logged.
     * @input A link-only event; POST link.
     * @output New token; public GET old 404, new 200; log event_link_regenerated.
     */
    public function test_new_link(): void
    {
        $event = $this->event(['visibility' => BookingEvent::VISIBILITY_LINK]);
        $old = $event->link_token;
        $this->manager();

        $url = $this->postJson("/api/booking/events/{$event->id}/link")->assertOk()->json('data.link_url');
        $new = substr($url, -32);

        $this->assertNotSame($old, $new);
        $this->getJson("/api/booking/public/events/{$old}")->assertNotFound();
        $this->getJson("/api/booking/public/events/{$new}")->assertOk();
        $this->assertTrue(BookingLog::where('event_type', 'event_link_regenerated')->exists());
    }

    /**
     * @description Deleting: refused while an upcoming reservation exists; with only past and
     *   cancelled ones the event goes with them.
     * @input An upcoming reservation; DELETE; it is cancelled + a past one; DELETE.
     * @output 409 BOOKING_HAS_UPCOMING upcoming 1; 200, no event, no reservation, log event_deleted.
     */
    public function test_delete(): void
    {
        $this->atLocal('2026-12-04 08:00');
        $event = $this->event();
        $upcoming = $this->reserve($event, '2026-12-07 09:00', 60);
        $this->reserve($event, '2026-12-01 09:00', 60);
        $this->manager();

        $this->deleteJson("/api/booking/events/{$event->id}")->assertStatus(409)
            ->assertJsonPath('error_code', 'BOOKING_HAS_UPCOMING')->assertJsonPath('upcoming', 1);

        $upcoming->update(['status' => BookingReservation::STATUS_CANCELLED_ADMIN]);
        $this->deleteJson("/api/booking/events/{$event->id}")->assertOk();
        $this->assertSame([0, 0], [BookingEvent::count(), BookingReservation::count()]);
        $this->assertStringContainsString('2 past reservation(s)', BookingLog::where('event_type', 'event_deleted')->sole()->description);
    }

    /**
     * @description Deleting several at once: only with booking-events-manage; an event with an
     *   upcoming reservation and an unknown id are skipped, the others go with their past
     *   reservations, each logged; wrong input is refused.
     * @input Events A (upcoming), B (past), C (none); a viewer POSTs; the manager POSTs [A, B, C,
     *   999, B]; ids empty / not integers.
     * @output 403; {deleted 2, skipped 2, requested 4}; only A with its reservation left; 2 logs
     *   event_deleted; 422 twice.
     */
    public function test_bulk_delete(): void
    {
        $a = $this->event(['name' => 'A', 'slug' => 'a']);
        $b = $this->event(['name' => 'B', 'slug' => 'b']);
        $c = $this->event(['name' => 'C', 'slug' => 'c']);
        $this->reserve($a, '2026-12-07 09:00', 60);
        $this->reserve($b, '2026-12-01 09:00', 60);

        $this->signIn($this->userWith(['booking-reservations-view']));
        $this->postJson('/api/booking/events/bulk-delete', ['ids' => [$c->id]])->assertStatus(403);

        $this->manager();
        $this->postJson('/api/booking/events/bulk-delete', ['ids' => [$a->id, $b->id, $c->id, 999, $b->id]])->assertOk()
            ->assertJsonPath('data.deleted_count', 2)->assertJsonPath('data.skipped_count', 2)->assertJsonPath('data.requested', 4);
        $this->assertSame([[$a->id], 1], [BookingEvent::pluck('id')->all(), BookingReservation::count()]);
        $this->assertSame(2, BookingLog::where('event_type', 'event_deleted')->count());

        $this->postJson('/api/booking/events/bulk-delete', ['ids' => []])->assertStatus(422);
        $this->postJson('/api/booking/events/bulk-delete', ['ids' => ['x']])->assertStatus(422);
    }

    /**
     * @description The list and the detail count the upcoming confirmed reservations; the list
     *   filters by the search and the state; the whole list at once for the choices.
     * @input Events "Bazén" (2 upcoming, 1 cancelled), "Sauna" archived; search, status, no_pagination;
     *   the detail of Bazén.
     * @output Bazén upcoming_count 2 (list and detail); search "sau" → Sauna; status archived →
     *   Sauna; no_pagination 2 rows without the secret link (a reader of the reservations).
     */
    public function test_list(): void
    {
        $pool = $this->event(['name' => 'Bazén', 'slug' => 'bazen']);
        $this->event(['name' => 'Sauna', 'slug' => 'sauna', 'status' => BookingEvent::STATUS_ARCHIVED]);
        $this->reserve($pool, '2026-12-07 09:00', 60);
        $this->reserve($pool, '2026-12-08 09:00', 60);
        $this->reserve($pool, '2026-12-09 09:00', 60, ['status' => BookingReservation::STATUS_CANCELLED_CLIENT]);
        $this->signIn($this->userWith(['booking-reservations-view']));

        $this->getJson('/api/booking/events')->assertOk()
            ->assertJsonPath('data.0.name', 'Bazén')->assertJsonPath('data.0.upcoming_count', 2);
        $this->getJson('/api/booking/events?search=sau')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Sauna');
        $this->getJson('/api/booking/events?status=archived')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/booking/events?no_pagination=1')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonMissingPath('data.0.link_url'); // the secret link only for who manages the events (B23)
        $this->getJson("/api/booking/events/{$pool->id}")->assertOk()->assertJsonPath('data.upcoming_count', 2);
    }

    /**
     * @description The times of the dialog of a new reservation: the window ignored (a time within
     *   the notice), a full time included; a wrong length refused.
     * @input Notice 24 h, capacity 1, Monday 09:00 taken; now Monday 7th 08:00; GET 7th; duration
     *   on a duration event that is not offered.
     * @output 09:00 present with 0 places, not free; the zone of the installation; 422 duration.
     */
    public function test_times_for_the_administration(): void
    {
        $this->atLocal('2026-12-07 08:00');
        $event = $this->event(['min_notice_minutes' => 1440], [['weekday' => 1, 'start_time' => '09:00', 'duration_minutes' => 60]]);
        $this->reserve($event, '2026-12-07 09:00', 60);
        $this->signIn($this->userWith(['booking-reservations-manage']));

        $this->getJson("/api/booking/events/{$event->id}/availability?from=2026-12-07&to=2026-12-07")->assertOk()
            ->assertJsonPath('data.days.0.slots.0.start', '09:00')->assertJsonPath('data.days.0.slots.0.available', 0)
            ->assertJsonPath('data.days.0.slots.0.free', false)->assertJsonPath('data.zone', 'Europe/Prague');

        $stay = $this->event(['mode' => BookingEvent::MODE_DURATION, 'slot_step_minutes' => 30, 'durations' => [60]],
            [['weekday' => 1, 'start_time' => '10:00', 'end_time' => '12:00']]);
        $this->getJson("/api/booking/events/{$stay->id}/availability?from=2026-12-07&to=2026-12-07&duration=45")
            ->assertStatus(422)->assertJsonValidationErrors(['duration']);
    }
}
