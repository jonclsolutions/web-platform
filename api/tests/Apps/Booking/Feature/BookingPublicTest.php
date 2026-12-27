<?php
/**
 * @file BookingPublicTest.php
 * @path api/tests/Apps/Booking/Feature/BookingPublicTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The public reservation pages (BookingPublicController): the list and one event
 *   (slug / link token, archived and link-only hidden), the free times, a new reservation (fields of
 *   the event, privacy notice, limit per e-mail, a taken / not offered time, the pauses, captcha
 *   and honeypot), the confirmation e-mail with the calendar file and the cancel link, the cancel
 *   page and the cancelling in its deadline, the maintenance (503), and no contact of a visitor in
 *   the log or in an answer of the cancel link.
 * @dependencies Tests\TestCase, BookingFixtures, CommonFixtures.
 */

namespace Tests\Apps\Booking\Feature;

use App\Apps\Booking\Mail\BookingCancelledMail;
use App\Apps\Booking\Mail\BookingConfirmationMail;
use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingReservation;
use App\Apps\Booking\Models\BookingSetting;
use App\Apps\Booking\Support\IcsCalendar;
use App\Models\Core\CoreSecurityEvent;
use App\Support\Time\AppTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Booking\Support\BookingFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

/**
 * @description /api/booking/public/….
 */
class BookingPublicTest extends TestCase
{
    use BookingFixtures, CommonFixtures;

    /** @description Captcha accepted, e-mails faked, Friday 4 December 2026 08:00 in Prague. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeCaptcha();
        Mail::fake();
        $this->atLocal('2026-12-04 08:00');
        config(['app.frontend_url' => 'https://example.cz']);
    }

    /** @description Clears the fixed moment. */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @description A public event with Monday slots 09:00 and 10:00 (60 min).
     * @param array<string, mixed> $attributes
     * @return BookingEvent
     */
    private function mondays(array $attributes = []): BookingEvent
    {
        return $this->event(array_merge(['name' => 'Konzultace', 'slug' => 'konzultace', 'location' => 'Praha 1'], $attributes), [
            ['weekday' => 1, 'start_time' => '09:00', 'duration_minutes' => 60],
            ['weekday' => 1, 'start_time' => '10:00', 'duration_minutes' => 60],
        ]);
    }

    /**
     * @description A valid reservation of the public form.
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    private function form(array $over = []): array
    {
        return array_merge([
            'starts_at' => '2026-12-07T08:00:00.000000Z', 'name' => 'Jana Nováková', 'email' => 'Jana@Example.com',
            'phone' => '+420 777 123 456', 'note' => 'Prosím o parkování.', 'privacy_ack' => true,
        ], $this->captcha(), $over);
    }

    /**
     * @description The list has the public active and paused events by name; archived and
     *   link-only events are not in it; one event opens by its slug (public) or its link token
     *   (any not archived), never a link-only one by its slug.
     * @input Public active "Konzultace", public paused "Bazén", archived, link-only "Tajná".
     * @output List [Bazén (not accepting), Konzultace]; slug 200 with the form data; token of the
     *   link-only one 200; its slug 404; archived token 404; unknown and invalid refs 404.
     */
    public function test_list_and_one_event(): void
    {
        $public = $this->mondays();
        $this->event(['name' => 'Bazén', 'slug' => 'bazen', 'status' => BookingEvent::STATUS_PAUSED]);
        $archived = $this->event(['name' => 'Staré', 'slug' => 'stare', 'status' => BookingEvent::STATUS_ARCHIVED]);
        $hidden = $this->event(['name' => 'Tajná', 'slug' => 'tajna', 'visibility' => BookingEvent::VISIBILITY_LINK]);

        $this->getJson('/api/booking/public/events')->assertOk()
            ->assertJsonPath('data.0.name', 'Bazén')->assertJsonPath('data.0.accepting', false)
            ->assertJsonPath('data.1.ref', 'konzultace')->assertJsonCount(2, 'data');

        $this->getJson('/api/booking/public/events/konzultace')->assertOk()
            ->assertJsonPath('data.name', 'Konzultace')->assertJsonPath('data.mode', 'slots')
            ->assertJsonPath('data.fields', ['phone' => 'optional', 'note' => 'optional'])
            ->assertJsonPath('data.accepting', true)->assertJsonPath('data.public_ref', 'konzultace')->assertJsonPath('data.first_day', '2026-12-04')
            ->assertJsonPath('data.last_day', '2027-02-02')->assertJsonMissingPath('data.id')->assertJsonMissingPath('data.link_token');
        $this->getJson("/api/booking/public/events/{$hidden->link_token}")->assertOk()->assertJsonPath('data.name', 'Tajná')->assertJsonPath('data.public_ref', null);
        $this->getJson('/api/booking/public/events/tajna')->assertNotFound();
        $this->getJson("/api/booking/public/events/{$archived->link_token}")->assertNotFound();
        $this->getJson('/api/booking/public/events/neexistuje')->assertNotFound();
        $this->getJson('/api/booking/public/events/Bad_Ref')->assertNotFound();
        $this->assertNotNull($public->link_token);
    }

