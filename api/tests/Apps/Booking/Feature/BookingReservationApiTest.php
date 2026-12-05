<?php
/**
 * @file BookingReservationApiTest.php
 * @path api/tests/Apps/Booking/Feature/BookingReservationApiTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reservations of the administration (BookingReservationController): permissions, a
 *   new reservation for somebody (window ignored, no limit per e-mail, over the capacity only after
 *   the confirmation, the e-mail only when asked), the list (search, filters, quick choices, a time
 *   outside the schedule), corrections and the attendance, cancelling one / many with the e-mail
 *   only when asked, and no contact of a visitor in the log.
 * @dependencies Tests\TestCase, BookingFixtures.
 */

namespace Tests\Apps\Booking\Feature;

use App\Apps\Booking\Mail\BookingCancelledMail;
use App\Apps\Booking\Mail\BookingConfirmationMail;
use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingReservation;
use App\Apps\Booking\Support\IcsCalendar;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Booking\Support\BookingFixtures;
use Tests\TestCase;

/**
 * @description /api/booking/reservations.
 */
class BookingReservationApiTest extends TestCase
{
    use BookingFixtures;

    /** @description The event of the tests: Mondays 09:00 and 10:00, capacity 1, notice 24 h. */
    private BookingEvent $consult;

    /** @description Friday 4 December 2026 08:00 in Prague, e-mails faked. */
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->atLocal('2026-12-04 08:00');
        config(['app.frontend_url' => 'https://example.cz']);
        $this->consult = $this->event(['name' => 'Konzultace', 'slug' => 'konzultace', 'min_notice_minutes' => 1440, 'max_active_per_email' => 1], [
            ['weekday' => 1, 'start_time' => '09:00', 'duration_minutes' => 60],
            ['weekday' => 1, 'start_time' => '10:00', 'duration_minutes' => 60],
        ]);
    }

    /** @description Clears the fixed moment. */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @description Signs in an account that views and manages the reservations. */
    private function manager(): void
    {
        $this->signIn($this->userWith(['booking-reservations-view', 'booking-reservations-manage']));
    }

    /**
     * @description A reservation of the administration.
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    private function form(array $over = []): array
    {
        return array_merge(['event_id' => $this->consult->id, 'starts_at' => '2026-12-07T08:00:00Z', 'name' => 'Jana Nováková', 'email' => 'Jana@Example.com'], $over);
    }

    /**
     * @description booking-reservations-view reads, booking-reservations-manage changes.
     * @input Viewer: GET list, POST, PUT, cancel, bulk; account without permissions: GET.
     * @output Viewer 200 list, 403 the changes; 403 without permissions.
     */
    public function test_permissions(): void
    {
        $reservation = $this->reserve($this->consult, '2026-12-14 09:00', 60);
        $this->signIn($this->user());
        $this->getJson('/api/booking/reservations')->assertStatus(403);

        $this->signIn($this->userWith(['booking-reservations-view']));
        $this->getJson('/api/booking/reservations')->assertOk();
        $this->getJson("/api/booking/reservations/{$reservation->id}")->assertOk();
        $this->postJson('/api/booking/reservations', $this->form())->assertStatus(403);
        $this->putJson("/api/booking/reservations/{$reservation->id}", ['admin_note' => 'x'])->assertStatus(403);
        $this->postJson("/api/booking/reservations/{$reservation->id}/cancel")->assertStatus(403);
        $this->postJson('/api/booking/reservations/bulk-cancel', ['ids' => [$reservation->id]])->assertStatus(403);
    }

    /**
     * @description A new reservation of the administration: the window ignored (inside the 24 h
     *   notice of Monday) and no limit per e-mail; no e-mail by default, the confirmation with the
     *   cancel link when asked; source admin, no proof of a notice; the log names no contact.
     * @input Now Sunday 6th 10:00; POST Monday 09:00 (no e-mail); POST 10:00 for the same e-mail
     *   with send_email.
     * @output 201 ×2 (source admin, consent_at null); 1 confirmation e-mail (to jana@, with a cancel
     *   link); logs without the name / e-mail.
     */
    public function test_new_reservation_of_the_administration(): void
    {
        $this->atLocal('2026-12-06 10:00');
        $this->manager();

        $this->postJson('/api/booking/reservations', $this->form())->assertCreated()
            ->assertJsonPath('data.source', 'admin')->assertJsonPath('data.email', 'jana@example.com')
            ->assertJsonPath('data.consent_at', null)->assertJsonPath('data.event.name', 'Konzultace');
        Mail::assertNothingQueued();

        $this->postJson('/api/booking/reservations', $this->form(['starts_at' => '2026-12-07T09:00:00Z', 'send_email' => true]))->assertCreated();
        Mail::assertQueued(BookingConfirmationMail::class, fn (BookingConfirmationMail $mail) => $mail->hasTo('jana@example.com')
            && str_starts_with((string) $mail->cancelUrl, 'https://example.cz/cs/booking/cancel/'));
        Mail::assertQueuedCount(1);

        foreach (BookingLog::where('event_type', 'reservation_created')->get() as $log) {
            $this->assertStringNotContainsString('jana', mb_strtolower($log->description . json_encode($log->context_data)));
        }
    }

    /**
     * @description A full time is refused with its free places until the admin confirms it; then it
     *   is booked over the capacity and the log says so; a time the event does not offer is refused.
     * @input 09:00 on the 7th taken; POST; POST over_capacity; POST 09:30.
     * @output 409 SLOT_TAKEN available 0; 201 + log "over the capacity"; 422 SLOT_INVALID.
     */
    public function test_over_the_capacity_only_after_confirmation(): void
    {
        $this->reserve($this->consult, '2026-12-07 09:00', 60);
        $this->manager();

        $this->postJson('/api/booking/reservations', $this->form(['email' => 'petr@example.com']))->assertStatus(409)
            ->assertJsonPath('error_code', 'SLOT_TAKEN')->assertJsonPath('available', 0);
        $this->postJson('/api/booking/reservations', $this->form(['email' => 'petr@example.com', 'over_capacity' => true]))->assertCreated();
        $this->assertStringContainsString('over the capacity', BookingLog::where('event_type', 'reservation_created')->sole()->description);
        $this->postJson('/api/booking/reservations', $this->form(['starts_at' => '2026-12-07T08:30:00Z']))->assertStatus(422)
            ->assertJsonPath('error_code', 'SLOT_INVALID');
    }

    /**
     * @description The list: search, event, state, quick choices, day, the default order (newest
     *   start first) and an upcoming reservation outside the schedule after the rules changed.
     * @input Reservations 7th (Jana), 14th (Petr, cancelled), 1st (past, attended); rules then
     *   without 09:00.
     * @output search petr → 1; preset upcoming → 7th only; preset cancelled → Petr; day 2026-12-01
     *   → the past one; bad day 422; default order 14th, 7th, 1st; 7th outside_schedule true.
     */
    public function test_list(): void
    {
        $this->reserve($this->consult, '2026-12-07 09:00', 60);
        $this->reserve($this->consult, '2026-12-14 09:00', 60, ['name' => 'Petr Malý', 'email' => 'petr@example.com', 'status' => BookingReservation::STATUS_CANCELLED_CLIENT]);
        $this->reserve($this->consult, '2026-12-01 09:00', 60, ['status' => BookingReservation::STATUS_ATTENDED]);
        $this->manager();

        $this->getJson('/api/booking/reservations?search=petr')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/booking/reservations?preset=upcoming')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.starts_at', '2026-12-07T08:00:00.000000Z');
        $this->getJson('/api/booking/reservations?preset=cancelled')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Petr Malý');
        $this->getJson('/api/booking/reservations?day=2026-12-01')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'attended');
        $this->getJson('/api/booking/reservations?day=1.12.')->assertStatus(422)->assertJsonValidationErrors(['day']);
        $this->getJson("/api/booking/reservations?event_id={$this->consult->id}")->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.starts_at', '2026-12-14T08:00:00.000000Z')
            ->assertJsonPath('data.2.starts_at', '2026-12-01T08:00:00.000000Z')
            ->assertJsonPath('data.1.outside_schedule', false);

        $this->consult->rules()->where('start_time', '09:00')->delete();
        $this->getJson('/api/booking/reservations?preset=upcoming')->assertJsonPath('data.0.outside_schedule', true);
        $this->getJson('/api/booking/reservations?no_pagination=1')->assertOk()->assertJsonCount(3, 'data');
    }

    /**
     * @description The view "K uzavření" (preset unresolved): confirmed reservations that ended in
     *   the last 30 days without a result - not the coming / running ones, the ones with a result,
     *   the cancelled, the older or the anonymised ones; the same as the reminder of the calendar.
     * @input Now Fri 4 Dec 08:00. Confirmed: 3 Dec (ended), 4 Dec 07:30–08:30 (running), 7 Dec,
     *   10 Nov (24 days), 1 Nov (33 days), 2 Dec anonymised; attended 2 Dec; cancelled 1 Dec.
     * @output preset unresolved → 3 Dec, 10 Nov; the reminder booking_unresolved count 2, since
     *   2026-11-10, link ?preset=unresolved.
     */
    public function test_unresolved_reservations(): void
    {
        $ended = $this->reserve($this->consult, '2026-12-03 09:00', 60);
        $this->reserve($this->consult, '2026-12-04 07:30', 60);
        $this->reserve($this->consult, '2026-12-07 09:00', 60);
        $older = $this->reserve($this->consult, '2026-11-10 09:00', 60);
        $this->reserve($this->consult, '2026-11-01 09:00', 60);
        $this->reserve($this->consult, '2026-12-02 09:00', 60)->forceFill(['anonymized_at' => now()])->save();
        $this->reserve($this->consult, '2026-12-02 10:00', 60, ['status' => BookingReservation::STATUS_ATTENDED]);
        $this->reserve($this->consult, '2026-12-01 10:00', 60, ['status' => BookingReservation::STATUS_CANCELLED_ADMIN]);
        $this->manager();

        $ids = collect($this->getJson('/api/booking/reservations?preset=unresolved&sort_by=starts_at&sort_direction=desc')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$ended->id, $older->id], $ids);

        $this->signIn($this->userWith(['view-booking', 'booking-reservations-view']));
        $reminders = collect($this->withHeader('X-Timezone', 'Europe/Prague')->getJson('/api/core/agenda?from=2026-12-01&to=2026-12-31')
            ->assertOk()->json('data.reminders'))->where('module', 'booking')->values()->all();
        $this->assertSame([['type' => 'booking_unresolved', 'module' => 'booking', 'count' => 2, 'link' => '/admin/booking/reservations?preset=unresolved', 'since' => '2026-11-10']], $reminders);
    }

    /**
     * @description Corrections: the attendance only once the reservation has begun; the contact,
     *   the internal note and the attendance are saved and logged by name of the fields; a
     *   cancelled reservation cannot be changed; a state outside the attendance is refused.
     * @input PUT status attended before the start; after the start PUT email + admin_note + status
     *   attended; PUT status cancelled_admin; cancelled one PUT.
     * @output 422 BOOKING_NOT_STARTED; 200 (lower-case e-mail, attended); log "email, status,
     *   admin_note"; 422 status; 409 BOOKING_CANCELLED.
     */
    public function test_corrections_and_attendance(): void
    {
        $reservation = $this->reserve($this->consult, '2026-12-07 09:00', 60);
        $this->manager();
        $this->putJson("/api/booking/reservations/{$reservation->id}", ['status' => 'no_show'])->assertStatus(422)
            ->assertJsonPath('error_code', 'BOOKING_NOT_STARTED');
        $this->atLocal('2026-12-07 09:30');

        $this->putJson("/api/booking/reservations/{$reservation->id}", ['email' => 'NOVA@example.com', 'admin_note' => 'VIP', 'status' => 'attended'])->assertOk()
            ->assertJsonPath('data.email', 'nova@example.com')->assertJsonPath('data.status', 'attended')->assertJsonPath('data.admin_note', 'VIP');
        $log = BookingLog::where('event_type', 'reservation_updated')->sole();
        $this->assertStringContainsString('email, status, admin_note', $log->description);
        $this->assertStringNotContainsString('nova@', $log->description . json_encode($log->context_data));
        $this->putJson("/api/booking/reservations/{$reservation->id}", ['status' => 'cancelled_admin'])->assertStatus(422);

        $reservation->update(['status' => BookingReservation::STATUS_CANCELLED_CLIENT]);
        $this->putJson("/api/booking/reservations/{$reservation->id}", ['admin_note' => 'x'])->assertStatus(409)->assertJsonPath('error_code', 'BOOKING_CANCELLED');
    }

    /**
     * @description Cancelling one: the reason is kept, the time is free again, no e-mail unless
     *   asked; again 409. Cancelling many: the cancelled ones are skipped, the e-mail with the
     *   reason when asked, one log row.
     * @input Cancel A (reason "Nemoc"); cancel A again; bulk [A, B, C] with send_email + reason "Zavřeno".
     * @output A cancelled_admin + reason, free time, no e-mail; 409; bulk cancelled 2, 2 e-mails
     *   (by the admin, "Důvod: Zavřeno"), one log reservations_bulk_cancelled.
     */
    public function test_cancel_one_and_many(): void
    {
        $a = $this->reserve($this->consult, '2026-12-07 09:00', 60);
        $b = $this->reserve($this->consult, '2026-12-07 10:00', 60, ['email' => 'b@example.com']);
        $c = $this->reserve($this->consult, '2026-12-14 09:00', 60, ['email' => 'c@example.com']);
        $this->manager();

        $this->postJson("/api/booking/reservations/{$a->id}/cancel", ['reason' => 'Nemoc'])->assertOk()
            ->assertJsonPath('data.status', 'cancelled_admin')->assertJsonPath('data.cancel_reason', 'Nemoc');
        Mail::assertNothingQueued();
        $this->getJson("/api/booking/events/{$this->consult->id}/availability?from=2026-12-07&to=2026-12-07")->assertJsonPath('data.days.0.slots.0.free', true);
        $this->postJson("/api/booking/reservations/{$a->id}/cancel")->assertStatus(409);

        $this->postJson('/api/booking/reservations/bulk-cancel', ['ids' => [$a->id, $b->id, $c->id], 'reason' => 'Zavřeno', 'send_email' => true])->assertOk()
            ->assertExactJson(['data' => ['cancelled' => 2, 'skipped' => 1, 'day_closed' => false]]);
        Mail::assertQueuedCount(2);
        Mail::assertQueued(BookingCancelledMail::class, function (BookingCancelledMail $mail) {
            $this->assertTrue($mail->byAdmin);
            $this->assertStringContainsString('Důvod: Zavřeno', $mail->render());

            return $mail->hasTo('b@example.com');
        });
        $this->assertSame(1, BookingLog::where('event_type', 'reservations_bulk_cancelled')->count());
        $this->postJson('/api/booking/reservations/bulk-cancel', ['ids' => []])->assertStatus(422);
    }

    /**
     * @description Only an upcoming confirmed reservation is cancelled (audit B5): a begun one and
     *   an attended one are refused alone and skipped in bulk; cancelling a day can close it too
     *   (an exception "closed" with the reason, in the history of the event and in the log);
     *   closing a closed day changes nothing.
     * @input Monday 7th 09:00 begun (now 09:30), 10:00 upcoming, Monday 14th attended; cancel the
     *   begun one; bulk all three with close_event_id + close_date 2026-12-07; again.
     * @output 409 BOOKING_NOT_CANCELLABLE; bulk {cancelled 1, skipped 2, day_closed true}; the
     *   exception closed "Nemoc"; history field exceptions; then day_closed false; 422 without
     *   the event of the day; a day without reservations (no ids) only closed.
     */
    public function test_cancel_only_upcoming_and_close_the_day(): void
    {
        $begun = $this->reserve($this->consult, '2026-12-07 09:00', 60);
        $upcoming = $this->reserve($this->consult, '2026-12-07 10:00', 60, ['email' => 'b@example.com']);
        $attended = $this->reserve($this->consult, '2026-12-14 09:00', 60, ['email' => 'c@example.com', 'status' => BookingReservation::STATUS_ATTENDED]);
        $this->atLocal('2026-12-07 09:30');
        $this->manager();

        $this->postJson("/api/booking/reservations/{$begun->id}/cancel")->assertStatus(409)->assertJsonPath('error_code', 'BOOKING_NOT_CANCELLABLE');
        $this->postJson("/api/booking/reservations/{$attended->id}/cancel")->assertStatus(409)->assertJsonPath('error_code', 'BOOKING_NOT_CANCELLABLE');

        $this->postJson('/api/booking/reservations/bulk-cancel', [
            'ids' => [$begun->id, $upcoming->id, $attended->id], 'reason' => 'Nemoc', 'close_event_id' => $this->consult->id, 'close_date' => '2026-12-07',
        ])->assertOk()->assertExactJson(['data' => ['cancelled' => 1, 'skipped' => 2, 'day_closed' => true]]);
        $this->assertSame([BookingReservation::STATUS_CONFIRMED, BookingReservation::STATUS_CANCELLED_ADMIN, BookingReservation::STATUS_ATTENDED],
            [$begun->fresh()->status, $upcoming->fresh()->status, $attended->fresh()->status]);
        $exception = $this->consult->exceptions()->sole();
        $this->assertSame(['2026-12-07', true, 'Nemoc'], [$exception->date->format('Y-m-d'), $exception->closed, $exception->note]);
        $this->assertTrue(BookingLog::where('event_type', 'event_updated')->where('description', 'like', '%Closed the day 2026-12-07%')->exists());
        $history = \App\Models\Core\CoreRecordHistory::query()->where('record_type', 'booking_event')->where('record_id', $this->consult->id)->where('event', 'updated')->sole();
        $this->assertStringContainsString('2026-12-07 closed', json_encode($history->changes));

        $this->postJson('/api/booking/reservations/bulk-cancel', ['ids' => [$upcoming->id], 'close_event_id' => $this->consult->id, 'close_date' => '2026-12-07'])
            ->assertOk()->assertJsonPath('data.day_closed', false)->assertJsonPath('data.cancelled', 0);
        $this->postJson('/api/booking/reservations/bulk-cancel', ['ids' => [$upcoming->id], 'close_date' => '2026-12-07'])->assertStatus(422)
            ->assertJsonValidationErrors(['close_event_id']);
        // a day without reservations is only closed
        $this->postJson('/api/booking/reservations/bulk-cancel', ['ids' => [], 'close_event_id' => $this->consult->id, 'close_date' => '2026-12-14'])
            ->assertOk()->assertExactJson(['data' => ['cancelled' => 0, 'skipped' => 0, 'day_closed' => true]]);
    }

    /**
     * @description A reservation of the administration needs a time with a zone and an event that is
     *   not archived (audit B14, B29); the times of an archived event are refused too.
     * @input POST starts_at "next monday"; POST to an archived event; GET its times.
     * @output 422 starts_at; 422 BOOKING_EVENT_ARCHIVED (event_id); 422 BOOKING_EVENT_ARCHIVED.
     */
    public function test_time_with_a_zone_and_no_archived_event(): void
    {
        $this->manager();
        $body = ['event_id' => $this->consult->id, 'name' => 'Eva', 'email' => 'eva@example.com'];
        $this->postJson('/api/booking/reservations', [...$body, 'starts_at' => 'next monday'])->assertStatus(422)->assertJsonValidationErrors(['starts_at']);
        $this->consult->update(['status' => BookingEvent::STATUS_ARCHIVED]);
        $this->postJson('/api/booking/reservations', [...$body, 'starts_at' => '2026-12-07T08:00:00.000000Z'])->assertStatus(422)
            ->assertJsonPath('error_code', 'BOOKING_EVENT_ARCHIVED')->assertJsonValidationErrors(['event_id']);
        $this->getJson("/api/booking/events/{$this->consult->id}/availability?from=2026-12-07&to=2026-12-07")->assertStatus(422)
            ->assertJsonPath('error_code', 'BOOKING_EVENT_ARCHIVED');
    }

    /**
     * @description The e-mail of a cancellation by the administration: its own closing line (not
     *   "if you did not ask for it") and the cancellation of the calendar entry (.ics CANCEL).
     * @input Cancel A with send_email.
     * @output the mail with "Omlouváme se za komplikace", without "nežádali"; the attachment
     *   cancellation.ics = the calendar file with METHOD:CANCEL, STATUS:CANCELLED, SEQUENCE:1.
     */
    public function test_cancellation_email_of_the_administration(): void
    {
        $a = $this->reserve($this->consult, '2026-12-07 09:00', 60);
        $this->manager();
        $this->postJson("/api/booking/reservations/{$a->id}/cancel", ['send_email' => true])->assertOk();
        Mail::assertQueued(BookingCancelledMail::class, function (BookingCancelledMail $mail) {
            $html = $mail->render();
            $this->assertStringContainsString('Omlouváme se za komplikace', $html);
            $this->assertStringNotContainsString('nežádali', $html);
            $ics = IcsCalendar::forReservation($mail->reservation->event, $mail->reservation, 'example.cz', true);
            $this->assertStringContainsString("METHOD:CANCEL\r\n", $ics);
            $this->assertStringContainsString("STATUS:CANCELLED\r\n", $ics);
            $this->assertStringContainsString("SEQUENCE:1\r\n", $ics);

            return $mail->hasAttachedData($ics, 'cancellation.ics', ['mime' => IcsCalendar::MIME_CANCEL]);
        });
    }
}
