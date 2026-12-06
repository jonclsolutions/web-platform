<?php
/**
 * @file BookingSetting.php
 * @path app/Apps/Booking/Models/BookingSetting.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Settings of JS Rezervace (booking_settings, one row): the maintenance switch of the
 *   public part (`is_booking_active` + message) and the global pause of the reservations
 *   (`is_accepting` + message per language - the pages stay up, no event takes reservations) and
 *   the texts of the e-mails to the visitors per language (BookingEmailTemplate).
 * @note `pause_message` is the Czech copy of `pause_message_i18n` (kept on every save). A new row
 *   gets the built-in Czech and English texts of the e-mails.
 * @dependencies BookingLanguage, BookingEmailTemplate (columns booking_email_*_i18n)
 */

namespace App\Apps\Booking\Models;

use App\Apps\Booking\Support\BookingEmailTemplate;
use App\Apps\Booking\Support\BookingLanguage;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property bool $is_booking_active The public part works (false = maintenance, 503).
 * @property string|null $maintenance_message Text of the maintenance page.
 * @property bool $is_accepting Reservations are taken (false = global pause).
 * @property string|null $pause_message Text shown instead of the choice of a time (Czech).
 * @property array<string, string>|null $pause_message_i18n The text per language.
 * @property array<string, string>|null $booking_email_subject_i18n Texts of the e-mails (BookingEmailTemplate).
 * @property array<string, string>|null $booking_email_title_i18n
 * @property array<string, string>|null $booking_email_intro_i18n
 * @property array<string, string>|null $booking_email_outro_i18n
 * @property array<string, array<string, string>>|null $booking_email_labels_i18n
 * @property bool $show_footer_copyright The copyright line of the public footer shown (Texty rezervací).
 */
class BookingSetting extends Model
{
    protected $table = 'booking_settings';

    /** @description Cache key of the row read by every public request (maintenance, pause). */
    public const ACTIVE_CACHE_KEY = 'site_setting_active_booking';

    protected $fillable = [
        'is_booking_active', 'maintenance_message', 'is_accepting', 'pause_message', 'pause_message_i18n',
        'booking_email_subject_i18n', 'booking_email_title_i18n', 'booking_email_intro_i18n', 'booking_email_outro_i18n', 'booking_email_labels_i18n',
        'show_footer_copyright',
    ];

    protected $attributes = ['is_booking_active' => true, 'is_accepting' => true, 'show_footer_copyright' => true];

    protected $casts = [
        'is_booking_active' => 'boolean',
        'is_accepting'      => 'boolean',
        'show_footer_copyright' => 'boolean',
        'pause_message_i18n'         => 'array',
        'booking_email_subject_i18n' => 'array',
        'booking_email_title_i18n'   => 'array',
        'booking_email_intro_i18n'   => 'array',
        'booking_email_outro_i18n'   => 'array',
        'booking_email_labels_i18n'  => 'array',
    ];

    /**
     * @description Keeps the Czech copy of the pause text.
     * @return void
     */
    protected static function booted(): void
    {
        // a new row has complete e-mails in Czech and English (the default languages of a module)
        static::creating(function (self $settings): void {
            self::withDefaultTexts($settings);
        });
        static::saving(function (self $settings): void {
            if ($settings->isDirty('pause_message_i18n')) {
                $czech = ($settings->pause_message_i18n ?? [])[BookingLanguage::PRIMARY] ?? null;
                $settings->pause_message = is_string($czech) && $czech !== '' ? $czech : null;
            }
        });
    }

    /**
     * @description The text of the global pause in a language (otherwise the Czech one), null =
     *   none written (the public pages show their own default).
     * @param string $lang Language code.
     * @return string|null
     */
    public function pauseText(string $lang): ?string
    {
        $texts = is_array($this->pause_message_i18n) ? $this->pause_message_i18n : [];
        foreach ([$lang, BookingLanguage::PRIMARY] as $code) {
            if (is_string($texts[$code] ?? null) && trim($texts[$code]) !== '') {
                return $texts[$code];
            }
        }

        return is_string($this->pause_message) && trim($this->pause_message) !== '' ? $this->pause_message : null;
    }

    /**
     * @description The settings row (created with the defaults when missing).
     * @return self
     */
    public static function current(): self
    {
        return self::query()->firstOrCreate([]);
    }

    /**
     * @description The stored row for reading only - without one, an unsaved row with the default
     *   texts (what a new row would have; a read never creates the row).
     * @return self
     */
    public static function stored(): self
    {
        return self::query()->first() ?? self::withDefaultTexts(new self());
    }

    /**
     * @description Fills the empty Czech and English texts of the e-mails with the built-in ones.
     * @param self $settings The row (changed in place).
     * @return self
     */
    private static function withDefaultTexts(self $settings): self
    {
        BookingEmailTemplate::completeDefaults($settings);
        BookingEmailTemplate::completeLanguage($settings, 'en', BookingEmailTemplate::EN_DEFAULTS);

        return $settings;
    }
}
