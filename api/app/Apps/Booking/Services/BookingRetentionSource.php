<?php
/**
 * @file BookingRetentionSource.php
 * @path app/Apps/Booking/Services/BookingRetentionSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Retention of JS Rezervace (GDPR storage limitation, zadání R10), set in Core →
 *   Právní dokumenty (retention):
 *   - `booking_reservations` (default 365 days): a reservation whose END is older than the period
 *     is anonymised - its name, e-mail, phone, note, internal note, reason of a cancellation, the
 *     hash of the cancel link and of the IP are erased, `anonymized_at` is set; the row stays
 *     (event, time, persons, state, source) for the numbers of the event. Cancelled reservations
 *     the same way (by their time). Off (no period) = kept until deleted by hand.
 *   - its audit log (booking_logs) is deleted by the core `audit_logs` period.
 *   - clean-up every run: the IP hash of a reservation that is over (needed only for the limit
 *     per IP of future reservations).
 * @note The history of a reservation never holds the personal values (AUDIT_MASKED), so it
 *   needs no change. The open lists of the administration are told (BookingSignals).
 * @dependencies BookingReservation, BookingLog, BookingSignals
 */

namespace App\Apps\Booking\Services;

use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingReservation;
use App\Apps\Booking\Support\BookingSignals;
use App\Services\Retention\RetentionSource;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

final class BookingRetentionSource implements RetentionSource
{
    /** @description Data key of the reservations. */
    public const RESERVATIONS = 'booking_reservations';

    /** @description Default period of the reservations (days after the reservation ended). */
    public const DEFAULT_DAYS = 365;

    /** @description Name of the clean-up of the IP hashes (part of the purge result). */
    public const IP_HASHES = 'booking_ip_hashes';

    /** @description Personal values erased by the anonymisation (name and e-mail are required columns). */
    private const ERASED = [
        'name' => '', 'email' => '', 'phone' => null, 'note' => null, 'admin_note' => null, 'cancel_reason' => null,
        'cancel_token_hash' => null, 'ip_hash' => null,
    ];

    /** @description See RetentionSource::defaults(). */
    public function defaults(): array
    {
        return [self::RESERVATIONS => self::DEFAULT_DAYS];
    }

    /**
     * @description See RetentionSource::purge() - anonymises the reservations that ended before
     *   the cut-off (one UPDATE, the open lists told once).
     * @param string $key booking_reservations.
     * @param Carbon $cutoff Reservations ended before this moment.
     * @return int Number of anonymised reservations.
     */
    public function purge(string $key, Carbon $cutoff): int
    {
        if ($key !== self::RESERVATIONS) {
            throw new InvalidArgumentException("Unknown booking retention key: {$key}");
        }
        $count = BookingReservation::query()
            ->whereNull('anonymized_at')
            ->where('ends_at', '<', $cutoff)
            ->update([...self::ERASED, 'anonymized_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        if ($count > 0) {
            BookingSignals::reservationsChanged();
        }

        return $count;
    }

    /** @description See RetentionSource::auditLogModels(). */
    public function auditLogModels(): array
    {
        return [BookingLog::class];
    }

    /**
     * @description See RetentionSource::cleanUp() - the IP hashes of the reservations that are over.
     * @return array<string, int>
     */
    public function cleanUp(): array
    {
        return [
            self::IP_HASHES => BookingReservation::query()->whereNotNull('ip_hash')->where('ends_at', '<', Carbon::now())
                ->update(['ip_hash' => null]),
        ];
    }
}
