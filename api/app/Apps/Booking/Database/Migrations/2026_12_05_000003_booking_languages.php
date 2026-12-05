<?php
/**
 * @file 2026_12_05_000003_booking_languages.php
 * @path app/Apps/Booking/Database/Migrations/2026_12_05_000003_booking_languages.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description JS Rezervace in more languages (the languages of its translation module `booking`):
 *   - booking_events: the texts for the visitors per language - `name_i18n`, `description_i18n`,
 *     `location_i18n`, `pause_message_i18n`, `confirmation_note_i18n` (`{ "cz": "…", "en": "…" }`);
 *     the former columns stay as the Czech copy (lists, search, sorting, logs) and are filled into
 *     the Czech text;
 *   - booking_settings: the text of the global pause per language (`pause_message_i18n`) and the
 *     e-mails to the visitors per language (`booking_email_*_i18n` - BookingEmailTemplate, the same
 *     editor as the order e-mails); the former own Czech texts (`mail_texts`, one language) move
 *     into the Czech template, the empty Czech and English texts get the built-in ones,
 *     `mail_texts` is dropped;
 *   - booking_reservations: `lang` - the language of the visitor (its e-mails and links).
 * @dependencies BookingEmailTemplate (DEFAULTS, completeDefaults), 2026_12_05_000001 (mail_texts)
 */

use App\Apps\Booking\Support\BookingEmailTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @description Texts of an event per language: former column => new column. */
    private const EVENT_TEXTS = [
        'name'              => 'name_i18n',
        'description'       => 'description_i18n',
        'location'          => 'location_i18n',
        'pause_message'     => 'pause_message_i18n',
        'confirmation_note' => 'confirmation_note_i18n',
    ];

    /** @description Former own texts of the e-mails => key of the template (flat or label). */
    private const MAIL_KEYS = [
        'confirm_subject'     => 'subject',
        'confirm_heading'     => 'title',
        'confirm_intro'       => 'intro',
        'confirm_outro'       => 'outro',
        'cancel_subject'      => 'cancel_subject',
        'cancel_heading'      => 'cancel_title',
        'cancel_intro_client' => 'cancel_intro_client',
        'cancel_intro_admin'  => 'cancel_intro_admin',
        'cancel_outro_client' => 'cancel_outro_client',
        'cancel_outro_admin'  => 'cancel_outro_admin',
    ];

    /**
     * @description Adds the columns and moves the texts (each step skipped when done).
     * @return void
     */
    public function up(): void
    {
        foreach (self::EVENT_TEXTS as $old => $new) {
            if (!Schema::hasColumn('booking_events', $new)) {
                Schema::table('booking_events', fn (Blueprint $table) => $table->json($new)->nullable());
            }
        }
        DB::table('booking_events')->orderBy('id')->each(function (object $row) {
            $update = [];
            foreach (self::EVENT_TEXTS as $old => $new) {
                $text = is_string($row->{$old} ?? null) ? trim($row->{$old}) : '';
                if (($row->{$new} ?? null) === null && $text !== '') {
                    $update[$new] = json_encode(['cz' => $text], JSON_UNESCAPED_UNICODE);
                }
            }
            if ($update !== []) {
                DB::table('booking_events')->where('id', $row->id)->update($update);
            }
        });

        $settingsColumns = array_merge(['pause_message_i18n'], BookingEmailTemplate::FIELDS);
        foreach ($settingsColumns as $column) {
            if (!Schema::hasColumn('booking_settings', $column)) {
                Schema::table('booking_settings', fn (Blueprint $table) => $table->json($column)->nullable());
            }
        }
        $hasMailTexts = Schema::hasColumn('booking_settings', 'mail_texts');
        DB::table('booking_settings')->orderBy('id')->each(function (object $row) use ($hasMailTexts) {
            $settings = new \stdClass();
            foreach (BookingEmailTemplate::FIELDS as $field) {
                $settings->{$field} = json_decode((string) ($row->{$field} ?? 'null'), true) ?? [];
            }
            $own = $hasMailTexts ? (json_decode((string) ($row->mail_texts ?? 'null'), true) ?? []) : [];
            $labels = $settings->booking_email_labels_i18n['cz'] ?? [];
            foreach (self::MAIL_KEYS as $from => $key) {
                $text = is_string($own[$from] ?? null) ? trim($own[$from]) : '';
                // the greeting is its own text now - a former intro starting with it loses it
                $text = trim((string) preg_replace('/^Dobrý den\s*\{name\}\s*,\s*/u', '', $text));
                if ($text === '') {
                    continue;
                }
                if (in_array($key, BookingEmailTemplate::FLAT, true)) {
                    $settings->{"booking_email_{$key}_i18n"}['cz'] = $text;
                } else {
                    $labels[$key] = $text;
                }
            }
            if ($labels !== []) {
                $settings->booking_email_labels_i18n['cz'] = $labels;
            }
            BookingEmailTemplate::completeDefaults($settings);
            // English is a default language of a module - its e-mails complete too (filled texts stay)
            BookingEmailTemplate::completeLanguage($settings, 'en', BookingEmailTemplate::EN_DEFAULTS);

            $update = [];
            foreach (BookingEmailTemplate::FIELDS as $field) {
                $update[$field] = json_encode($settings->{$field}, JSON_UNESCAPED_UNICODE);
            }
            $pause = is_string($row->pause_message ?? null) ? trim($row->pause_message) : '';
            if (($row->pause_message_i18n ?? null) === null && $pause !== '') {
                $update['pause_message_i18n'] = json_encode(['cz' => $pause], JSON_UNESCAPED_UNICODE);
            }
            DB::table('booking_settings')->where('id', $row->id)->update($update);
        });
        if ($hasMailTexts) {
            Schema::table('booking_settings', fn (Blueprint $table) => $table->dropColumn('mail_texts'));
        }

        if (!Schema::hasColumn('booking_reservations', 'lang')) {
            Schema::table('booking_reservations', function (Blueprint $table) {
                $table->string('lang', 8)->default('cz')->after('note');
            });
        }
    }

    /**
     * @description Removes the columns; the Czech texts stay in the former columns; `mail_texts`
     *   comes back empty (the built-in texts).
     * @return void
     */
    public function down(): void
    {
        if (Schema::hasColumn('booking_reservations', 'lang')) {
            Schema::table('booking_reservations', fn (Blueprint $table) => $table->dropColumn('lang'));
        }
        if (!Schema::hasColumn('booking_settings', 'mail_texts')) {
            Schema::table('booking_settings', fn (Blueprint $table) => $table->json('mail_texts')->nullable());
        }
        foreach (array_merge(['pause_message_i18n'], BookingEmailTemplate::FIELDS) as $column) {
            if (Schema::hasColumn('booking_settings', $column)) {
                Schema::table('booking_settings', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
        foreach (self::EVENT_TEXTS as $new) {
            if (Schema::hasColumn('booking_events', $new)) {
                Schema::table('booking_events', fn (Blueprint $table) => $table->dropColumn($new));
            }
        }
    }
};
