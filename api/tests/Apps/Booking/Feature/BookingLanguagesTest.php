<?php
/**
 * @file BookingLanguagesTest.php
 * @path api/tests/Apps/Booking/Feature/BookingLanguagesTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description JS Rezervace in more languages (translation module `booking`): the public pages in
 *   the language of the page (texts of the events, the pause, a missing text = Czech, a language
 *   the visitors do not see = Czech), the language of a reservation (its e-mail and cancel link),
 *   the texts of an event per language in the administration, what a language lacks (completeness,
 *   the attention kinds of the menu) and deleting a language.
 * @dependencies BookingFixtures, CommonFixtures; a temporary storage with languages.json of the
 *   module (cz + en switched on, de switched off) and its texts.
 */

namespace Tests\Apps\Booking\Feature;

use App\Apps\Booking\BookingApp;
use App\Apps\Booking\Mail\BookingConfirmationMail;
use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingReservation;
use App\Apps\Booking\Models\BookingSetting;
use App\Apps\Booking\Support\BookingEmailTemplate;
use App\Models\Core\CoreRecordHistory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Tests\Apps\Booking\Support\BookingFixtures;
use Tests\Support\CommonFixtures;
use Tests\TestCase;

class BookingLanguagesTest extends TestCase
{
    use BookingFixtures, CommonFixtures;

    /**
     * @description Own storage: the reservations offer cz and en (on) and de (off); the texts of
     *   the pages miss one key in English. Captcha accepted, e-mails faked, Friday 4 December 2026.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $storage = sys_get_temp_dir() . '/rpsw-booking-languages-' . uniqid();
        $dir = $storage . '/app/public/translations';
        File::makeDirectory($dir . '/booking', 0755, true);
        File::put($dir . '/languages.json', json_encode([
            ['code' => 'cz', 'module' => 'booking', 'active' => true, 'isBuiltIn' => true],
            ['code' => 'en', 'module' => 'booking', 'active' => true],
            ['code' => 'de', 'module' => 'booking', 'active' => false],
        ]));
        File::put($dir . '/booking/cz.json', json_encode(['a' => 'A', 'b' => 'B']));
        File::put($dir . '/booking/en.json', json_encode(['a' => 'A en']));
        $this->app->useStoragePath($storage);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($storage));

        $this->fakeCaptcha();
        Mail::fake();
        Cache::forget(BookingSetting::ACTIVE_CACHE_KEY);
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
     * @description A public event with Czech and English texts (the description only Czech) and a
     *   Monday slot 09:00.
     * @return BookingEvent
     */
    private function consultation(): BookingEvent
    {
        return $this->event([
            'name_i18n'          => ['cz' => 'Konzultace', 'en' => 'Consultation'],
            'description_i18n'   => ['cz' => 'Hodinová schůzka.'],
            'location_i18n'      => ['cz' => 'Praha', 'en' => 'Prague'],
            'pause_message_i18n' => ['cz' => 'Teď ne.', 'en' => 'Not now.'],
            'slug'               => 'konzultace',
        ], [['weekday' => 1, 'start_time' => '09:00', 'duration_minutes' => 60]]);
    }

    /**
     * @description A valid reservation of the public form.
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    private function form(array $over = []): array
    {
        return array_merge([
            'starts_at' => '2026-12-07T08:00:00Z', 'name' => 'Jana', 'email' => 'jana@example.com', 'privacy_ack' => true,
        ], $this->captcha(), $over);
    }

    /**
     * @description The public pages answer in the language of the page: the list and the event in
     *   English (a text without English in Czech), a switched off (de) or unknown language in
     *   Czech; the Czech copy of the name follows the Czech text; the pause text of the event per
     *   language; the cancel page in the language of the page.
     * @input GET events ?lang=en / de / xx; GET the event ?lang=en; the event paused, ?lang=en;
     *   a reservation, its cancel page ?lang=en.
     * @output Consultation / Hodinová schůzka. / Prague; Konzultace ×2; name copy Konzultace;
     *   pause "Not now."; the cancel page "Consultation".
     */
    public function test_public_pages_in_the_language_of_the_page(): void
    {
        $event = $this->consultation();
        $this->assertSame('Konzultace', $event->fresh()->name);

        $this->getJson('/api/booking/public/events?lang=en')->assertOk()
            ->assertJsonPath('data.0.name', 'Consultation')
            ->assertJsonPath('data.0.description', 'Hodinová schůzka.')
            ->assertJsonPath('data.0.location', 'Prague');
        $this->getJson('/api/booking/public/events?lang=de')->assertJsonPath('data.0.name', 'Konzultace');
        $this->getJson('/api/booking/public/events?lang=xx')->assertJsonPath('data.0.name', 'Konzultace');
        $this->getJson('/api/booking/public/events/konzultace?lang=en')->assertOk()->assertJsonPath('data.name', 'Consultation');

        $event->update(['status' => BookingEvent::STATUS_PAUSED]);
        $this->getJson('/api/booking/public/events/konzultace?lang=en')->assertJsonPath('data.pause_message', 'Not now.');
        $this->getJson('/api/booking/public/events/konzultace')->assertJsonPath('data.pause_message', 'Teď ne.');

        $event->update(['status' => BookingEvent::STATUS_ACTIVE]);
        $reservation = $this->reserve($event, '2026-12-07 09:00', 60);
        $token = $reservation->issueCancelToken();
        $reservation->save();
        $this->getJson("/api/booking/public/cancel/{$token}?lang=en")->assertOk()->assertJsonPath('data.event', 'Consultation');
    }

