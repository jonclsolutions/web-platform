<?php
/**
 * @file BookingEmailTemplate.php
 * @path app/Apps/Booking/Support/BookingEmailTemplate.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Texts of the e-mails of the reservations to the visitors in the language of the
 *   reservation (BookingReservation::$lang) - the shared mechanism of the e-mails editable per
 *   language (I18nEmailTemplate, the same editor as the order e-mails): the confirmation (subject,
 *   title, greeting, intro, the labels of the summary, the cancel link, the closing line) and the
 *   cancellation (its own subject, title and texts - by the visitor and by us, the reason). Edited
 *   in the admin (Nastavení rezervací → Texty e-mailů, booking_settings.booking_email_*_i18n); a
 *   language without a text uses the Czech one, then the built-in default.
 * @note Placeholders of every text: {name} (name of the visitor), {event} (name of the event in the
 *   language of the reservation); {deadline} (the cancel deadline) and {reason} in their texts.
 * @dependencies BookingSetting (the texts), I18nEmailTemplate (the language fallback).
 */

namespace App\Apps\Booking\Support;

use App\Apps\Booking\Models\BookingSetting;
use App\Support\Mail\I18nEmailTemplate;

class BookingEmailTemplate extends I18nEmailTemplate
{
    /** @description Column prefix of the template (booking_settings `booking_email_*_i18n`). */
    public const PREFIX = 'booking_email';

    /** @description Template columns of booking_settings (admin API, language purge). */
    public const FIELDS = ['booking_email_subject_i18n', 'booking_email_title_i18n', 'booking_email_intro_i18n', 'booking_email_outro_i18n', 'booking_email_labels_i18n'];

    /**
     * @description Built-in Czech texts (Czech = the default language): the last resort of a text
     *   the admin could not fill in yet - the Czech template must be complete to be saved.
     */
    public const DEFAULTS = [
        'subject'             => 'Potvrzení rezervace – {event}',
        'title'               => 'Rezervace je potvrzená',
        'intro'               => 'děkujeme, vaši rezervaci jsme přijali.',
        'outro'               => 'V příloze je soubor .ics – otevřením si termín přidáte do kalendáře.',
        'greeting'            => 'Dobrý den',
        'summary_header'      => 'Shrnutí rezervace',
        'label_event'         => 'Rezervace',
        'label_when'          => 'Termín',
        'label_location'      => 'Místo',
        'label_persons'       => 'Počet osob',
        'cancel_button'       => 'Zrušit rezervaci',
        'cancel_deadline'     => 'Rezervaci můžete zrušit nejpozději {deadline}.',
        'cancel_anytime'      => 'Rezervaci můžete zrušit až do jejího začátku.',
        // the e-mail of a cancelled reservation (edited in the same place)
        'cancel_subject'      => 'Zrušená rezervace – {event}',
        'cancel_title'        => 'Rezervace je zrušená',
        'cancel_intro_client' => 'vaši rezervaci jsme podle vašeho přání zrušili.',
        'cancel_outro_client' => 'Pokud jste o zrušení nežádali nebo máte dotaz, ozvěte se nám prosím – kontakt najdete níže.',
        'cancel_intro_admin'  => 'je nám líto, ale vaši rezervaci jsme museli zrušit.',
        'cancel_outro_admin'  => 'Omlouváme se za komplikace. Nový termín si můžete zarezervovat znovu, s dotazem se nám ozvěte – kontakt najdete níže.',
        'cancel_reason'       => 'Důvod: {reason}',
    ];

