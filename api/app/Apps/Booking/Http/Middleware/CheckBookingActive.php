<?php
/**
 * @file CheckBookingActive.php
 * @path app/Apps/Booking/Http/Middleware/CheckBookingActive.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Middleware `booking.active` of the public API of the reservations: while the public
 *   part is in maintenance (BookingSetting::is_booking_active = false) every request ends with 503
 *   and the maintenance message - the public pages then open the maintenance page. The global
 *   pause is NOT checked here: the pages work and only taking a reservation is refused.
 * @dependencies BookingSetting (cached 5 minutes, forgotten on every change).
 */

namespace App\Apps\Booking\Http\Middleware;

use App\Apps\Booking\Models\BookingSetting;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class CheckBookingActive
{
    /** @description Message of the 503 when the administration wrote none. */
    public const DEFAULT_MESSAGE = 'We apologize, the reservations are currently undergoing maintenance.';

    /**
     * @description Lets the request through only while the public part is on.
     * @param Request $request
     * @param Closure $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $settings = Cache::remember(BookingSetting::ACTIVE_CACHE_KEY, 300, fn () => BookingSetting::current());

        if (!$settings->is_booking_active) {
            return response()->json(['message' => $settings->maintenance_message ?: self::DEFAULT_MESSAGE, 'error_code' => 'BOOKING_MAINTENANCE'], 503);
        }

        return $next($request);
    }
}
