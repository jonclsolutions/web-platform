<?php
/**
 * @file BookingEvent.php
 * @path app/Apps/Booking/Models/BookingEvent.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A reservation event of JS Rezervace (booking_events): what a visitor books, how it
 *   is reached (public with its slug / only with the link token), its state, its mode (fixed
 *   slots / a free start with a length of stay), the capacity (in reservations or persons), the
 *   window of booking, the cancelling by the visitor, the limit per e-mail and the form fields.
 *   Its weekly rules (BookingRule) and the exceptions on dates (BookingException) are saved with
 *   it as one whole.
 * @note Author of the record (issue #82): HasAuthorship; history: HasHistory (its rules and
 *   exceptions are written into the log of the event, not into the history).
 * @note Texts for the visitors per language (TEXTS, `*_i18n` - the languages of the module
 *   `booking`): the former columns (`name`, `description` …) hold the Czech text (lists, search,
 *   sorting, logs) and follow the Czech text of `*_i18n` on every save (and the other way round
 *   for a write of the former column - the creation by its name, the test data); only the `*_i18n`
 *   columns are in the history. text() = the text of a language, otherwise the Czech one.
 * @dependencies BookingRule, BookingException, BookingReservation, BookingSignals (instant updates).
 */

namespace App\Apps\Booking\Models;

use App\Apps\Booking\Support\BookingLanguage;
use App\Apps\Booking\Support\BookingSignals;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name Name shown to the visitor (max 160).
 * @property string|null $description Text of the public page (plain text).
 * @property string|null $location Place of the event.
 * @property string $slug Address of a public event (/booking/{slug}).
 * @property string $link_token Random address of every event (/booking/link/{token}).
 * @property string $visibility public | link
 * @property string $status active | paused | archived
 * @property string|null $pause_message Text shown while the event is paused.
 * @property string $mode slots | duration
 * @property int $capacity Places of one time (reservations or persons).
 * @property string $capacity_unit reservations | persons
 * @property int|null $max_persons Most persons of one reservation (unit persons).
 * @property int|null $slot_step_minutes Step of the starts (mode duration).
 * @property array<int, int>|null $durations Offered lengths of stay in minutes (mode duration).
 * @property int $min_notice_minutes Earliest start = now + this.
 * @property int $max_days_ahead Latest day = today + this.
 * @property bool $allow_client_cancel The visitor may cancel by the link of the e-mail.
 * @property int $cancel_notice_minutes ... at the latest this many minutes before the start.
 * @property int $max_active_per_email Most future reservations of one e-mail address (0 = off).
 * @property int $max_active_per_ip Most future public reservations from one IP address (0 = off).
 * @property string $field_phone required | optional | hidden
 * @property string $field_note required | optional | hidden
 * @property bool $note_health_warning Warn under the note not to write health data.
 * @property string|null $confirmation_note Text added to the confirmation e-mail.
 * @property array<string, string>|null $name_i18n Name per language (TEXTS - the same for the others).
 * @property array<string, string>|null $description_i18n
 * @property array<string, string>|null $location_i18n
 * @property array<string, string>|null $pause_message_i18n
 * @property array<string, string>|null $confirmation_note_i18n
 */
class BookingEvent extends Model
{
    use HasAuthorship, HasHistory;

