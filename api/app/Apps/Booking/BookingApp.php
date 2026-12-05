<?php
/**
 * @file BookingApp.php
 * @path app/Apps/Booking/BookingApp.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manifest of JS Rezervace (reservation events with their own links and settings,
 *   the reservations of the visitors, the public reservation pages with their own maintenance and
 *   pause) - everything the core needs to know about it. Registered in config/apps.php.
 * @note The public pages are a module of their own next to the web (like the client portal) and
 *   never depend on the web. They have their own translation module `booking` (texts of the pages,
 *   languages chosen from the central catalog - Texty rezervací) and the texts of the events, of
 *   the pause and of the e-mails per language.
 * @note Integration with the core: the number of new reservations in the menu and the texts
 *   missing (BookingNotificationSource, instantly through notificationModels()), instant updates
 *   of the open lists (BookingSignals), the reservations in the calendar (BookingAgendaSource),
 *   the retention of the reservations in Core → Právní dokumenty (BookingRetentionSource).
 * @dependencies AppManifest; BookingBaseDataSeeder, BookingLog, BookingSetting, CheckBookingActive,
 *   BookingEvent, BookingReservation, BookingNotificationSource, BookingContentMissing,
 *   BookingAgendaSource, BookingRetentionSource, BookingSignals, BookingEmailTemplate, I18nText.
 */

namespace App\Apps\Booking;

use App\Apps\Booking\Database\Seeders\BookingBaseDataSeeder;
use App\Apps\Booking\Http\Middleware\CheckBookingActive;
use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingReservation;
use App\Apps\Booking\Models\BookingSetting;
use App\Apps\Booking\Services\BookingAgendaSource;
use App\Apps\Booking\Services\BookingContentMissing;
use App\Apps\Booking\Services\BookingNotificationSource;
use App\Apps\Booking\Services\BookingRetentionSource;
use App\Apps\Booking\Support\BookingEmailTemplate;
use App\Apps\Booking\Support\BookingSignals;
use App\Support\I18n\I18nText;
use App\Support\Apps\AppAvailability;
use App\Support\Apps\AppManifest;
use App\Support\History\HistoryType;

final class BookingApp extends AppManifest
{
    /** @description See AppManifest::id(). */
    public function id(): string
    {
        return 'booking';
    }

    /** @description See AppManifest::tabPermission(). */
    public function tabPermission(): string
    {
        return 'view-booking';
    }

    /** @description See AppManifest::logModel(). */
    public function logModel(): string
    {
        return BookingLog::class;
    }

    /** @description See AppManifest::middlewareAliases() - `booking.active` = the public part is not in maintenance. */
    public function middlewareAliases(): array
    {
        return ['booking.active' => CheckBookingActive::class];
    }

    /** @description See AppManifest::baseDataSeeders(). */
    public function baseDataSeeders(): array
    {
        return [BookingBaseDataSeeder::class];
    }

    /**
     * @description See AppManifest::historyModels() - the events and the reservations (issue #82).
     * @return array<string, HistoryType>
     */
    public function historyModels(): array
    {
        return [
            'booking_event'       => HistoryType::record(BookingEvent::class, 'booking-events-manage'),
            'booking_reservation' => HistoryType::record(BookingReservation::class, 'booking-reservations-view'),
        ];
    }

    /** @description See AppManifest::availabilityModels() - the maintenance switch of the application. */
    public function availabilityModels(): array
    {
        return [BookingSetting::class];
    }

    /** @description See AppManifest::availability() - the switch of the public reservation pages (booking/maintenance). */
    public function availability(): AppAvailability
    {
        $settings = BookingSetting::query()->first();

        return new AppAvailability((bool) ($settings->is_booking_active ?? true), $settings?->maintenance_message);
    }

    /**
     * @description See AppManifest::translationPermission() - the reservations have their own
     *   public texts and languages (Texty rezervací, translation module `booking`).
     */
    public function translationPermission(): ?string
    {
        return 'booking-settings-update';
    }

    /** @description See AppManifest::notificationSources() - new reservations and the texts missing in a language. */
    public function notificationSources(): array
    {
        return [BookingNotificationSource::class];
    }

    /**
     * @description See AppManifest::notificationModels() - a new reservation (the red number) and
     *   the texts of the events and of the settings (the orange dots) reload the menu at once.
     */
    public function notificationModels(): array
    {
        return [BookingReservation::class, BookingEvent::class, BookingSetting::class];
    }

    /** @description See AppManifest::realtimeSignals() - BookingSignals::TYPES (`booking.*`). */
    public function realtimeSignals(): array
    {
        return BookingSignals::TYPES;
    }

    /** @description See AppManifest::agendaSources() - the reservations in the calendar. */
    public function agendaSources(): array
    {
        return [BookingAgendaSource::class];
    }

    /** @description See AppManifest::retentionSources() - anonymised reservations, the log, IP hashes. */
    public function retentionSources(): array
    {
        return [BookingRetentionSource::class];
    }

    /**
     * @description See AppManifest::contentMissing() - the texts of the events, of the global pause
     *   and of the e-mails missing in the language (BookingContentMissing).
     */
    public function contentMissing(string $code): array
    {
        return array_filter(BookingContentMissing::counts($code));
    }

    /**
     * @description See AppManifest::languageDeleted() - the texts of the events, of the pause and
     *   of the e-mails in the language (the page titles are removed by the core).
     */
    public function languageDeleted(string $code): void
    {
        foreach (BookingEvent::query()->get() as $event) {
            I18nText::forget($event, array_column(BookingEvent::TEXTS, 0), $code);
        }
        $settings = BookingSetting::query()->first();
        if ($settings !== null) {
            I18nText::forget($settings, ['pause_message_i18n'], $code);
        }
        BookingEmailTemplate::forget($code);
    }

    /**
     * @description See AppManifest::sitemapPaths() - the list of the events, the privacy policy of
     *   the reservation pages and every event of the public list (public, active or paused - the
     *   same filter as BookingPublicController::events()). A link-only event never (its address is
     *   a secret), the cancel pages never (robots.txt disallows both).
     * @return array<int, string>
     */
    public function sitemapPaths(): array
    {
        $events = BookingEvent::query()->where('visibility', BookingEvent::VISIBILITY_PUBLIC)
            ->whereIn('status', [BookingEvent::STATUS_ACTIVE, BookingEvent::STATUS_PAUSED])->orderBy('slug')->pluck('slug')
            ->map(fn (string $slug) => '/booking/' . rawurlencode($slug));

        return array_values(array_merge(['/booking', '/booking/privacy-policy'], $events->all()));
    }

    /**
     * @description See AppManifest::robotsDisallowed() - the secret link of an event and the cancel
     *   link of a reservation (a secret in the address) in every language.
     * @return array<int, string>
     */
    public function robotsDisallowed(): array
    {
        return ['/*/booking/link/', '/*/booking/cancel/'];
    }

    /**
     * @description See AppManifest::sensitivePermissions() - the log (IP addresses) and the
     *   reservations with the contacts of the visitors.
     * @return array<int, string>
     */
    public function sensitivePermissions(): array
    {
        return ['booking-view-logs', 'booking-reservations-view'];
    }
}
