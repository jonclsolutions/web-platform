<?php
/**
 * @file BookingNotificationSource.php
 * @path app/Apps/Booking/Services/BookingNotificationSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Notifications of the reservations: new reservations of the public pages since the
 *   last look at the page Rezervace (unread, red - for everybody who may see the reservations,
 *   whether he gets the e-mails or not; a reservation made in the administration is known to its
 *   author); texts missing in the active languages of the
 *   reservations (attention, orange - for the admins who may edit them) - the texts of the public
 *   pages and their browser titles (Texty rezervací), the texts of the events (Rezervační události),
 *   the texts of the e-mails to the visitors (Czech always) and of the global pause (Nastavení
 *   rezervací). Each also carries `preparing`: the same in the switched off languages (a grey dot -
 *   the language is being prepared, visitors do not see it). Registered in
 *   BookingApp::notificationSources().
 * @dependencies BookingContentMissing, BookingReservation, BookingSetting, BookingEmailTemplate,
 *   MissingTranslations, MissingPageTitles, TranslationController, NotificationContext
 */

namespace App\Apps\Booking\Services;

use App\Apps\Booking\Models\BookingReservation;
use App\Apps\Booking\Models\BookingSetting;
use App\Apps\Booking\Support\BookingEmailTemplate;
use App\Apps\Booking\Support\BookingLanguage;
use App\Http\Controllers\Api\TranslationController;
use App\Services\Notifications\NotificationContext;
use App\Services\Notifications\NotificationSource;
use App\Support\I18n\MissingPageTitles;
use App\Support\I18n\MissingTranslations;

final class BookingNotificationSource implements NotificationSource
{
    /** @description Permission that edits the texts, the titles, the e-mails and the pause. */
    private const SETTINGS_UPDATE = 'booking-settings-update';

    /** @description Permission of the page of the reservations. */
    private const RESERVATIONS_VIEW = 'booking-reservations-view';

    /** @description Permission that edits the events. */
    private const EVENTS_MANAGE = 'booking-events-manage';

    /** @description See NotificationSource::kinds(). */
    public function kinds(NotificationContext $context): array
    {
        $kinds = [];
        if ($context->can(self::RESERVATIONS_VIEW)) {
            $kinds[] = $context->created('booking_reservations', '/admin/booking/reservations',
                BookingReservation::query()->where('source', BookingReservation::SOURCE_PUBLIC));
        }
        $module = BookingLanguage::MODULE;
        $active = TranslationController::activeLanguageCodes($module);
        $inactive = TranslationController::inactiveLanguageCodes($module);
        $content = BookingContentMissing::byLanguage($active);
        $preparing = BookingContentMissing::byLanguage($inactive);

        if ($context->can(self::SETTINGS_UPDATE)) {
            $missing = MissingTranslations::byLanguage($module);
            $kinds[] = $context->attention('booking_texts_missing', '/admin/booking/texts', array_sum($missing), $missing,
                MissingTranslations::byLanguage($module, $inactive));
            $titles = MissingPageTitles::byLanguage($module);
            $kinds[] = $context->attention('booking_page_titles_missing', '/admin/booking/texts', array_sum($titles), $titles,
                MissingPageTitles::byLanguage($module, $inactive));
            // Czech always: the e-mail cannot be sent without its Czech texts
            $email = BookingEmailTemplate::countsByLanguage(BookingSetting::stored(), array_merge([BookingLanguage::PRIMARY], $active));
            $kinds[] = $context->attention('booking_email_missing', '/admin/booking/settings', array_sum($email), $email,
                $preparing['booking_email']);
            $kinds[] = $context->attention('booking_pause_missing', '/admin/booking/settings', array_sum($content['booking_pause']),
                $content['booking_pause'], $preparing['booking_pause']);
        }
        if ($context->can(self::EVENTS_MANAGE)) {
            $kinds[] = $context->attention('booking_events_missing', '/admin/booking/events', array_sum($content['booking_events']),
                $content['booking_events'], $preparing['booking_events']);
        }

        return $kinds;
    }
}
