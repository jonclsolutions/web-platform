<?php
/**
 * @file BookingContentMissing.php
 * @path app/Apps/Booking/Services/BookingContentMissing.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Content of the reservations stored per language whose text is missing in a
 *   language - the parts of AppManifest::contentMissing() (a language is switched on only without
 *   any) and of the orange / grey numbers of the menu (BookingNotificationSource):
 *   - `booking_events`: events the visitors may reach (not archived) with a text written in some
 *     language but empty in the language (name, description, place, pause text, confirmation note);
 *   - `booking_pause`: the text of the global pause written but empty in the language;
 *   - `booking_email`: the empty texts of the e-mails to the visitors (BookingEmailTemplate).
 * @note An optional text nobody wrote (e.g. no description) counts nothing - like the content of
 *   the website (WebContentMissing).
 * @dependencies BookingEvent, BookingSetting, BookingEmailTemplate.
 */

namespace App\Apps\Booking\Services;

use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingSetting;
use App\Apps\Booking\Support\BookingEmailTemplate;

final class BookingContentMissing
{
    /** @description Parts of the content (keys of the completeness of a language). */
    public const PARTS = ['booking_events', 'booking_pause', 'booking_email'];

    /**
     * @description What one language lacks, per part (0 = nothing).
     * @param string $code Language code.
     * @return array{booking_events: int, booking_pause: int, booking_email: int}
     */
    public static function counts(string $code): array
    {
        $code = strtolower($code);
        $columns = array_column(BookingEvent::TEXTS, 0);
        $events = BookingEvent::query()->where('status', '!=', BookingEvent::STATUS_ARCHIVED)->get(['id', ...$columns])
            ->filter(fn (BookingEvent $event) => self::missesText($event, $columns, $code))
            ->count();
        $settings = BookingSetting::stored();

        return [
            'booking_events' => $events,
            'booking_pause'  => self::missesText($settings, ['pause_message_i18n'], $code) ? 1 : 0,
            'booking_email'  => count(BookingEmailTemplate::missingIn($settings, $code)),
        ];
    }

    /**
     * @description What the given languages lack, per part and language - only the languages
     *   that lack something.
     * @param array<int, string> $codes Language codes.
     * @return array<string, array<string, int>> Part => (language => count), every part present.
     */
    public static function byLanguage(array $codes): array
    {
        $result = array_fill_keys(self::PARTS, []);
        foreach (array_unique(array_map('strtolower', $codes)) as $code) {
            foreach (self::counts($code) as $part => $count) {
                if ($count > 0) {
                    $result[$part][$code] = $count;
                }
            }
        }

        return $result;
    }

    /**
     * @description Whether a text written in some language is empty in the language.
     * @param object $record Record with the text columns cast to arrays.
     * @param array<int, string> $columns Columns per language.
     * @param string $code Language code (lower case).
     * @return bool
     */
    private static function missesText(object $record, array $columns, string $code): bool
    {
        foreach ($columns as $column) {
            $texts = array_change_key_case(is_array($record->{$column}) ? $record->{$column} : [], CASE_LOWER);
            $written = array_filter($texts, fn ($text) => is_string($text) && trim($text) !== '');
            if ($written !== [] && !isset($written[$code])) {
                return true;
            }
        }

        return false;
    }
}
