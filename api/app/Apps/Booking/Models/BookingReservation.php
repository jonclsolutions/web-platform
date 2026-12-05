<?php
/**
 * @file BookingReservation.php
 * @path app/Apps/Booking/Models/BookingReservation.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A reservation of JS Rezervace (booking_reservations): the event, the start and the
 *   end (UTC), the persons, the contact of the visitor, the state, where it came from, the hash of
 *   the cancel link token, the cancellation, the internal note of the administration and the
 *   proof of the privacy notice.
 * @note Every state except the two cancelled ones takes its places of the capacity
 *   (TAKES_PLACE) - an attended or a no-show reservation is in the past anyway.
 * @note The cancel link token is never stored - only its SHA-256 (`cancel_token_hash`, hidden).
 * @note Author of the record (issue #82): HasAuthorship; history: HasHistory.
 * @dependencies BookingEvent, BookingSignals (instant updates).
 */

namespace App\Apps\Booking\Models;

use App\Apps\Booking\Support\BookingSignals;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $event_id
 * @property \Illuminate\Support\Carbon $starts_at Start (UTC).
 * @property \Illuminate\Support\Carbon $ends_at End (UTC).
 * @property int $persons Persons of the reservation (1 unless the event counts persons).
 * @property string $name Name of the visitor.
 * @property string $email E-mail of the visitor (lower case).
 * @property string|null $phone Phone of the visitor.
 * @property string|null $note Note of the visitor.
 * @property string $status confirmed | attended | no_show | cancelled_client | cancelled_admin
 * @property string $source public | admin
 * @property string|null $cancel_token_hash SHA-256 of the cancel link token (hidden).
 * @property \Illuminate\Support\Carbon|null $cancelled_at When it was cancelled.
 * @property string|null $cancel_reason Reason of a cancellation by the administration.
 * @property string|null $admin_note Internal note of the administration (never public).
 * @property \Illuminate\Support\Carbon|null $consent_at When the visitor sent the form (privacy notice).
 * @property int|null $privacy_policy_version_id Version of the privacy notice shown then.
 * @property string $lang Language of the visitor (its e-mails, calendar file and cancel link).
 * @property string|null $ip_hash Keyed hash of the IP of a public reservation (only for the limit
 *   per IP of its event - hidden, not in the history, erased on the cancellation and once the
 *   reservation is over - BookingRetentionSource::cleanUp()).
 * @property \Illuminate\Support\Carbon|null $anonymized_at When the retention erased the personal
 *   data (name, e-mail, phone, notes, reason; the row stays for the numbers of the event).
 */
class BookingReservation extends Model
{
    use HasAuthorship, HasHistory;

    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_ATTENDED = 'attended';
    public const STATUS_NO_SHOW = 'no_show';
    public const STATUS_CANCELLED_CLIENT = 'cancelled_client';
    public const STATUS_CANCELLED_ADMIN = 'cancelled_admin';
    public const STATUSES = [
        self::STATUS_CONFIRMED, self::STATUS_ATTENDED, self::STATUS_NO_SHOW,
        self::STATUS_CANCELLED_CLIENT, self::STATUS_CANCELLED_ADMIN,
    ];

    /** @description States that take their places of the capacity. */
    public const TAKES_PLACE = [self::STATUS_CONFIRMED, self::STATUS_ATTENDED, self::STATUS_NO_SHOW];

    /**
     * @description Days after its end a confirmed reservation waits for its result (Dorazil /
     *   Nedorazil) in the view "K uzavření" and the calendar - older ones are history, never a
     *   permanent reminder.
     */
    public const UNRESOLVED_DAYS = 30;

    /** @description States of a cancelled reservation. */
    public const CANCELLED = [self::STATUS_CANCELLED_CLIENT, self::STATUS_CANCELLED_ADMIN];

    public const SOURCE_PUBLIC = 'public';
    public const SOURCE_ADMIN = 'admin';

    /**
     * @description Personal data of the visitor (and texts about him): never in the audit log
     *   (LOG_PRIVATE_KEYS of the controllers), never the name of the reservation elsewhere.
     */
    public const AUDIT_MASKED = ['name', 'email', 'phone', 'note', 'admin_note', 'cancel_reason'];

