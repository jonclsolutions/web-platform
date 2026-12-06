<?php
/**
 * @file BookingMaintenanceTest.php
 * @path api/tests/Apps/Booking/Feature/BookingMaintenanceTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The maintenance switch, the global pause and the footer switch of JS Rezervace: permissions, the own
 *   password with its log, the public status (maintenance + pause with the default texts), the
 *   cached state dropped on every change, and the log rows of the pause.
 * @dependencies Tests\TestCase.
 */

namespace Tests\Apps\Booking\Feature;

use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingSetting;
use App\Apps\Booking\Support\BookingEmailTemplate;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * @description booking/maintenance, booking/settings, booking/public/status.
 */
class BookingMaintenanceTest extends TestCase
{
    /**
     * @description Signs in an account with the given permissions of the reservations.
     * @param array<int, string> $permissions
     * @return User
     */
    private function admin(array $permissions = ['booking-set-maintenance-mode']): User
    {
        return $this->signIn($this->userWith($permissions));
    }

    /**
     * @description The switch needs its permission; by default the public part is on and takes
     *   reservations, the public status has no texts.
     * @input Account without the permission: GET / PUT; admin: GET; public GET status.
     * @output 403 ×2; {is_booking_active: true, maintenance_message: null}; public status all on.
     */
    public function test_default_state_and_permission(): void
    {
        $this->signIn($this->user());
        $this->getJson('/api/booking/maintenance')->assertStatus(403);
        $this->putJson('/api/booking/maintenance', ['confirm_password' => $this->defaultPassword, 'is_booking_active' => false])->assertStatus(403);

        $this->admin();
        $this->getJson('/api/booking/maintenance')->assertOk()
            ->assertExactJson(['data' => ['is_booking_active' => true, 'maintenance_message' => null]]);
        $this->getJson('/api/booking/public/status')->assertOk()->assertExactJson(['data' => [
            'is_booking_active' => true, 'maintenance_message' => null, 'is_accepting' => true, 'pause_message' => null,
            'show_footer_copyright' => true,
        ]]);
    }

    /**
     * @description A wrong password is refused and logged, the public part stays on; without the
     *   password the request is invalid.
     * @input PUT {confirm_password: wrong, is_booking_active: false}; PUT {}.
     * @output 403 + log 'unauthorized_maintenance_toggle_attempt'; still on; 422 confirm_password.
     */
    public function test_wrong_password_is_refused(): void
    {
        $this->admin();
        $this->putJson('/api/booking/maintenance', ['confirm_password' => 'wrong', 'is_booking_active' => false])
            ->assertStatus(403)->assertJson(['message' => 'Invalid confirmation password.']);
        $this->assertTrue(BookingLog::where('event_type', 'unauthorized_maintenance_toggle_attempt')->exists());
        $this->assertTrue(BookingSetting::current()->is_booking_active);
        $this->putJson('/api/booking/maintenance', [])->assertStatus(422)->assertJsonValidationErrors(['confirm_password']);
    }

    /**
     * @description Switching off drops the cached state and is logged without the password; the
     *   public status then carries the own message, or null when it is empty (the public module
     *   shows its Czech default); a public request gets 503 BOOKING_MAINTENANCE.
     * @input Cached status; PUT off with a message; public status; PUT empty message; status;
     *   GET public events.
     * @output Cache key gone; log 'maintenance_status_changed' "DISABLED" without the password;
     *   status off "Back at 6 pm", then null; 503 with the code and the default text.
     */
    public function test_switching_off_with_the_message(): void
    {
        $this->admin();
        $this->getJson('/api/booking/public/status')->assertOk();
        $this->assertTrue(Cache::has(BookingSetting::ACTIVE_CACHE_KEY));

        $this->putJson('/api/booking/maintenance', [
            'confirm_password' => $this->defaultPassword, 'is_booking_active' => false, 'maintenance_message' => 'Back at 6 pm',
        ])->assertOk()->assertJsonPath('data.is_booking_active', false);
        $this->assertFalse(Cache::has(BookingSetting::ACTIVE_CACHE_KEY));
        $log = BookingLog::where('event_type', 'maintenance_status_changed')->firstOrFail();
        $this->assertStringContainsString('DISABLED', $log->description);
        $this->assertStringNotContainsString($this->defaultPassword, (string) json_encode($log->context_data));

        $this->getJson('/api/booking/public/status')->assertOk()
            ->assertJsonPath('data.is_booking_active', false)
            ->assertJsonPath('data.maintenance_message', 'Back at 6 pm');

        $this->putJson('/api/booking/maintenance', ['confirm_password' => $this->defaultPassword, 'maintenance_message' => ''])->assertOk();
        $this->getJson('/api/booking/public/status')->assertOk()
            ->assertJsonPath('data.maintenance_message', null);
        // a public request gets the default text in the answer and the code of the maintenance
        $this->getJson('/api/booking/public/events')->assertStatus(503)
            ->assertJsonPath('error_code', 'BOOKING_MAINTENANCE')
            ->assertJsonPath('message', 'We apologize, the reservations are currently undergoing maintenance.');
    }