    public const VISIBILITY_PUBLIC = 'public';
    public const VISIBILITY_LINK = 'link';
    public const VISIBILITIES = [self::VISIBILITY_PUBLIC, self::VISIBILITY_LINK];

    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_ARCHIVED = 'archived';
    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_PAUSED, self::STATUS_ARCHIVED];

    public const MODE_SLOTS = 'slots';
    public const MODE_DURATION = 'duration';
    public const MODES = [self::MODE_SLOTS, self::MODE_DURATION];

    public const UNIT_RESERVATIONS = 'reservations';
    public const UNIT_PERSONS = 'persons';
    public const UNITS = [self::UNIT_RESERVATIONS, self::UNIT_PERSONS];

    public const FIELD_REQUIRED = 'required';
    public const FIELD_OPTIONAL = 'optional';
    public const FIELD_HIDDEN = 'hidden';
    public const FIELD_STATES = [self::FIELD_REQUIRED, self::FIELD_OPTIONAL, self::FIELD_HIDDEN];

    /** @description A slug: lower-case letters, digits and single dashes (never a link token). */
    public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /** @description A link token: 32 lower-case hex characters. */
    public const TOKEN_PATTERN = '/^[0-9a-f]{32}$/';

    protected $table = 'booking_events';

    protected $fillable = [
        'name', 'description', 'location', 'slug', 'visibility', 'status', 'pause_message', 'mode',
        'capacity', 'capacity_unit', 'max_persons', 'slot_step_minutes', 'durations',
        'min_notice_minutes', 'max_days_ahead', 'allow_client_cancel', 'cancel_notice_minutes',
        'name_i18n', 'description_i18n', 'location_i18n', 'pause_message_i18n', 'confirmation_note_i18n',
        'max_active_per_email', 'max_active_per_ip', 'field_phone', 'field_note', 'note_health_warning', 'confirmation_note',
    ];

    protected $hidden = ['link_token'];

    /**
     * @description Defaults of a new event: private (only with the link - decision 2026-12-04, a
     *   new event is not in the public list before it is set up and published), active.
     */
    protected $attributes = [
        'visibility' => self::VISIBILITY_LINK, 'status' => self::STATUS_ACTIVE, 'mode' => self::MODE_SLOTS,
        'capacity' => 1, 'capacity_unit' => self::UNIT_RESERVATIONS, 'min_notice_minutes' => 60,
        'max_days_ahead' => 60, 'allow_client_cancel' => true, 'cancel_notice_minutes' => 1440,
        'max_active_per_email' => 2, 'max_active_per_ip' => 0, 'field_phone' => self::FIELD_OPTIONAL, 'field_note' => self::FIELD_OPTIONAL,
        'note_health_warning' => false,
    ];

    protected $casts = [
        'capacity'              => 'integer',
        'max_persons'           => 'integer',
        'slot_step_minutes'     => 'integer',
        'durations'             => 'array',
        'min_notice_minutes'    => 'integer',
        'max_days_ahead'        => 'integer',
        'allow_client_cancel'   => 'boolean',
        'cancel_notice_minutes' => 'integer',
        'max_active_per_email'  => 'integer',
        'max_active_per_ip'     => 'integer',
        'name_i18n'              => 'array',
        'description_i18n'       => 'array',
        'location_i18n'          => 'array',
        'pause_message_i18n'     => 'array',
        'confirmation_note_i18n' => 'array',
        'note_health_warning'   => 'boolean',
    ];

    /**
     * @description Texts for the visitors per language: former (Czech) column => [column per
     *   language, longest text, kept line breaks].
     */
    public const TEXTS = [
        'name'              => ['name_i18n', 160, false],
        'description'       => ['description_i18n', 5000, true],
        'location'          => ['location_i18n', 255, false],
        'pause_message'     => ['pause_message_i18n', 500, true],
        'confirmation_note' => ['confirmation_note_i18n', 2000, true],
    ];

    /** @description The Czech copies are not in the history (their `*_i18n` columns are). */
    public const HISTORY_SKIPPED = ['name', 'description', 'location', 'pause_message', 'confirmation_note'];

    /**
     * @description Sets a new link token before the first save; keeps the Czech copies and the
     *   texts per language together; a saved / deleted event tells the open lists (BookingSignals).
     * @return void
     */
    protected static function booted(): void
    {
        static::creating(function (self $event): void {
            if (empty($event->link_token)) {
                $event->link_token = self::newToken();
            }
        });
        static::saving(function (self $event): void {
            $event->syncTexts();
        });
        // instant updates of the lists of the administration (one signal per request)
        static::saved(fn () => BookingSignals::eventsChanged());
        static::deleted(fn () => BookingSignals::eventsChanged());
    }

    /**
     * @description The Czech copy follows the Czech text per language (or the texts per language
     *   take the Czech copy written directly).
     * @return void
     */
    private function syncTexts(): void
    {
        $primary = BookingLanguage::PRIMARY;
        foreach (self::TEXTS as $column => [$i18nColumn]) {
            $texts = is_array($this->{$i18nColumn}) ? $this->{$i18nColumn} : [];
            if ($this->isDirty($i18nColumn) || (!$this->isDirty($column) && $texts !== [])) {
                $czech = $texts[$primary] ?? null;
                $this->{$column} = is_string($czech) && $czech !== '' ? $czech : ($column === 'name' ? (string) $this->{$column} : null);
                continue;
            }
            $value = is_string($this->{$column}) ? trim($this->{$column}) : '';
            if ($value === '') {
                unset($texts[$primary]);
            } else {
                $texts[$primary] = $value;
            }
            $this->{$i18nColumn} = $texts === [] ? null : $texts;
        }
    }

    /**
     * @description A text for the visitors in a language: the text of the language, otherwise the
     *   Czech one (a language is switched on only with every text - LanguageCompleteness).
     * @param string $column Former column (key of TEXTS), e.g. 'name'.
     * @param string $lang Language code.
     * @return string|null
     */
    public function text(string $column, string $lang): ?string
    {
        $texts = $this->{self::TEXTS[$column][0]};
        foreach ([$lang, BookingLanguage::PRIMARY] as $code) {
            $text = is_array($texts) ? ($texts[$code] ?? null) : null;
            if (is_string($text) && trim($text) !== '') {
                return $text;
            }
        }
        $czech = $this->{$column};

        return is_string($czech) && trim($czech) !== '' ? $czech : null;
    }

    /**
     * @description A new random link token not used by another event.
     * @return string 32 lower-case hex characters.
     */
    public static function newToken(): string
    {
        do {
            $token = bin2hex(random_bytes(16));
        } while (self::query()->where('link_token', $token)->exists());

        return $token;
    }

    /**
     * @description Weekly rules (slots / opening hours) ordered by the day and the start.
     * @return HasMany<BookingRule, $this>
     */
    public function rules(): HasMany
    {
        return $this->hasMany(BookingRule::class, 'event_id')->orderBy('weekday')->orderBy('start_time');
    }

    /**
     * @description Exceptions on dates ordered by the date.
     * @return HasMany<BookingException, $this>
     */
    public function exceptions(): HasMany
    {
        return $this->hasMany(BookingException::class, 'event_id')->orderBy('date');
    }

    /**
     * @description Reservations of the event.
     * @return HasMany<BookingReservation, $this>
     */
    public function reservations(): HasMany
    {
        return $this->hasMany(BookingReservation::class, 'event_id');
    }

    /**
     * @description Whether the event is shown at its public address and in the list.
     * @return bool
     */
    public function isPublic(): bool
    {
        return $this->visibility === self::VISIBILITY_PUBLIC;
    }

    /**
     * @description How many places one reservation of this event takes (1, or its persons).
     * @param int $persons Persons of the reservation.
     * @return int
     */
    public function unitsOf(int $persons): int
    {
        return $this->capacity_unit === self::UNIT_PERSONS ? max(1, $persons) : 1;
    }

    /**
     * @description The offered lengths of stay (mode duration): positive whole minutes, sorted,
     *   without repetition.
     * @return array<int, int>
     */
    public function durationOptions(): array
    {
        $values = array_values(array_unique(array_filter(array_map('intval', (array) ($this->durations ?? [])), fn (int $m) => $m > 0)));
        sort($values);

        return $values;
    }
}
