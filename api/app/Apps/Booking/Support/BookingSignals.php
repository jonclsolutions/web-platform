<?php
/**
 * @file BookingSignals.php
 * @path app/Apps/Booking/Support/BookingSignals.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Instant updates of JS Rezervace (Realtime, BookingApp::realtimeSignals()) - sent
 *   from the models, so every change counts whoever made it (a visitor, an admin, the retention):
 *   - booking.reservations.changed {}: a reservation was made, changed, cancelled or anonymised -
 *     the open lists of the reservations, the events (their numbers) and the dashboard load again;
 *   - booking.events.changed {}: an event was saved or deleted - the list of the events loads again.
 *   One signal of a type per request (bulk cancelling of 200 reservations = one signal).
 * @note Only the type travels, never data or ids: the pages load what their permissions allow.
 *   The audience is everybody with the tab of the application (AdminAudience::app) - the signal
 *   says nothing but "something changed".
 * @dependencies Realtime, AdminAudience
 */

namespace App\Apps\Booking\Support;

use App\Support\Realtime\AdminAudience;
use App\Support\Realtime\Realtime;

final class BookingSignals
{
    /** @description Reservations changed. */
    public const RESERVATIONS = 'booking.reservations.changed';

    /** @description Events changed. */
    public const EVENTS = 'booking.events.changed';

    /** @description Types of the application (BookingApp::realtimeSignals()). */
    public const TYPES = [self::RESERVATIONS, self::EVENTS];

    /**
     * @description A reservation changed (one signal per request).
     * @return void
     */
    public static function reservationsChanged(): void
    {
        Realtime::signalDeferred(self::RESERVATIONS, self::RESERVATIONS, [], fn () => AdminAudience::app('booking'));
    }

    /**
     * @description An event changed (one signal per request).
     * @return void
     */
    public static function eventsChanged(): void
    {
        Realtime::signalDeferred(self::EVENTS, self::EVENTS, [], fn () => AdminAudience::app('booking'));
    }
}