    /**
     * @description The free times of a range of days; a range over the limit and a wrong length
     *   are refused; a paused event answers no days.
     * @input Mondays 09:00/10:00, 09:00 on the 7th taken; days 7th–8th; 60 days range; duration on
     *   a slots event; paused event.
     * @output 7th: 09:00 not free (0), 10:00 free; 422 range; 422 duration; {accepting: false, days: []}.
     */
    public function test_availability(): void
    {
        $event = $this->mondays();
        $this->reserve($event, '2026-12-07 09:00', 60);

        $this->getJson('/api/booking/public/events/konzultace/availability?from=2026-12-07&to=2026-12-08')->assertOk()
            ->assertJsonPath('data.accepting', true)
            ->assertJsonPath('data.days.0.slots.0.start', '09:00')->assertJsonPath('data.days.0.slots.0.free', false)
            ->assertJsonPath('data.days.0.slots.1.start', '10:00')->assertJsonPath('data.days.0.slots.1.available', 1)
            ->assertJsonPath('data.days.1.slots', []);
        $this->getJson('/api/booking/public/events/konzultace/availability?from=2026-12-07&to=2027-02-07')
            ->assertStatus(422)->assertJsonValidationErrors(['to']);
        $this->getJson('/api/booking/public/events/konzultace/availability?from=2026-12-07&to=2026-12-08&duration=60')
            ->assertStatus(422)->assertJsonValidationErrors(['duration']);

        $event->update(['status' => BookingEvent::STATUS_PAUSED]);
        $this->getJson('/api/booking/public/events/konzultace/availability?from=2026-12-07&to=2026-12-08')->assertOk()
            ->assertExactJson(['data' => ['accepting' => false, 'days' => []]]);
    }

    /**
     * @description A reservation of the public form: saved with the lower-case e-mail, the proof of
     *   the privacy notice and a hashed cancel token; the confirmation e-mail carries the summary,
     *   the cancel link with its deadline and the calendar file; the log row has no contact.
     * @input POST the 7th 09:00 for "Jana@Example.com".
     * @output 201 {event, starts_at, ends_at, cancel_until 6th 09:00 local}; one reservation
     *   (source public, consent_at); 1 e-mail with an .ics (DTSTART 20261207T080000Z) and the
     *   link /cs/booking/cancel/<64 hex> (the language of the page); log "reservation_created" without the name / e-mail.
     */
    public function test_reservation_with_confirmation_email(): void
    {
        $this->mondays(['confirmation_note' => 'Vchod ze dvora.']);

        $this->postJson('/api/booking/public/events/konzultace/reservations', $this->form())->assertCreated()
            ->assertJsonPath('data.event', 'Konzultace')
            ->assertJsonPath('data.starts_at', '2026-12-07T08:00:00.000000Z')
            ->assertJsonPath('data.ends_at', '2026-12-07T09:00:00.000000Z')
            ->assertJsonPath('data.cancel_until', '2026-12-06T08:00:00.000000Z')
            ->assertJsonMissingPath('data.id');

        $reservation = BookingReservation::sole();
        $this->assertSame(['jana@example.com', 'public', 'confirmed', 1], [$reservation->email, $reservation->source, $reservation->status, $reservation->persons]);
        $this->assertNotNull($reservation->consent_at);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $reservation->cancel_token_hash);
        $this->assertArrayNotHasKey('cancel_token_hash', $reservation->toArray());

        Mail::assertQueued(BookingConfirmationMail::class, function (BookingConfirmationMail $mail) {
            $this->assertTrue($mail->hasTo('jana@example.com'));
            $this->assertMatchesRegularExpression('#^https://example\.cz/cs/booking/cancel/[0-9a-f]{64}$#', (string) $mail->cancelUrl);
            $html = $mail->render();
            $this->assertStringContainsString('Konzultace', $html);
            $this->assertStringContainsString('pondělí, 7. prosince 2026, 09:00–10:00', $html);
            $this->assertStringContainsString('Vchod ze dvora.', $html);
            $this->assertStringContainsString('nejpozději 6. prosince 2026 09:00', $html);
            $attachments = $mail->attachments();
            $this->assertCount(1, $attachments);

            return true;
        });