    /**
     * @description The copyright line of the public footer (page Texty rezervací, UX audit C12):
     *   shown by default; viewing needs booking-settings-view, switching booking-settings-update;
     *   hidden it is in the public status and not counted as a missing text; logged once per
     *   change (saving the same value is not); a wrong value is refused.
     * @input View-only: GET, PUT; editor: PUT false twice, 'x', true.
     * @output true; 403; false + status false + hiddenTextKeys [footer.copyright_text]; 1 log row;
     *   422; true + status true + no hidden key; 2 log rows.
     */
    public function test_footer_copyright_switch(): void
    {
        $this->admin(['booking-settings-view']);
        $this->getJson('/api/booking/settings/footer')->assertOk()->assertExactJson(['data' => ['show_footer_copyright' => true]]);
        $this->getJson('/api/booking/public/status')->assertJsonPath('data.show_footer_copyright', true);
        $this->putJson('/api/booking/settings/footer', ['show_footer_copyright' => false])->assertStatus(403);

        $this->admin(['booking-settings-view', 'booking-settings-update']);
        $this->putJson('/api/booking/settings/footer', ['show_footer_copyright' => false])->assertOk()->assertJsonPath('data.show_footer_copyright', false);
        $this->putJson('/api/booking/settings/footer', ['show_footer_copyright' => false])->assertOk();
        $this->getJson('/api/booking/public/status')->assertJsonPath('data.show_footer_copyright', false);
        $this->assertSame(['footer.copyright_text'], (new \App\Apps\Booking\BookingApp())->hiddenTextKeys());
        $this->assertSame(1, BookingLog::where('event_type', 'footer_updated')->count());
        $this->putJson('/api/booking/settings/footer', ['show_footer_copyright' => 'x'])->assertStatus(422);

        $this->putJson('/api/booking/settings/footer', ['show_footer_copyright' => true])->assertOk()->assertJsonPath('data.show_footer_copyright', true);
        $this->getJson('/api/booking/public/status')->assertJsonPath('data.show_footer_copyright', true);
        $this->assertSame([], (new \App\Apps\Booking\BookingApp())->hiddenTextKeys());
        $this->assertSame(2, BookingLog::where('event_type', 'footer_updated')->count());
    }