    /**
     * @description Built-in English texts - a new installation offers Czech and English (the
     *   default languages of a module), so both get complete e-mails (completeLanguage()).
     */
    public const EN_DEFAULTS = [
        'subject'             => 'Booking confirmed – {event}',
        'title'               => 'Your booking is confirmed',
        'intro'               => 'thank you, we have received your booking.',
        'outro'               => 'The attached .ics file adds the time to your calendar.',
        'greeting'            => 'Hello',
        'summary_header'      => 'Booking summary',
        'label_event'         => 'Booking',
        'label_when'          => 'Date and time',
        'label_location'      => 'Place',
        'label_persons'       => 'Persons',
        'cancel_button'       => 'Cancel the booking',
        'cancel_deadline'     => 'You can cancel the booking until {deadline}.',
        'cancel_anytime'      => 'You can cancel the booking until it begins.',
        'cancel_subject'      => 'Booking cancelled – {event}',
        'cancel_title'        => 'Your booking is cancelled',
        'cancel_intro_client' => 'we have cancelled your booking as you asked.',
        'cancel_outro_client' => 'If you did not ask for the cancellation or have a question, please contact us – our contact is below.',
        'cancel_intro_admin'  => 'we are sorry, but we had to cancel your booking.',
        'cancel_outro_admin'  => 'We apologise for the inconvenience. You are welcome to book a new time; for questions please contact us – our contact is below.',
        'cancel_reason'       => 'Reason: {reason}',
    ];

    /** @description Labels kept with their line breaks (longer texts of the cancellation). */
    public const LONG_LABELS = ['cancel_intro_client', 'cancel_outro_client', 'cancel_intro_admin', 'cancel_outro_admin'];

    /** @description Longest subject / title / label. */
    public const SHORT_LIMIT = 255;

    /** @description Longest intro / outro / long label. */
    public const LONG_LIMIT = 2000;

    /**
     * @description Every text of the template in a language (key of DEFAULTS → text): the text of
     *   the language, otherwise the Czech one, otherwise the built-in one.
     * @param string|null $lang Language of the reservation (null / empty = Czech).
     * @param BookingSetting|null $settings The settings row (null = read it).
     * @return array<string, string>
     */
    public static function forLang(?string $lang, ?BookingSetting $settings = null): array
    {
        $lang = $lang ?: BookingLanguage::PRIMARY;
        $settings ??= BookingSetting::current();
        $labels = self::textMap($settings->booking_email_labels_i18n ?? null);
        $texts = [];
        foreach (self::DEFAULTS as $key => $default) {
            $texts[$key] = in_array($key, self::FLAT, true)
                ? self::resolve(self::textMap($settings->{self::PREFIX . "_{$key}_i18n"} ?? null), $lang, $default)
                : self::resolveLabel(self::textMap($labels[$lang] ?? null), self::textMap($labels[BookingLanguage::PRIMARY] ?? null), $key, $default);
        }

        return $texts;
    }

    /**
     * @description Fills the empty texts of one language with the given texts (a new installation,
     *   the migration of an existing one - filled texts stay).
     * @param object $settings Settings row - changed in place.
     * @param string $lang Language code.
     * @param array<string, string> $texts Key of DEFAULTS → text.
     * @return bool Something was filled in.
     */
    public static function completeLanguage(object $settings, string $lang, array $texts): bool
    {
        $filled = false;
        $labelsColumn = self::PREFIX . '_labels_i18n';
        $labels = self::textMap($settings->{$labelsColumn} ?? null);
        $langLabels = self::textMap($labels[$lang] ?? null);
        foreach (self::missingIn($settings, $lang) as $key) {
            if (!isset($texts[$key])) {
                continue;
            }
            if (in_array($key, self::FLAT, true)) {
                $column = self::PREFIX . "_{$key}_i18n";
                $map = self::textMap($settings->{$column} ?? null);
                $map[$lang] = $texts[$key];
                $settings->{$column} = $map;
            } else {
                $langLabels[$key] = $texts[$key];
            }
            $filled = true;
        }
        if ($langLabels !== self::textMap($labels[$lang] ?? null)) {
            $labels[$lang] = $langLabels;
            $settings->{$labelsColumn} = $labels;
        }

        return $filled;
    }

    /**
     * @description Removes the texts of a deleted language from the template.
     * @param string $code Language code.
     * @return void
     */
    public static function forget(string $code): void
    {
        $settings = BookingSetting::query()->first();
        if ($settings === null) {
            return;
        }
        $code = strtolower($code);
        $dirty = false;
        foreach (self::FIELDS as $field) {
            $texts = self::textMap($settings->{$field} ?? null);
            if (array_key_exists($code, $texts)) {
                unset($texts[$code]);
                $settings->{$field} = $texts;
                $dirty = true;
            }
        }
        if ($dirty) {
            $settings->save();
        }
    }
}
