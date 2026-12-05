<?php
/**
 * @file BookingRecipients.php
 * @path app/Apps/Booking/Support/BookingRecipients.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mails to the administration about new reservations (zadání R7): only the accounts
 *   that switched them on themselves (booking_recipients - the envelope on the page Rezervace,
 *   off by default) get them, and only while they may still see the reservations: an active
 *   account (activated, not blocked) with an e-mail the e-mail policy allows and the permission
 *   of the reservations with the tab of the application (the sysadmin role sees everything).
 *   Only reservations of the public form are announced - a reservation made in the
 *   administration is known to its author. The number in the menu is there for everybody anyway.
 * @note A failed e-mail is reported and logged, it never refuses the reservation of the visitor.
 * @dependencies BookingRecipient, BookingNewReservationMail, CoreEmailAccessRule, User
 */

namespace App\Apps\Booking\Support;

use App\Apps\Booking\Mail\BookingNewReservationMail;
use App\Apps\Booking\Models\BookingRecipient;
use App\Apps\Booking\Models\BookingReservation;
use App\Models\Core\CoreEmailAccessRule;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

final class BookingRecipients
{
    /** @description Permission of the page of the reservations (the e-mail leads there). */
    public const PERMISSION = 'booking-reservations-view';

    /** @description Tab permission of the application. */
    private const TAB = 'view-booking';

    /** @description Name of the role that sees everything. */
    private const SYSADMIN_ROLE = 'sysadmin';

    /**
     * @description Whether an account switched the e-mails on.
     * @param int $userId Account.
     * @return bool
     */
    public static function isOn(int $userId): bool
    {
        return BookingRecipient::query()->where('user_id', $userId)->exists();
    }

    /**
     * @description Switches the e-mails of an account on / off.
     * @param int $userId Account.
     * @param bool $on On.
     * @return bool Whether the choice changed.
     */
    public static function set(int $userId, bool $on): bool
    {
        if (self::isOn($userId) === $on) {
            return false;
        }
        if ($on) {
            BookingRecipient::query()->firstOrCreate(['user_id' => $userId]);
        } else {
            BookingRecipient::query()->where('user_id', $userId)->delete();
        }

        return true;
    }

    /**
     * @description Accounts that get the e-mails now (see the header).
     * @return Collection<int, User>
     */
    public static function recipients(): Collection
    {
        $allowed = CoreEmailAccessRule::policyChecker();

        return User::query()
            ->with(['roles.permissions', 'explicitPermissions'])
            ->whereIn('id', BookingRecipient::query()->select('user_id'))
            ->where('is_blocked', false)
            ->whereNotNull('activated_at')
            ->whereNotNull('user_email')
            ->where('user_email', '!=', '')
            ->orderBy('id')
            ->get()
            ->filter(fn (User $user) => self::maySee($user) && $allowed((string) $user->user_email))
            ->values();
    }

    /**
     * @description Announces a new reservation of the public form to every recipient.
     * @param BookingReservation $reservation The new reservation (its event loaded).
     * @return int Number of queued e-mails.
     */
    public static function announce(BookingReservation $reservation): int
    {
        if ($reservation->source !== BookingReservation::SOURCE_PUBLIC) {
            return 0;
        }
        $queued = 0;
        foreach (self::recipients() as $user) {
            try {
                Mail::to((string) $user->user_email)->queue(new BookingNewReservationMail($reservation));
                $queued++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $queued;
    }

    /**
     * @description May the account open the page of the reservations?
     * @param User $user Account (roles and permissions loaded).
     * @return bool
     */
    private static function maySee(User $user): bool
    {
        if ($user->roles->contains('role_name', self::SYSADMIN_ROLE)) {
            return true;
        }
        $permissions = $user->permissions;

        return in_array(self::TAB, $permissions, true) && in_array(self::PERMISSION, $permissions, true);
    }
}