    /**
     * @description The global pause: viewing needs booking-settings-view, saving
     *   booking-settings-update; pausing and resuming are logged once each (saving only the message
     *   is not); the message is stored per language (only the languages of the reservations,
     *   cleaned); the public status shows it in the language of the page (otherwise Czech), or null
     *   without one.
     * @input View-only account: GET, PUT; editor: PUT pause + {cz "Holiday"}, PUT {cz, en, xx},
     *   public status in cz / en / de (not a language of the reservations), PUT {} and resume.
     * @output 200, 403; logs 'reservations_paused' and 'reservations_resumed' once; texts {cz, en}
     *   (xx dropped), the Czech copy; status "Zavřeno do pondělí" / "Closed until Monday" / Czech;
     *   after {} null; after resume true + null.
     */
    public function test_global_pause(): void
    {
        $this->admin(['booking-settings-view']);
        $this->getJson('/api/booking/settings')->assertOk()->assertJsonPath('data.is_accepting', true)->assertJsonPath('data.pause_message_i18n', []);
        $this->putJson('/api/booking/settings', ['is_accepting' => false])->assertStatus(403);

        $this->admin(['booking-settings-view', 'booking-settings-update']);
        $this->putJson('/api/booking/settings', ['is_accepting' => false, 'pause_message_i18n' => ['cz' => 'Holiday']])->assertOk()
            ->assertJsonPath('data.is_accepting', false)->assertJsonPath('data.pause_message_i18n.cz', 'Holiday');
        $this->putJson('/api/booking/settings', ['pause_message_i18n' => ['cz' => ' Zavřeno do pondělí ', 'en' => 'Closed until Monday', 'xx' => 'X']])->assertOk()
            ->assertJsonPath('data.pause_message_i18n', ['cz' => 'Zavřeno do pondělí', 'en' => 'Closed until Monday']);
        $this->assertSame('Zavřeno do pondělí', BookingSetting::current()->pause_message);
        $this->getJson('/api/booking/public/status')->assertOk()
            ->assertJsonPath('data.is_accepting', false)
            ->assertJsonPath('data.pause_message', 'Zavřeno do pondělí')
            ->assertJsonPath('data.is_booking_active', true);
        $this->getJson('/api/booking/public/status?lang=en')->assertJsonPath('data.pause_message', 'Closed until Monday');
        $this->getJson('/api/booking/public/status?lang=de')->assertJsonPath('data.pause_message', 'Zavřeno do pondělí');

        $this->putJson('/api/booking/settings', ['pause_message_i18n' => []])->assertOk();
        // no own text: null - the public pages show the default text of their language
        $this->getJson('/api/booking/public/status')->assertJsonPath('data.pause_message', null);

        $this->putJson('/api/booking/settings', ['is_accepting' => true])->assertOk();
        $this->getJson('/api/booking/public/status')->assertJsonPath('data.is_accepting', true)->assertJsonPath('data.pause_message', null);
        $this->assertSame(1, BookingLog::where('event_type', 'reservations_paused')->count());
        $this->assertSame(1, BookingLog::where('event_type', 'reservations_resumed')->count());
    }