    /**
     * @description A time of the API: ISO 8601 with a zone ("2026-12-07T08:00:00.000000Z",
     *   "2026-12-07T09:00+01:00") - never a relative text ("tomorrow") or a time without a zone.
     */
    public const ISO_TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})$/';

    protected $table = 'booking_reservations';

    protected $fillable = [
        'event_id', 'starts_at', 'ends_at', 'persons', 'name', 'email', 'phone', 'note', 'lang', 'status',
        'source', 'cancelled_at', 'cancel_reason', 'admin_note', 'consent_at', 'privacy_policy_version_id',
    ];

    protected $hidden = ['cancel_token_hash', 'ip_hash'];

    protected $attributes = ['persons' => 1, 'lang' => 'cz', 'status' => self::STATUS_CONFIRMED, 'source' => self::SOURCE_PUBLIC];

    protected $casts = [
        'starts_at'                 => 'datetime',
        'ends_at'                   => 'datetime',
        'persons'                   => 'integer',
        'cancelled_at'              => 'datetime',
        'consent_at'                => 'datetime',
        'privacy_policy_version_id' => 'integer',
        'anonymized_at'             => 'datetime',
    ];

    /**
     * @description A saved / deleted reservation tells the open pages of the administration
     *   (BookingSignals - one signal per request, also for bulk cancelling).
     * @return void
     */
    protected static function booted(): void
    {
        static::saved(fn () => BookingSignals::reservationsChanged());
        static::deleted(fn () => BookingSignals::reservationsChanged());
    }

    /**
     * @description Whether the personal data were erased by the retention (BookingRetentionSource).
     * @return bool
     */
    public function isAnonymized(): bool
    {
        return $this->anonymized_at !== null;
    }

    /**
     * @description The event of the reservation.
     * @return BelongsTo<BookingEvent, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(BookingEvent::class, 'event_id');
    }

    /**
     * @description Reservations that take their places of the capacity (not cancelled).
     * @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeTakingPlace(Builder $query): Builder
    {
        return $query->whereIn('status', self::TAKES_PLACE);
    }

    /**
     * @description Reservations waiting for their result: still confirmed, ended in the last
     *   UNRESOLVED_DAYS days, not anonymised (the view "K uzavření" and the calendar reminder).
     * @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeUnresolved(Builder $query): Builder
    {
        $now = Carbon::now();

        return $query->where('status', self::STATUS_CONFIRMED)->whereNull('anonymized_at')
            ->where('ends_at', '<=', $now)->where('ends_at', '>', $now->copy()->subDays(self::UNRESOLVED_DAYS));
    }

    /**
     * @description Whether the reservation is cancelled.
     * @return bool
     */
    public function isCancelled(): bool
    {
        return in_array($this->status, self::CANCELLED, true);
    }

    /**
     * @description The keyed hash of an IP address (HMAC-SHA256 with the application key) - equal
     *   addresses give equal hashes, the address itself cannot be read back from it.
     * @param string $ip IP address of the request.
     * @return string 64 lower-case hex characters.
     */
    public static function ipHash(string $ip): string
    {
        return hash_hmac('sha256', $ip, (string) config('app.key'));
    }

    /**
     * @description A new cancel link token: sets its hash on the reservation and returns the token
     *   itself (shown only in the confirmation e-mail, never stored).
     * @return string 64 lower-case hex characters.
     */
    public function issueCancelToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $this->cancel_token_hash = hash('sha256', $token);

        return $token;
    }

    /**
     * @description Can the reservation still be cancelled: confirmed and not begun yet (a visit
     *   that took place is never "cancelled" afterwards - audit 2026-12-04 B5).
     * @return bool
     */
    public function isCancellable(): bool
    {
        return $this->status === self::STATUS_CONFIRMED && $this->starts_at->isFuture();
    }

    /**
     * @description The reservation of a cancel link token (by its hash).
     * @param string $token Token of the link.
     * @return self|null
     */
    public static function findByCancelToken(string $token): ?self
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
            return null;
        }

        return self::query()->where('cancel_token_hash', hash('sha256', $token))->first();
    }
}
