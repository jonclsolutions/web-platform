<?php
/**
 * @file BookingIntegrationTest.php
 * @path api/tests/Apps/Booking/Feature/BookingIntegrationTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description JS Rezervace with the core: the hooks of the manifest; instant updates of the
 *   reservations and the events (one signal per request, only the sessions with the tab); the red
 *   number of new public reservations in the menu; the own e-mails of new reservations - off by
 *   default, switched by the account itself, delivered only to active accounts with the
 *   permission and an allowed e-mail, never for a reservation of the administration, without the
 *   contact of the visitor; the reservations in the calendar of the administration.
 * @dependencies BookingFixtures, CommonFixtures (captcha), RealtimeFake, Mail fake.
 */

namespace Tests\Apps\Booking\Feature;

use App\Apps\Booking\BookingApp;
use App\Apps\Booking\Mail\BookingNewReservationMail;
use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingReservation;
use App\Apps\Booking\Services\BookingAgendaSource;
use App\Apps\Booking\Services\BookingRetentionSource;
use App\Apps\Booking\Support\BookingRecipients;
use App\Apps\Booking\Support\BookingSignals;
use App\Models\Core\CoreSecuritySetting;
use App\Models\RefreshToken;
use App\Support\Realtime\RealtimeChannels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Booking\Support\BookingFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

class BookingIntegrationTest extends TestCase
{
    use BookingFixtures, CommonFixtures;

    /** @description Permission of the page of the reservations. */
    private const VIEW = 'booking-reservations-view';