    /**
     * @description The texts of the e-mails per language (the shared e-mail editor): reading and
     *   saving need the settings permissions; a template without its Czech texts is refused (and
     *   says what is missing); only the languages of the reservations and the known texts are
     *   kept; `missing` lists the empty texts of Czech and the active languages; a change is
     *   logged; the e-mails use the texts of the language of the reservation (the subject on one
     *   line, the placeholders filled), an empty text the Czech one.
     * @input GET without / with the permission; PUT an empty Czech title; PUT the complete Czech
     *   template + an English subject and greeting + a German text + an unknown label; the e-mails
     *   of a reservation in en and in cz.
     * @output 403; nothing missing (a new row has the built-in Czech and English texts); 422
     *   errors.missing with title; 200, no de, no unknown label, missing.en without subject /
     *   greeting (the other English labels replaced by the sent ones); log mail_texts_updated;
     *   the English subject "Your booking: Konzultace", greeting "Hello, Jana,", the Czech intro,
     *   an English date; Czech: "Termín Konzultace ✓"; the cancel subject on one line.
     */
    public function test_texts_of_the_emails_per_language(): void
    {
        $this->admin(['booking-settings-update']);
        $this->getJson('/api/booking/settings/email-template')->assertStatus(403);
        $this->admin(['booking-settings-view', 'booking-settings-update']);
        $template = $this->getJson('/api/booking/settings/email-template')->assertOk()->json('data');
        $this->assertSame([], $template['missing']);
        $this->assertSame(BookingEmailTemplate::EN_DEFAULTS['subject'], $template['booking_email_subject_i18n']['en']);

        $this->putJson('/api/booking/settings/email-template', ['booking_email_title_i18n' => ['en' => 'Title']])
            ->assertStatus(422)->assertJsonFragment(['title']);

        $czLabels = array_diff_key(BookingEmailTemplate::DEFAULTS, array_flip(BookingEmailTemplate::FLAT));
        $czLabels['cancel_subject'] = "{name}:\n zrušeno {event}";
        $data = $this->putJson('/api/booking/settings/email-template', [
            'booking_email_subject_i18n' => ['cz' => 'Termín {event} ✓', 'en' => 'Your booking: {event}', 'de' => 'Buchung'],
            'booking_email_title_i18n'   => ['cz' => BookingEmailTemplate::DEFAULTS['title']],
            'booking_email_intro_i18n'   => ['cz' => BookingEmailTemplate::DEFAULTS['intro']],
            'booking_email_outro_i18n'   => ['cz' => BookingEmailTemplate::DEFAULTS['outro']],
            'booking_email_labels_i18n'  => ['cz' => $czLabels + ['unknown' => 'x'], 'en' => ['greeting' => 'Hello']],
        ])->assertOk()->json('data');
        $this->assertSame(['cz', 'en'], array_keys($data['booking_email_subject_i18n']));
        $this->assertArrayNotHasKey('unknown', $data['booking_email_labels_i18n']['cz']);
        $this->assertNotContains('subject', $data['missing']['en']);
        $this->assertNotContains('greeting', $data['missing']['en']);
        $this->assertContains('intro', $data['missing']['en']);
        $this->assertArrayNotHasKey('cz', $data['missing']);
        $this->assertSame(1, BookingLog::where('event_type', 'mail_texts_updated')->count());

        $event = \App\Apps\Booking\Models\BookingEvent::create(['name' => 'Konzultace', 'slug' => 'konzultace']);
        $reservation = $event->reservations()->create([
            'starts_at' => '2026-12-07 08:00:00', 'ends_at' => '2026-12-07 09:00:00', 'name' => 'Jana', 'email' => 'jana@example.com', 'lang' => 'en',
        ]);
        $mail = new \App\Apps\Booking\Mail\BookingConfirmationMail($reservation->load('event'), null);
        $this->assertSame('Your booking: Konzultace', $mail->envelope()->subject);
        $html = $mail->render();
        $this->assertStringContainsString('Hello, Jana,', $html);
        $this->assertStringContainsString('děkujeme, vaši rezervaci jsme přijali.', $html);
        $this->assertStringContainsString('Monday, December 7, 2026, 09:00–10:00', $html);
        $this->assertStringContainsString('lang="en"', $html);

        $reservation->update(['lang' => 'cz']);
        $czech = new \App\Apps\Booking\Mail\BookingConfirmationMail($reservation->fresh('event'), null);
        $this->assertSame('Termín Konzultace ✓', $czech->envelope()->subject);
        $this->assertStringContainsString('Dobrý den, Jana,', $czech->render());
        // every text takes both placeholders, also a subject - on one line
        $cancelled = new \App\Apps\Booking\Mail\BookingCancelledMail($reservation->fresh('event'), true);
        $this->assertSame('Jana: zrušeno Konzultace', $cancelled->envelope()->subject);
    }

    /**
     * @description Invalid values of the settings are refused.
     * @input PUT is_accepting "maybe"; a pause message of 501 characters; not an object.
     * @output 422 with the fields.
     */
    public function test_settings_validation(): void
    {
        $this->admin(['booking-settings-update']);
        $this->putJson('/api/booking/settings', ['is_accepting' => 'maybe', 'pause_message_i18n' => ['cz' => str_repeat('a', 501)]])
            ->assertStatus(422)->assertJsonValidationErrors(['is_accepting', 'pause_message_i18n.cz']);
        $this->putJson('/api/booking/settings', ['pause_message_i18n' => 'text'])->assertStatus(422)->assertJsonValidationErrors(['pause_message_i18n']);
    }