        $log = BookingLog::where('event_type', 'reservation_created')->sole();
        $this->assertStringNotContainsString('jana', mb_strtolower($log->description . json_encode($log->context_data)));
    }

    /**
     * @description The calendar file: the times in UTC, escaped text, folded long lines, CRLF.
     * @input Event "Kurz, pokročilí; večer" in "Praha\nKarlín" with a description of 200 characters.
     * @output DTSTART/DTEND in UTC, SUMMARY "Kurz\, pokročilí\; večer", LOCATION "Praha\nKarlín",
     *   no line longer than 75 octets, every line ends with CRLF.
     */
    public function test_calendar_file(): void
    {
        $event = $this->event(['name' => 'Kurz, pokročilí; večer', 'location' => "Praha\nKarlín", 'description' => str_repeat('Žluťoučký kůň ', 15)]);
        $reservation = $this->reserve($event, '2026-12-07 18:00', 90);

        $ics = IcsCalendar::forReservation($event, $reservation, 'example.cz');

        $this->assertStringContainsString("DTSTART:20261207T170000Z\r\n", $ics);
        $this->assertStringContainsString("DTEND:20261207T183000Z\r\n", $ics);
        $this->assertStringContainsString('SUMMARY:Kurz\\, pokročilí\\; večer', $ics);
        $this->assertStringContainsString('LOCATION:Praha\\nKarlín', $ics);
        $this->assertStringContainsString("UID:booking-{$reservation->id}@example.cz", $ics);
        foreach (explode("\r\n", rtrim($ics, "\r\n")) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'));
        }
        $this->assertStringNotContainsString("\n", str_replace("\r\n", '', $ics));
    }

    /**
     * @description The fields of the event: a required phone / note, hidden fields ignored, the
     *   persons of an event counted in persons, the acknowledgement of the privacy notice.
     * @input Phone required + note hidden: without the phone; then with a note (ignored); without
     *   privacy_ack; persons event: 0 and 7 persons (max 6), then 3.
     * @output 422 phone; 201 and the note null; 422 privacy_ack; 422 persons ×2; 201 with 3 persons.
     */
    public function test_fields_of_the_event(): void
    {
        $this->mondays(['field_phone' => BookingEvent::FIELD_REQUIRED, 'field_note' => BookingEvent::FIELD_HIDDEN]);
        $url = '/api/booking/public/events/konzultace/reservations';

        $this->postJson($url, $this->form(['phone' => null]))->assertStatus(422)->assertJsonValidationErrors(['phone']);
        $this->postJson($url, $this->form(['privacy_ack' => false]))->assertStatus(422)->assertJsonValidationErrors(['privacy_ack']);
        $this->postJson($url, $this->form())->assertCreated();
        $this->assertNull(BookingReservation::sole()->note);

        $this->event(['name' => 'Večeře', 'slug' => 'vecere', 'capacity' => 20, 'capacity_unit' => BookingEvent::UNIT_PERSONS, 'max_persons' => 6],
            [['weekday' => 1, 'start_time' => '18:00', 'duration_minutes' => 120]]);
        $dinner = '/api/booking/public/events/vecere/reservations';
        $evening = ['starts_at' => '2026-12-07T17:00:00.000000Z', 'email' => 'petr@example.com'];
        $this->postJson($dinner, $this->form($evening + ['persons' => 0]))->assertStatus(422)->assertJsonValidationErrors(['persons']);
        $this->postJson($dinner, $this->form($evening + ['persons' => 7]))->assertStatus(422)->assertJsonValidationErrors(['persons']);
        $this->postJson($dinner, $this->form($evening + ['persons' => 3]))->assertCreated()->assertJsonPath('data.persons', 3);
    }

    /**
     * @description A taken time, a time that is not offered and one outside the window are refused
     *   - and nothing is saved or e-mailed for them.
     * @input 09:00 taken; POST 09:00; POST 09:30; POST a Monday 70 days ahead.
     * @output 409 SLOT_TAKEN; 422 SLOT_INVALID ×2; one reservation (the existing one), no e-mail.
     */
    public function test_taken_and_invalid_times(): void
    {
        $event = $this->mondays();
        $this->reserve($event, '2026-12-07 09:00', 60);
        $url = '/api/booking/public/events/konzultace/reservations';

        $this->postJson($url, $this->form())->assertStatus(409)->assertJsonPath('error_code', 'SLOT_TAKEN');
        $this->postJson($url, $this->form(['starts_at' => '2026-12-07T08:30:00Z']))->assertStatus(422)->assertJsonPath('error_code', 'SLOT_INVALID');
        $this->postJson($url, $this->form(['starts_at' => '2027-02-15T08:00:00Z']))->assertStatus(422)->assertJsonPath('error_code', 'SLOT_INVALID');
        $this->assertSame(1, BookingReservation::count());
        Mail::assertNothingQueued();
    }

    /**
     * @description The limit of future reservations per e-mail address of the event; a cancelled or
     *   a past one does not count; other events have their own limit.
     * @input Limit 2: two reservations of jana@ (one more cancelled); third POST; another event.
     * @output 422 EMAIL_LIMIT on email; 201 on the other event.
     */
    public function test_limit_per_email(): void
    {
        $event = $this->mondays(['max_active_per_email' => 2]);
        $this->reserve($event, '2026-12-14 09:00', 60);
        $this->reserve($event, '2026-12-21 09:00', 60);
        $this->reserve($event, '2026-12-28 09:00', 60, ['status' => BookingReservation::STATUS_CANCELLED_CLIENT]);

        $this->postJson('/api/booking/public/events/konzultace/reservations', $this->form())
            ->assertStatus(422)->assertJsonPath('error_code', 'EMAIL_LIMIT')->assertJsonValidationErrors(['email']);
        // one address holding the most times - a security event of the IP (B9)
        $this->assertSame(1, CoreSecurityEvent::where('event_type', 'booking_email_limit')->count());

        $this->event(['name' => 'Jiná', 'slug' => 'jina'], [['weekday' => 1, 'start_time' => '09:00', 'duration_minutes' => 60]]);
        $this->postJson('/api/booking/public/events/jina/reservations', $this->form())->assertCreated();
    }

    /**
     * @description The optional limit per IP address: off by default (no hash stored); on, a
     *   public reservation stores only the keyed hash of the IP (never the address), the next one
     *   from the same IP is refused with a security event while another IP books; the
     *   administration is not limited; a cancellation erases the hash and frees the place of the
     *   limit.
     * @input Event without the limit: POST from 10.0.0.1. Event with limit 1 (e-mail limit off):
     *   POST from 10.0.0.1, POST another e-mail from 10.0.0.1, POST from 10.0.0.2; the first one
     *   cancelled by the administration; POST from 10.0.0.1 again.
     * @output ip_hash null; ip_hash = ipHash('10.0.0.1'), the address in no column, hidden in the
     *   JSON; 422 IP_LIMIT + 1 security event booking_ip_limit; 201; hash null after the
     *   cancellation; 201.
     */
    public function test_limit_per_ip(): void
    {
        $free = $this->event(['name' => 'Bez limitu', 'slug' => 'bez-limitu'], [['weekday' => 1, 'start_time' => '09:00', 'duration_minutes' => 60]]);
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->postJson('/api/booking/public/events/bez-limitu/reservations', $this->form())->assertCreated();
        $this->assertNull(BookingReservation::where('event_id', $free->id)->sole()->ip_hash);

        $event = $this->mondays(['max_active_per_ip' => 1, 'max_active_per_email' => 0]);
        $url = '/api/booking/public/events/konzultace/reservations';
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->postJson($url, $this->form())->assertCreated();
        $first = BookingReservation::where('event_id', $event->id)->sole();
        $this->assertSame(BookingReservation::ipHash('10.0.0.1'), $first->ip_hash);
        $this->assertStringNotContainsString('10.0.0.1', json_encode(\Illuminate\Support\Facades\DB::table('booking_reservations')->get()));
        $this->assertArrayNotHasKey('ip_hash', $first->toArray());

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->postJson($url, $this->form(['starts_at' => '2026-12-07T09:00:00Z', 'email' => 'petr@example.com']))
            ->assertStatus(422)->assertJsonPath('error_code', 'IP_LIMIT');
        $this->assertSame(1, CoreSecurityEvent::where('event_type', 'booking_ip_limit')->count());
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
            ->postJson($url, $this->form(['starts_at' => '2026-12-07T09:00:00Z', 'email' => 'petr@example.com']))->assertCreated();

        $this->signIn($this->userWith(['booking-reservations-manage']));
        $this->postJson("/api/booking/reservations/{$first->id}/cancel")->assertOk();
        $this->assertNull($first->fresh()->ip_hash);
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->postJson($url, $this->form(['starts_at' => '2026-12-14T08:00:00Z', 'email' => 'eva@example.com']))->assertCreated();
    }

    /**
     * @description The pauses refuse a reservation with their text, the global one first; the
     *   captcha and the honeypot of the public form guard it.
     * @input Global pause "Dovolená"; then only the event paused (no text); then captcha refused;
     *   then the honeypot filled.
     * @output 409 PAUSED "Dovolená" (pause_message "Dovolená"); 409 PAUSED default text with
     *   pause_message null (the public module shows its own Czech text); the page of the event
     *   accepting false, paused 'event'; 422 captcha_required; 204 and nothing saved.
     */
    public function test_pauses_and_bot_protection(): void
    {
        $event = $this->mondays();
        $url = '/api/booking/public/events/konzultace/reservations';

        BookingSetting::current()->update(['is_accepting' => false, 'pause_message' => 'Dovolená']);
        Cache::forget(BookingSetting::ACTIVE_CACHE_KEY);
        $this->postJson($url, $this->form())->assertStatus(409)->assertJsonPath('error_code', 'PAUSED')->assertJsonPath('message', 'Dovolená')
            ->assertJsonPath('pause_message', 'Dovolená');

        BookingSetting::current()->update(['is_accepting' => true]);
        Cache::forget(BookingSetting::ACTIVE_CACHE_KEY);
        $event->update(['status' => BookingEvent::STATUS_PAUSED]);
        $this->postJson($url, $this->form())->assertStatus(409)
            ->assertJsonPath('message', 'This reservation does not take new reservations at the moment.')->assertJsonPath('pause_message', null);
        $this->getJson('/api/booking/public/events/konzultace')->assertOk()->assertJsonPath('data.accepting', false)
            ->assertJsonPath('data.paused', 'event')->assertJsonPath('data.pause_message', null);

        $event->update(['status' => BookingEvent::STATUS_ACTIVE]);
        $this->fakeCaptcha(false);
        $this->postJson($url, $this->form())->assertStatus(422)->assertJsonPath('captcha_required', true);
        $this->fakeCaptcha();
        $this->postJson($url, $this->form(['jsw_hp' => 'http://spam.example']))->assertNoContent();
        $this->assertSame(0, BookingReservation::count());
    }

    /**
     * @description The maintenance closes every public endpoint with 503 (the status still answers).
     * @input Maintenance on; GET list, event, availability, cancel page; POST reservation; status.
     * @output 503 ×5 with the default text; status 200 is_booking_active false.
     */
    public function test_maintenance_closes_the_public_part(): void
    {
        $this->mondays();
        BookingSetting::current()->update(['is_booking_active' => false]);
        Cache::forget(BookingSetting::ACTIVE_CACHE_KEY);

        foreach (['/api/booking/public/events', '/api/booking/public/events/konzultace',
            '/api/booking/public/events/konzultace/availability?from=2026-12-07&to=2026-12-07',
            '/api/booking/public/cancel/' . str_repeat('a', 64)] as $url) {
            $this->getJson($url)->assertStatus(503)->assertJsonPath('message', 'We apologize, the reservations are currently undergoing maintenance.');
        }
        $this->postJson('/api/booking/public/events/konzultace/reservations', $this->form())->assertStatus(503);
        $this->getJson('/api/booking/public/status')->assertOk()->assertJsonPath('data.is_booking_active', false);
    }

    /**
     * @description The cancel link: the page shows only the event and the time; cancelling works in
     *   the deadline (once), sends the confirmation and frees the time; after the deadline, for a
     *   past reservation or an event that does not allow it, it is refused; unknown tokens 404.
     * @input Reservation of the 7th 09:00 (deadline 24 h) booked through the API; GET; POST; POST
     *   again; a second one viewed after the deadline; an event without cancelling; bad tokens.
     * @output state confirmed + can_cancel + the zone of the times, no e-mail / name; 200 cancelled + 1 cancellation e-mail
     *   + the time free again; 409 CANCEL_CLOSED; after the deadline can_cancel false + 409; 409
     *   without cancelling; 404 ×2.
     */
    public function test_cancel_link(): void
    {
        $this->mondays();
        $token = $this->bookAndCatchToken('2026-12-07T08:00:00Z');

        $this->getJson("/api/booking/public/cancel/{$token}")->assertOk()
            ->assertJsonPath('data.event', 'Konzultace')->assertJsonPath('data.state', 'confirmed')
            ->assertJsonPath('data.can_cancel', true)->assertJsonPath('data.zone', AppTime::displayZone())
            ->assertJsonMissingPath('data.email')->assertJsonMissingPath('data.name');
        $this->postJson("/api/booking/public/cancel/{$token}")->assertOk()
            ->assertJsonPath('data.state', 'cancelled')->assertJsonPath('data.can_cancel', false);
        $this->assertSame(BookingReservation::STATUS_CANCELLED_CLIENT, BookingReservation::sole()->status);
        Mail::assertQueued(BookingCancelledMail::class, fn (BookingCancelledMail $mail) => $mail->hasTo('jana@example.com') && !$mail->byAdmin);
        $this->postJson("/api/booking/public/cancel/{$token}")->assertStatus(409)->assertJsonPath('error_code', 'CANCEL_CLOSED');
        $this->getJson('/api/booking/public/events/konzultace/availability?from=2026-12-07&to=2026-12-07')
            ->assertJsonPath('data.days.0.slots.0.free', true);

        $late = $this->bookAndCatchToken('2026-12-07T09:00:00Z', 'petr@example.com');
        Carbon::setTestNow(Carbon::parse('2026-12-06T09:30:00Z'));
        $this->getJson("/api/booking/public/cancel/{$late}")->assertOk()->assertJsonPath('data.can_cancel', false);
        $this->postJson("/api/booking/public/cancel/{$late}")->assertStatus(409);

        Carbon::setTestNow(Carbon::parse('2026-12-04T07:00:00Z'));
        $this->event(['name' => 'Bez rušení', 'slug' => 'bez-ruseni', 'allow_client_cancel' => false], [['weekday' => 1, 'start_time' => '12:00', 'duration_minutes' => 30]]);
        $this->postJson('/api/booking/public/events/bez-ruseni/reservations', $this->form(['starts_at' => '2026-12-07T11:00:00Z', 'email' => 'eva@example.com']))
            ->assertCreated()->assertJsonPath('data.cancel_until', null);
        Mail::assertQueued(BookingConfirmationMail::class, fn (BookingConfirmationMail $mail) => $mail->hasTo('eva@example.com') && $mail->cancelUrl === null);

        $this->getJson('/api/booking/public/cancel/' . str_repeat('0', 64))->assertNotFound();
        $this->getJson('/api/booking/public/cancel/short')->assertNotFound();
        $this->postJson('/api/booking/public/cancel/' . str_repeat('1', 64))->assertNotFound();
        // unknown links are security events of the IP (B9): the route template (never the token),
        // so the tries of one IP aggregate into one row
        $events = CoreSecurityEvent::where('event_type', 'booking_cancel_token_invalid')->get();
        $this->assertSame([3, 'api/booking/public/cancel/{token}'], [(int) $events->sole()->occurrences, $events->sole()->route]);
        $this->assertStringNotContainsString(str_repeat('0', 64), $events->toJson());
    }

    /**
     * @description A time of the public form needs a zone (no relative text) - audit B29.
     * @input starts_at "next monday 9:00"; "2026-12-07 09:00" (no zone).
     * @output 422 starts_at ×2.
     */
    public function test_time_needs_a_zone(): void
    {
        $this->mondays();
        foreach (['next monday 9:00', '2026-12-07 09:00'] as $time) {
            $this->postJson('/api/booking/public/events/konzultace/reservations', $this->form(['starts_at' => $time]))
                ->assertStatus(422)->assertJsonValidationErrors(['starts_at']);
        }
    }

    /**
     * @description Books one time through the public API and reads the cancel token from the
     *   confirmation e-mail.
     * @param string $startsAt ISO start.
     * @param string $email E-mail of the visitor.
     * @return string The token.
     */
    private function bookAndCatchToken(string $startsAt, string $email = 'jana@example.com'): string
    {
        $this->postJson('/api/booking/public/events/konzultace/reservations', $this->form(['starts_at' => $startsAt, 'email' => $email]))->assertCreated();
        $token = null;
        Mail::assertQueued(BookingConfirmationMail::class, function (BookingConfirmationMail $mail) use ($email, &$token) {
            if ($mail->hasTo($email)) {
                $token = substr((string) $mail->cancelUrl, -64);
            }

            return true;
        });

        return (string) $token;
    }
}
