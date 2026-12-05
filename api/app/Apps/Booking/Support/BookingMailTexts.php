<?php
/**
 * @file BookingMailTexts.php
 * @path app/Apps/Booking/Support/BookingMailTexts.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The parts of the e-mails of the reservations that depend on the reservation, in its
 *   language: the placeholders of the texts ({name}, {event} …), the subject on one line, the day
 *   and the time in the zone of the installation with the names of the days and months of the
 *   language (Carbon), the summary rows (event, time, place, persons) and the sentence about the
 *   cancel deadline. The texts themselves come from BookingEmailTemplate::forLang().
 * @dependencies BookingEvent, BookingReservation, BookingLanguage, AppTime.
 */

namespace App\Apps\Booking\Support;

use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingReservation;
use App\Support\Time\AppTime;
use Illuminate\Support\Carbon;

final class BookingMailTexts
{
    /**
     * @description A subject of an e-mail: the placeholders filled and the text on one line (an
     *   own text may hold line breaks - a subject never does).
     * @param string $text The text of the subject.
     * @param array<string, string> $values Placeholder → value.
     * @return string
     */
    public static function subject(string $text, array $values): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', self::replace($text, $values)));
    }

    /**
     * @description Puts the values into the placeholders of a text ({event}, {name} …).
     * @param string $text The text.
     * @param array<string, string> $values Placeholder → value.
     * @return string
     */
    public static function replace(string $text, array $values): string
    {
        foreach ($values as $name => $value) {
            $text = str_replace('{' . $name . '}', $value, $text);
        }

        return $text;
    }

    /**
     * @description The day and the time of a reservation for people in a language, in the zone of
     *   the installation: "pondělí, 7. prosince 2026, 09:00–10:00" (an end on another day carries
     *   its date).
     * @param Carbon $start
     * @param Carbon $end
     * @param string $lang Language of the reservation.
     * @return string
     */
    public static function when(Carbon $start, Carbon $end, string $lang): string
    {
        $locale = BookingLanguage::locale($lang);
        $zone = AppTime::displayZone();
        $from = $start->copy()->setTimezone($zone)->locale($locale);
        $to = $end->copy()->setTimezone($zone)->locale($locale);
        $endText = $from->isSameDay($to) ? $to->format('H:i') : $to->isoFormat('LL') . ' ' . $to->format('H:i');

        return $from->isoFormat('dddd, LL') . ', ' . $from->format('H:i') . '–' . $endText;
    }

    /**
     * @description The rows of the summary of a reservation (label => value) for the e-mail, in
     *   the language of the reservation.
     * @param BookingEvent $event
     * @param BookingReservation $reservation
     * @param array<string, string> $texts Texts of the template in the language (forLang()).
     * @return array{summaryHeader: string, summary: array<int, array{label: string, value: string}>}
     */
    public static function summary(BookingEvent $event, BookingReservation $reservation, array $texts): array
    {
        $lang = $reservation->lang ?: BookingLanguage::PRIMARY;
        $rows = [
            ['label' => $texts['label_event'], 'value' => (string) $event->text('name', $lang)],
            ['label' => $texts['label_when'], 'value' => self::when($reservation->starts_at, $reservation->ends_at, $lang)],
        ];
        $location = $event->text('location', $lang);
        if ($location !== null) {
            $rows[] = ['label' => $texts['label_location'], 'value' => $location];
        }
        if ($event->capacity_unit === BookingEvent::UNIT_PERSONS) {
            $rows[] = ['label' => $texts['label_persons'], 'value' => (string) $reservation->persons];
        }

        return ['summaryHeader' => $texts['summary_header'], 'summary' => $rows];
    }

    /**
     * @description The sentence about the deadline of the cancelling, in the language of the
     *   reservation.
     * @param BookingEvent $event
     * @param BookingReservation $reservation
     * @param array<string, string> $texts Texts of the template in the language (forLang()).
     * @return string
     */
    public static function cancelDeadline(BookingEvent $event, BookingReservation $reservation, array $texts): string
    {
        if ($event->cancel_notice_minutes <= 0) {
            return $texts['cancel_anytime'];
        }
        $locale = BookingLanguage::locale($reservation->lang ?: BookingLanguage::PRIMARY);
        $deadline = $reservation->starts_at->copy()->subMinutes($event->cancel_notice_minutes)->setTimezone(AppTime::displayZone())->locale($locale);

        return self::replace($texts['cancel_deadline'], ['deadline' => $deadline->isoFormat('LL') . ' ' . $deadline->format('H:i')]);
    }

    /**
     * @description Values of the placeholders of every text of a reservation ({name}, {event} in
     *   its language).
     * @param BookingReservation $reservation The reservation (its event loaded).
     * @return array<string, string>
     */
    public static function values(BookingReservation $reservation): array
    {
        return [
            'name'  => (string) $reservation->name,
            'event' => (string) $reservation->event->text('name', $reservation->lang ?: BookingLanguage::PRIMARY),
        ];
    }
}