    /**
     * @description Browser titles of the public pages: the base data seeder adds the six pages of
     *   the area `booking` (with the privacy policy and the 404 of the reservation layout), the settings permissions read and change them; the titles of another
     *   area cannot be changed through booking/page-titles.
     * @input BookingBaseDataSeeder; GET booking/page-titles without / with booking-settings-view;
     *   PUT a new Czech title without / with booking-settings-update; PUT an id of another area.
     * @output 403; 6 rows list, event, cancel, maintenance, privacy-policy, not-found; 403; the title stored; 422.
     */
    public function test_page_titles_of_the_public_pages(): void
    {
        (new \App\Apps\Booking\Database\Seeders\BookingBaseDataSeeder())->run();
        $this->signIn($this->user());
        $this->getJson('/api/booking/page-titles')->assertStatus(403);

        $this->admin(['booking-settings-view']);
        $rows = $this->getJson('/api/booking/page-titles')->assertOk()->json('data');
        $this->assertSame(['list', 'event', 'cancel', 'maintenance', 'privacy-policy', 'not-found'], array_column($rows, 'page_key'));
        $this->assertSame('/booking/cancel/:token', $rows[2]['route_path']);
        $this->putJson('/api/booking/page-titles', ['titles' => [['id' => $rows[0]['id'], 'title_i18n' => ['cz' => 'Termíny']]]])->assertStatus(403);

        $this->admin(['booking-settings-view', 'booking-settings-update']);
        $this->putJson('/api/booking/page-titles', ['titles' => [['id' => $rows[0]['id'], 'title_i18n' => ['cz' => 'Termíny']]]])->assertOk()
            ->assertJsonPath('data.0.title_i18n.cz', 'Termíny');
        \Database\Seeders\ModuleBaseDataSeeder::addPageTitles([['area' => 'web', 'page_key' => 'test', 'route_path' => '/test', 'title_i18n' => ['cz' => 'Web'], 'sort_order' => 1]]);
        $other = \App\Models\Legal\PageTitle::query()->where('area', 'web')->where('page_key', 'test')->sole();
        $this->putJson('/api/booking/page-titles', ['titles' => [['id' => $other->id, 'title_i18n' => ['cz' => 'Cizí']]]])->assertStatus(422);
        $this->assertSame('Web', $other->fresh()->title_i18n['cz']);
    }

    /**
     * @description The English tab titles say "booking" like the texts: the seeder adds the new
     *   defaults, the data migration moves a title still at its first default ("Reservations …")
     *   and keeps an edited one; down() gives the first default back.
     * @input Seeded rows; list and maintenance set to the first defaults, cancel edited; up(); down().
     * @output Seeded list 'Bookings | Company name'; after up list / maintenance new, cancel edited
     *   kept; after down list 'Reservations | Company name'.
     */
    public function test_english_page_titles_say_booking(): void
    {
        (new \App\Apps\Booking\Database\Seeders\BookingBaseDataSeeder())->run();
        $en = fn (string $key) => \App\Models\Legal\PageTitle::query()->where('area', 'booking')->where('page_key', $key)->sole()->title_i18n['en'];
        $this->assertSame('Bookings | Company name', $en('list'));

        $set = function (string $key, string $title): void {
            $row = \App\Models\Legal\PageTitle::query()->where('area', 'booking')->where('page_key', $key)->sole();
            $row->update(['title_i18n' => array_merge($row->title_i18n, ['en' => $title])]);
        };
        $set('list', 'Reservations | Company name');
        $set('maintenance', 'Reservations under maintenance | Company name');
        $set('cancel', 'Our own title');
        $migration = require app_path('Apps/Booking/Database/Migrations/2026_12_05_000005_booking_english_page_titles.php');
        $migration->up();
        $this->assertSame(['Bookings | Company name', 'Bookings under maintenance | Company name', 'Our own title'], [$en('list'), $en('maintenance'), $en('cancel')]);
        $migration->down();
        $this->assertSame('Reservations | Company name', $en('list'));
    }

    /**
     * @description The log of the reservations is behind its permission.
     * @input Account without / with booking-view-logs: GET booking/logs.
     * @output 403; 200.
     */
    public function test_log_needs_its_permission(): void
    {
        $this->signIn($this->user());
        $this->getJson('/api/booking/logs')->assertStatus(403);
        $this->admin(['booking-view-logs']);
        $this->getJson('/api/booking/logs')->assertOk();
    }
}