    /**
     * @description A reservation remembers the language of the page (only a language the visitors
     *   see): its confirmation is in that language with the cancel link of the language, the proof
     *   of the consent is the version of the privacy policy of that language; another language
     *   gives Czech (and the Czech version).
     * @input GDPR published in cz and en; POST with lang en; POST with lang de (switched off) at
     *   10:00 of another Monday.
     * @output 201 "Consultation"; lang en, the en version, the link /en/booking/cancel/…, the
     *   English subject (the built-in English texts of a new settings row), "Monday, December 7,
     *   2026"; lang cz with the cz version.
     */
    public function test_a_reservation_in_the_language_of_the_page(): void
    {
        $czech = $this->publishLegalDocument('gdpr', 'cz');
        $english = $this->publishLegalDocument('gdpr', 'en');
        $this->consultation();
        $this->postJson('/api/booking/public/events/konzultace/reservations', $this->form(['lang' => 'en']))->assertCreated()
            ->assertJsonPath('data.event', 'Consultation')->assertJsonPath('data.location', 'Prague');
        $reservation = BookingReservation::sole();
        $this->assertSame('en', $reservation->lang);
        $this->assertSame($english->id, $reservation->privacy_policy_version_id);
        Mail::assertQueued(BookingConfirmationMail::class, function (BookingConfirmationMail $mail) {
            $this->assertMatchesRegularExpression('#^https://example\.cz/en/booking/cancel/[0-9a-f]{64}$#', (string) $mail->cancelUrl);
            $this->assertSame('Booking confirmed – Consultation', $mail->envelope()->subject);
            $this->assertStringContainsString('Monday, December 7, 2026, 09:00–10:00', $mail->render());

            return true;
        });

        $this->postJson('/api/booking/public/events/konzultace/reservations', $this->form(['lang' => 'de', 'starts_at' => '2026-12-14T08:00:00Z', 'email' => 'petr@example.com']))
            ->assertCreated()->assertJsonPath('data.event', 'Konzultace');
        $czechReservation = BookingReservation::where('email', 'petr@example.com')->sole();
        $this->assertSame(['cz', $czech->id], [$czechReservation->lang, $czechReservation->privacy_policy_version_id]);
    }

    /**
     * @description The administration saves the texts of an event per language: only the languages
     *   of the reservations (also a switched off one), cleaned; the Czech name is required; the
     *   Czech copy follows; the history holds the texts per language (not the copies); the log
     *   names them; a new event takes its Czech name and slug from the texts per language.
     * @input PUT name_i18n {cz, en, de, xx} + description_i18n; PUT without the Czech name; POST
     *   name_i18n {cz "Masáž zad"}.
     * @output name_i18n {cz, en, de}; name "Masáž"; description lines kept; 422 name_i18n.cz; the
     *   history field name_i18n, no field name; log "name_i18n, description_i18n"; 201 slug masaz-zad.
     */
    public function test_texts_of_an_event_per_language(): void
    {
        $event = $this->consultation();
        $this->signIn($this->userWith(['booking-events-manage']));
        $this->putJson("/api/booking/events/{$event->id}", [
            'name_i18n'        => ['cz' => ' Masáž ', 'en' => 'Massage', 'de' => 'Massage DE', 'xx' => 'X'],
            'description_i18n' => ['cz' => "Řádek 1\nŘádek 2"],
        ])->assertOk()
            ->assertJsonPath('data.name', 'Masáž')
            ->assertJsonPath('data.name_i18n', ['cz' => 'Masáž', 'en' => 'Massage', 'de' => 'Massage DE'])
            ->assertJsonPath('data.description_i18n.cz', "Řádek 1\nŘádek 2");
        $this->assertSame('Masáž', $event->fresh()->name);

        $this->putJson("/api/booking/events/{$event->id}", ['name_i18n' => ['en' => 'Massage']])->assertStatus(422)
            ->assertJsonValidationErrors(['name_i18n.cz']);

        $fields = CoreRecordHistory::query()->where('record_type', 'booking_event')->where('event', 'updated')->get()
            ->pluck('changes')->flatten(1)->pluck('field')->all();
        $this->assertContains('name_i18n', $fields);
        $this->assertNotContains('name', $fields);
        $this->assertStringContainsString('name_i18n, description_i18n', BookingLog::where('event_type', 'event_updated')->sole()->description);

        $this->postJson('/api/booking/events', ['name_i18n' => ['cz' => 'Masáž zad'], 'mode' => 'slots'])->assertCreated()
            ->assertJsonPath('data.name', 'Masáž zad')->assertJsonPath('data.slug', 'masaz-zad');
    }