    /** @description Tab permission of the application. */
    private const TAB = 'view-booking';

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
        return $this->event(array_merge(['name' => 'Konzultace', 'slug' => 'konzultace'], $attributes), [
            ['weekday' => 1, 'start_time' => '09:00', 'duration_minutes' => 60],
            ['weekday' => 1, 'start_time' => '10:00', 'duration_minutes' => 60],
        ]);
    }

    /**
     * @description A reservation of the public form for Monday 7 December 09:00.
     * @param string $slug Event.
     * @param array<string, mixed> $over Fields over the defaults.
     * @return \Illuminate\Testing\TestResponse
     */
    private function book(string $slug = 'konzultace', array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/booking/public/events/{$slug}/reservations", array_merge([
            'starts_at' => '2026-12-07T08:00:00.000000Z', 'name' => 'Jana Nováková', 'email' => 'jana@example.com',
            'phone' => '+420 777 123 456', 'note' => 'Prosím o parkování.', 'privacy_ack' => true,
        ], $this->captcha(), $over));
    }

    /**
     * @description The manifest registers the signals, the models of the menu numbers, the calendar
     *   and the retention.
     * @input BookingApp.
     * @output TYPES booking.reservations.changed / booking.events.changed; reservation, event and
     *   settings models; BookingAgendaSource; BookingRetentionSource with 365 days.
     */
    public function test_manifest_hooks(): void
    {
        $app = new BookingApp();
        $this->assertSame(['booking.reservations.changed', 'booking.events.changed'], $app->realtimeSignals());
        $this->assertSame([BookingReservation::class, BookingEvent::class, \App\Apps\Booking\Models\BookingSetting::class], $app->notificationModels());
        $this->assertSame([BookingAgendaSource::class], $app->agendaSources());
        $this->assertSame([BookingRetentionSource::class], $app->retentionSources());
        $this->assertSame(['booking_reservations' => 365], (new BookingRetentionSource())->defaults());
    }

    /**
     * @description Instant updates: a saved event and a new / cancelled reservation reach the
     *   sessions with the tab of the application, never the others; a request sends one signal of
     *   a type (bulk cancelling of two reservations = one).
     * @input Session `bk` (tab + reservations), session `x` (no tab); an event created; a public
     *   reservation; bulk cancel of two reservations by a manager.
     * @output booking.events.changed to bk; booking.reservations.changed to bk (ids {}); nothing to
     *   x; one signal for the bulk cancel.
     */
    public function test_instant_updates(): void
    {
        RefreshToken::create(['user_id' => $this->userWith([self::TAB, self::VIEW])->id, 'token' => 'a', 'family' => 'bk', 'expires_at' => now()->addDay()]);
        RefreshToken::create(['user_id' => $this->userWith([self::VIEW])->id, 'token' => 'b', 'family' => 'x', 'expires_at' => now()->addDay()]);
        $channel = RealtimeChannels::forSession(RealtimeChannels::ADMIN, 'bk');

        $event = $this->mondays();
        $this->assertSame([['type' => BookingSignals::EVENTS, 'ids' => [], 'channels' => [$channel]]], $this->realtime->sent(BookingSignals::EVENTS));
        $this->realtime->reset();

        $this->book()->assertCreated();
        $this->assertSame([['type' => BookingSignals::RESERVATIONS, 'ids' => [], 'channels' => [$channel]]], $this->realtime->sent(BookingSignals::RESERVATIONS));
        $this->assertSame([], $this->realtime->sentTo(RealtimeChannels::forSession(RealtimeChannels::ADMIN, 'x')));
        $this->realtime->reset();

        $second = $this->reserve($event, '2026-12-07 10:00', 60);
        $this->realtime->reset();
        $this->signIn($this->userWith([self::TAB, self::VIEW, 'booking-reservations-manage']));
        $this->postJson('/api/booking/reservations/bulk-cancel', ['ids' => BookingReservation::pluck('id')->all()])->assertOk();
        $this->assertSame('cancelled_admin', $second->fresh()->status);
        $this->assertCount(1, $this->realtime->sent(BookingSignals::RESERVATIONS));
    }

    /**
     * @description The red number of the menu: new reservations of the public form since the last
     *   look, not the ones of the administration; only for the accounts that see the reservations.
     * @input Account with the reservations: first look; then a public reservation and one of the
     *   administration; an account with the tab only.
     * @output booking_reservations 0, then 1 (link /admin/booking/reservations); the other account
     *   has no such kind.
     */
    public function test_menu_number_of_new_public_reservations(): void
    {
        $event = $this->mondays();
        $this->signIn($this->userWith([self::TAB, self::VIEW]));
        $kind = fn () => collect($this->getJson('/api/core/notifications')->assertOk()->json('data.kinds'))->firstWhere('kind', 'booking_reservations');
        $this->assertSame(0, $kind()['count']);

        $this->travel(1)->minutes();
        $this->book()->assertCreated();
        $this->reserve($event, '2026-12-07 10:00', 60, ['source' => BookingReservation::SOURCE_ADMIN]);
        $this->assertSame(1, $kind()['count']);
        $this->assertSame('/admin/booking/reservations', $kind()['link']);

        $this->signIn($this->userWith([self::TAB]));
        $this->assertNull($kind());
    }

    /**
     * @description The own choice of the e-mails: off by default; switched on / off by the account
     *   itself (logged once per change); `delivered` follows the e-mail policy; the permission of
     *   the reservations is needed; a wrong value is refused.
     * @input GET; PUT true twice; e-mail policy of another domain; PUT false; PUT 'x'; an account
     *   without the permission.
     * @output {email false, delivered false}; {true, true} + 1 log row; {true, false}; {false,
     *   false} + 2 log rows; 422; 403.
     */
    public function test_own_choice_of_the_e_mails(): void
    {
        $user = $this->signIn($this->userWith([self::TAB, self::VIEW]));
        $this->getJson('/api/booking/my-notifications')->assertOk()->assertExactJson(['data' => ['email' => false, 'delivered' => false]]);

        $this->putJson('/api/booking/my-notifications', ['email' => true])->assertOk()->assertExactJson(['data' => ['email' => true, 'delivered' => true]]);
        $this->putJson('/api/booking/my-notifications', ['email' => true])->assertOk();
        $this->assertSame(1, BookingLog::where('event_type', 'notifications_on')->count());
        $this->assertTrue(BookingRecipients::isOn($user->id));

        CoreSecuritySetting::current()->update(['primary_email_domain' => 'firma.cz']);
        $this->getJson('/api/booking/my-notifications')->assertOk()->assertExactJson(['data' => ['email' => true, 'delivered' => false]]);

        $this->putJson('/api/booking/my-notifications', ['email' => false])->assertOk()->assertExactJson(['data' => ['email' => false, 'delivered' => false]]);
        $this->assertSame(1, BookingLog::where('event_type', 'notifications_off')->count());
        $this->putJson('/api/booking/my-notifications', ['email' => 'x'])->assertStatus(422);

        $this->signIn($this->userWith([self::TAB]));
        $this->getJson('/api/booking/my-notifications')->assertForbidden();
        $this->putJson('/api/booking/my-notifications', ['email' => true])->assertForbidden();
    }

    /**
     * @description Who gets the e-mails: switched on AND active (activated, not blocked) AND the
     *   reservations with the tab (or the sysadmin role) AND an e-mail the policy allows.
     * @input Accounts switched on: ok, blocked, not activated, tab only, permission without the
     *   tab, sysadmin; one with the permission switched off.
     * @output Only ok and the sysadmin.
     */
    public function test_recipients(): void
    {
        $ok = $this->userWith([self::TAB, self::VIEW]);
        $blocked = $this->userWith([self::TAB, self::VIEW], ['is_blocked' => true]);
        $inactive = $this->userWith([self::TAB, self::VIEW], ['activated_at' => null]);
        $tabOnly = $this->userWith([self::TAB]);
        $noTab = $this->userWith([self::VIEW]);
        $sysadmin = $this->sysadmin();
        $off = $this->userWith([self::TAB, self::VIEW]);
        foreach ([$ok, $blocked, $inactive, $tabOnly, $noTab, $sysadmin] as $user) {
            $this->assertTrue(BookingRecipients::set($user->id, true));
        }
        $this->assertFalse(BookingRecipients::set($off->id, false));

        $this->assertSame([$ok->id, $sysadmin->id], BookingRecipients::recipients()->pluck('id')->all());
    }

    /**
     * @description A reservation of the public form → one e-mail to every recipient: the event, the
     *   time in the zone of the installation, the name of the visitor and the link to the
     *   reservation - never his e-mail, phone or note; a reservation of the administration is not
     *   announced; nobody switched on = no e-mail.
     * @input Nobody on: reservation; an account on: reservation of an event counting persons;
     *   announce() of a reservation of the administration.
     * @output No e-mail; one BookingNewReservationMail to the account (subject "New reservation:
     *   Konzultace, 07.12.2026 09:00", rows with Persons, link ?record=ID, no contact); 0.
     */
    public function test_e_mail_of_a_new_reservation(): void
    {
        $event = $this->mondays(['capacity_unit' => BookingEvent::UNIT_PERSONS, 'max_persons' => 3, 'capacity' => 3]);
        $this->book('konzultace', ['persons' => 2])->assertCreated();
        Mail::assertNotQueued(BookingNewReservationMail::class);

        $admin = $this->userWith([self::TAB, self::VIEW], ['user_email' => 'admin@example.com']);
        BookingRecipients::set($admin->id, true);
        BookingReservation::query()->delete();
        $this->book('konzultace', ['persons' => 2])->assertCreated();
        $reservation = BookingReservation::latest('id')->first();

        Mail::assertQueued(BookingNewReservationMail::class, 1);
        Mail::assertQueued(BookingNewReservationMail::class, function (BookingNewReservationMail $mail) use ($reservation) {
            $html = $mail->render();
            $this->assertSame('New reservation: Konzultace, 07.12.2026 09:00', $mail->envelope()->subject);
            $this->assertStringContainsString('Jana Nováková', $html);
            $this->assertStringContainsString('07.12.2026 09:00–10:00 CET', $html);
            $this->assertStringContainsString('Persons', $html);
            $this->assertStringContainsString('https://example.cz/admin/booking/reservations?record=' . $reservation->id, $html);
            foreach (['jana@example.com', '777 123 456', 'parkování'] as $private) {
                $this->assertStringNotContainsString($private, $html);
            }

            return $mail->hasTo('admin@example.com');
        });

        $own = $this->reserve($event, '2026-12-07 10:00', 60, ['source' => BookingReservation::SOURCE_ADMIN]);
        $this->assertSame(0, BookingRecipients::announce($own->load('event')));
        $plain = $this->reserve($this->mondays(['slug' => 'druha', 'name' => 'Druhá']), '2026-12-07 10:00', 60);
        $this->assertStringNotContainsString('Persons', (new BookingNewReservationMail($plain->load('event')))->render());
    }

    /**
     * @description The calendar of the administration: the reservations that take place on their
     *   day with the time, the event and the name (a no-show as a warning, an anonymised one
     *   without a name), opening the reservation; never the cancelled ones; nothing without the
     *   permission of the reservations.
     * @input Confirmed 7 Dec 09:00, no-show 8 Dec 10:00, cancelled 7 Dec 10:00, anonymised 9 Dec
     *   09:00; agenda of December; an account with the tab only.
     * @output 3 events of the module booking with the subjects and severities, links ?record=ID;
     *   no booking module for the other account.
     */
    public function test_reservations_in_the_calendar(): void
    {
        $event = $this->mondays(['name' => 'Konzultace']);
        $first = $this->reserve($event, '2026-12-07 09:00', 60);
        $noShow = $this->reserve($event, '2026-12-08 10:00', 60, ['status' => BookingReservation::STATUS_NO_SHOW]);
        $this->reserve($event, '2026-12-07 10:00', 60, ['status' => BookingReservation::STATUS_CANCELLED_CLIENT]);
        $anonymous = $this->reserve($event, '2026-12-09 09:00', 60);
        $anonymous->forceFill(['name' => '', 'email' => '', 'anonymized_at' => now()])->save();

        $this->signIn($this->userWith([self::TAB, self::VIEW]));
        $agenda = $this->withHeader('X-Timezone', 'Europe/Prague')->getJson('/api/core/agenda?from=2026-12-01&to=2026-12-31')->assertOk();
        $this->assertContains('booking', $agenda->json('data.modules'));
        $events = collect($agenda->json('data.events'))->where('module', 'booking')->values();
        $this->assertSame([
            ['2026-12-07', '09:00 Konzultace · Jana Nováková', 'info', '/admin/booking/reservations?record=' . $first->id],
            ['2026-12-08', '10:00 Konzultace · Jana Nováková', 'warning', '/admin/booking/reservations?record=' . $noShow->id],
            ['2026-12-09', '09:00 Konzultace', 'info', '/admin/booking/reservations?record=' . $anonymous->id],
        ], $events->map(fn ($e) => [$e['date'], $e['subject'], $e['severity'], $e['link']])->all());
        $this->assertSame('booking_reservation', $events[0]['type']);
        $this->assertSame([], (new BookingAgendaSource())->reminders(new \App\Services\Agenda\AgendaContext('booking', self::TAB, [self::TAB])));

        $this->signIn($this->userWith([self::TAB]));
        $other = $this->getJson('/api/core/agenda?from=2026-12-01&to=2026-12-31')->assertOk();
        $this->assertNotContains('booking', $other->json('data.modules'));
        $this->assertSame([], (new BookingAgendaSource())->events(new \App\Services\Agenda\AgendaContext('booking', self::TAB, [self::TAB]),
            Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31')));
    }
}
