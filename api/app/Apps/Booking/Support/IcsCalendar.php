<?php
/**
 * @file IcsCalendar.php
 * @path app/Apps/Booking/Support/IcsCalendar.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The calendar file (.ics, RFC 5545) attached to the confirmation of a reservation -
 *   "add to my calendar" in any calendar application: one event with the start and the end in UTC,
 *   the name and the place of the event, a stable id; the e-mail of a cancellation carries the same
 *   id with METHOD:CANCEL, so the calendar removes the time (audit 2026-12-04 B13).
 * @note Text values are escaped (backslash, comma, semicolon, new lines) and the lines are folded
 *   at 75 octets without splitting a UTF-8 character; lines end with CRLF.
 * @note The texts of the event are in the language of the reservation (otherwise Czech).
 * @dependencies BookingEvent, BookingReservation, BookingLanguage.
 */

namespace App\Apps\Booking\Support;

use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingReservation;
use Illuminate\Support\Carbon;

final class IcsCalendar
{
    /** @description MIME type of the attachment. */
    public const MIME = 'text/calendar; charset=utf-8; method=PUBLISH';

    /** @description MIME type of the cancellation. */
    public const MIME_CANCEL = 'text/calendar; charset=utf-8; method=CANCEL';

    /**
     * @description The calendar file of one reservation.
     * @param BookingEvent $event
     * @param BookingReservation $reservation
     * @param string $host Host of the installation (part of the id).
     * @param bool $cancelled The cancellation of the entry (METHOD:CANCEL, a higher SEQUENCE).
     * @return string The file (CRLF lines).
     */
    public static function forReservation(BookingEvent $event, BookingReservation $reservation, string $host, bool $cancelled = false): string
    {
        $lang = $reservation->lang ?: BookingLanguage::PRIMARY;
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//JS web-platform//Booking//' . strtoupper(BookingLanguage::locale($lang)),
            'CALSCALE:GREGORIAN',
            'METHOD:' . ($cancelled ? 'CANCEL' : 'PUBLISH'),
            'BEGIN:VEVENT',
            'UID:booking-' . $reservation->id . '@' . (preg_replace('/[^A-Za-z0-9.\-]/', '', $host) ?: 'localhost'),
            'SEQUENCE:' . ($cancelled ? 1 : 0),
            'DTSTAMP:' . self::utc(Carbon::now()),
            'DTSTART:' . self::utc($reservation->starts_at),
            'DTEND:' . self::utc($reservation->ends_at),
            'SUMMARY:' . self::text((string) $event->text('name', $lang)),
        ];
        if (($location = $event->text('location', $lang)) !== null) {
            $lines[] = 'LOCATION:' . self::text($location);
        }
        if (($description = $event->text('description', $lang)) !== null) {
            $lines[] = 'DESCRIPTION:' . self::text($description);
        }
        $lines[] = 'STATUS:' . ($cancelled ? 'CANCELLED' : 'CONFIRMED');
        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map([self::class, 'fold'], $lines)) . "\r\n";
    }

    /**
     * @description A moment as an iCalendar UTC date-time ("20261207T080000Z").
     * @param Carbon $time
     * @return string
     */
    private static function utc(Carbon $time): string
    {
        return $time->copy()->utc()->format('Ymd\THis\Z');
    }

    /**
     * @description An escaped TEXT value (RFC 5545 3.3.11).
     * @param string $value
     * @return string
     */
    private static function text(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $value);
    }

    /**
     * @description Folds a line into parts of at most 75 octets (continuations start with a space),
     *   never inside a UTF-8 character.
     * @param string $line
     * @return string
     */
    private static function fold(string $line): string
    {
        $parts = [];
        $current = '';
        $limit = 75;
        foreach (mb_str_split($line) as $char) {
            if (strlen($current) + strlen($char) > $limit) {
                $parts[] = $current;
                $current = ' ';
                $limit = 75;
            }
            $current .= $char;
        }
        $parts[] = $current;

        return implode("\r\n", $parts);
    }
}
