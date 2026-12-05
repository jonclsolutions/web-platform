<?php
/**
 * @file ReservationBooker.php
 * @path app/Apps/Booking/Support/ReservationBooker.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Saving a new reservation - the one place where a time is taken, for the public form
 *   and the administration alike:
 *   1. a transaction locks the row of the event (SELECT … FOR UPDATE) - two reservations of one
 *      event never pass the check at the same time, so the last place is never given twice;
 *   2. the limits of future reservations per e-mail address and (optional, off by default) per
 *      IP address - public form only; the keyed hash of the IP is stored only while the event
 *      has the IP limit on;
 *   3. Availability::check() of the time with the fresh reservations (offered, window, capacity -
 *      the administration may ignore the window and, after a warning, the capacity);
 *   4. the reservation with a new cancel link token (only its hash is stored).
 * @note SQLite (tests) has no row locks - the transaction there is a whole database lock anyway.
 * @dependencies BookingEvent, BookingReservation, Availability.
 */

namespace App\Apps\Booking\Support;

use App\Apps\Booking\Models\BookingEvent;
use App\Apps\Booking\Models\BookingReservation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class ReservationBooker
{
    /** @description Refusals (error codes of the API). */
    public const SLOT_TAKEN = 'SLOT_TAKEN';
    public const SLOT_INVALID = 'SLOT_INVALID';
    public const EMAIL_LIMIT = 'EMAIL_LIMIT';
    public const IP_LIMIT = 'IP_LIMIT';

    /**
     * @description Books one time.
     * @param BookingEvent $event The event.
     * @param Carbon $startsAt Start.
     * @param int|null $duration Length of stay (mode duration).
     * @param array<string, mixed> $attributes Contact and the rest of the reservation (name, email,
     *   phone, note, persons, source, consent_at, privacy_policy_version_id, admin_note).
     * @param bool $byAdmin The administration: no limit per e-mail, the window ignored.
     * @param bool $overCapacity The administration confirmed a time over the capacity.
     * @param string|null $ipHash Keyed hash of the IP of a public reservation (only while the event
     *   limits the reservations per IP - BookingReservation::ipHash()); stored with it.
     * @return array{reservation: BookingReservation|null, token: string|null, error: string|null, available: int}
     */
    public static function book(BookingEvent $event, Carbon $startsAt, ?int $duration, array $attributes, bool $byAdmin = false, bool $overCapacity = false, ?string $ipHash = null): array
    {
        return DB::transaction(function () use ($event, $startsAt, $duration, $attributes, $byAdmin, $overCapacity, $ipHash) {
            $locked = BookingEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $persons = max(1, (int) ($attributes['persons'] ?? 1));

            if (!$byAdmin && $locked->max_active_per_email > 0) {
                $active = BookingReservation::query()
                    ->where('event_id', $locked->id)
                    ->where('email', $attributes['email'])
                    ->takingPlace()
                    ->where('ends_at', '>', Carbon::now())
                    ->count();
                if ($active >= $locked->max_active_per_email) {
                    return ['reservation' => null, 'token' => null, 'error' => self::EMAIL_LIMIT, 'available' => 0];
                }
            }
            // the optional limit per IP: the future reservations of this event from the same address
            if (!$byAdmin && $locked->max_active_per_ip > 0 && $ipHash !== null) {
                $active = BookingReservation::query()
                    ->where('event_id', $locked->id)
                    ->where('ip_hash', $ipHash)
                    ->takingPlace()
                    ->where('ends_at', '>', Carbon::now())
                    ->count();
                if ($active >= $locked->max_active_per_ip) {
                    return ['reservation' => null, 'token' => null, 'error' => self::IP_LIMIT, 'available' => 0];
                }
            }

            $check = (new Availability($locked))->check($startsAt, $duration, $persons, $byAdmin, $byAdmin && $overCapacity);
            if (!$check['ok']) {
                return [
                    'reservation' => null, 'token' => null, 'available' => $check['available'],
                    'error' => $check['reason'] === Availability::FULL ? self::SLOT_TAKEN : self::SLOT_INVALID,
                ];
            }

            $reservation = new BookingReservation(array_merge($attributes, [
                'event_id'  => $locked->id,
                'starts_at' => $startsAt->copy()->utc(),
                'ends_at'   => $check['ends_at'],
                'persons'   => $locked->capacity_unit === BookingEvent::UNIT_PERSONS ? $persons : 1,
                'status'    => BookingReservation::STATUS_CONFIRMED,
            ]));
            if (!$byAdmin && $locked->max_active_per_ip > 0 && $ipHash !== null) {
                $reservation->ip_hash = $ipHash;
            }
            $token = $reservation->issueCancelToken();
            $reservation->save();
            $reservation->setRelation('event', $locked);

            return ['reservation' => $reservation, 'token' => $token, 'error' => null, 'available' => $check['available']];
        });
    }
}