    /**
     * @description A reservation of the administration takes the chosen language (any language of
     *   the reservations), Czech by default and for an unknown one; its e-mail links the cancel
     *   page of the language.
     * @input POST lang en + send_email; POST lang xx.
     * @output lang en, the link /en/booking/cancel/…; lang cz.
     */
    public function test_language_of_a_reservation_of_the_administration(): void
    {
        $event = $this->consultation();
        $this->signIn($this->userWith(['booking-reservations-manage']));
        $this->postJson('/api/booking/reservations', [
            'event_id' => $event->id, 'starts_at' => '2026-12-07T08:00:00Z', 'name' => 'Jana', 'email' => 'jana@example.com', 'lang' => 'en', 'send_email' => true,
        ])->assertCreated()->assertJsonPath('data.lang', 'en');
        Mail::assertQueued(BookingConfirmationMail::class, fn (BookingConfirmationMail $mail) => str_starts_with((string) $mail->cancelUrl, 'https://example.cz/en/booking/cancel/'));

        $this->postJson('/api/booking/reservations', [
            'event_id' => $event->id, 'starts_at' => '2026-12-14T08:00:00Z', 'name' => 'Petr', 'email' => 'petr@example.com', 'lang' => 'xx',
        ])->assertCreated()->assertJsonPath('data.lang', 'cz');
    }

    /**
     * @description What a language lacks: the texts of an event (only a text written in some
     *   language), of the pause and of the e-mails - the completeness of the window "Jazyky" and
     *   the orange / grey numbers of the menu (de switched off = `preparing`); an archived event
     *   counts nothing.
     * @input A new settings row (built-in Czech and English e-mails: nothing missing); the event
     *   (description only Czech), the pause text only Czech, the e-mail subject only Czech; GET
     *   languages/booking/completeness; GET core/notifications; the event archived.
     * @output nothing of the e-mails; en: texts 1, booking_events 1, booking_pause 1,
     *   booking_email 1; kinds booking_texts_missing 1, booking_events_missing 1 (+ de preparing),
     *   booking_email_missing 1, booking_pause_missing 1; archived: no booking_events.
     */
    public function test_what_a_language_lacks(): void
    {
        $event = $this->consultation();
        $settings = BookingSetting::current();
        $this->assertArrayNotHasKey('booking_email', (new BookingApp())->contentMissing('en'));
        $settings->pause_message_i18n = ['cz' => 'Dovolená'];
        $settings->booking_email_subject_i18n = ['cz' => 'Rezervace'];
        $settings->save();

        $this->assertSame(['booking_events' => 1, 'booking_pause' => 1, 'booking_email' => 1], (new BookingApp())->contentMissing('en'));
        $this->signIn($this->userWith(['view-booking', 'booking-settings-view', 'booking-settings-update', 'booking-events-manage']));
        $this->getJson('/api/languages/booking/completeness')->assertOk()
            ->assertJsonPath('data.en.texts', 1)->assertJsonPath('data.en.booking_events', 1)->assertJsonPath('data.en.booking_pause', 1);

        $kinds = collect($this->getJson('/api/core/notifications')->assertOk()->json('data.kinds'))->keyBy('kind');
        $this->assertSame(1, $kinds['booking_texts_missing']['count']);
        $this->assertSame(1, $kinds['booking_events_missing']['count']);
        $this->assertSame(['de' => 1], $kinds['booking_events_missing']['preparing']);
        $this->assertSame(1, $kinds['booking_email_missing']['count']);
        $this->assertSame(1, $kinds['booking_pause_missing']['count']);
        $this->assertSame('/admin/booking/settings', $kinds['booking_email_missing']['link']);

        $event->update(['status' => BookingEvent::STATUS_ARCHIVED]);
        $this->assertArrayNotHasKey('booking_events', (new BookingApp())->contentMissing('en'));
    }

    /**
     * @description Deleting a language removes its texts from the events, the pause and the e-mails.
     * @input English texts of the event, the pause and the e-mail subject; languageDeleted('en').
     * @output only Czech texts left.
     */
    public function test_deleting_a_language_removes_its_texts(): void
    {
        $event = $this->consultation();
        $settings = BookingSetting::current();
        $settings->pause_message_i18n = ['cz' => 'Dovolená', 'en' => 'Holiday'];
        $settings->booking_email_subject_i18n = ['cz' => 'Rezervace', 'en' => 'Booking'];
        $settings->save();

        (new BookingApp())->languageDeleted('en');
        $this->assertSame(['cz' => 'Konzultace'], $event->fresh()->name_i18n);
        $this->assertSame(['cz' => 'Praha'], $event->fresh()->location_i18n);
        $this->assertSame(['cz' => 'Dovolená'], $settings->fresh()->pause_message_i18n);
        $this->assertSame(['cz' => 'Rezervace'], $settings->fresh()->booking_email_subject_i18n);
    }
}
