<?php
/**
 * @file BookingMaintenanceController.php
 * @path app/Apps/Booking/Http/Controllers/BookingMaintenanceController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The maintenance switch of the public reservation pages: the public status (asked by
 *   the public pages and their maintenance page; also the global pause, so a page knows it at
 *   once), and the switch of the administration (dashboard, core Applications page) - only with
 *   the own password, every change and every wrong password in the log.
 * @dependencies BookingSetting, PasswordGuard, LogsActivity, BookingLog.
 */

namespace App\Apps\Booking\Http\Controllers;

use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingSetting;
use App\Apps\Booking\Support\BookingLanguage;
use App\Http\Controllers\Controller;
use App\Support\Auth\PasswordGuard;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class BookingMaintenanceController extends Controller
{
    use LogsActivity;

    /** @description Text of the pause when the administration wrote none. */
    public const DEFAULT_PAUSE_MESSAGE = 'We are not taking reservations at the moment.';

    /**
     * @description Public state: maintenance (with its message) and the global pause (with its
     *   message in the language of the page). Always answers - the maintenance page asks it.
     * @param Request $request lang (language of the page)
     * @return JsonResponse
     */
    public function publicStatus(Request $request): JsonResponse
    {
        $settings = Cache::remember(BookingSetting::ACTIVE_CACHE_KEY, 300, fn () => BookingSetting::current());

        return $this->respond([
            'is_booking_active'   => (bool) $settings->is_booking_active,
            // null = no own text: the public pages show the default text of their language (the
            // message of the maintenance switch is one text, like the other applications - B11)
            'maintenance_message' => $settings->is_booking_active ? null : ($settings->maintenance_message ?: null),
            'is_accepting'        => (bool) $settings->is_accepting,
            'pause_message'       => $settings->is_accepting ? null : $settings->pauseText(BookingLanguage::of($request->query('lang'))),
            // the copyright line of the footer (switched on the page Texty rezervací)
            'show_footer_copyright' => $settings->show_footer_copyright !== false,
        ]);
    }

    /**
     * @description The switch for the administration.
     * @return JsonResponse
     */
    public function show(): JsonResponse
    {
        $settings = BookingSetting::current();

        return $this->respond([
            'is_booking_active'   => (bool) $settings->is_booking_active,
            'maintenance_message' => $settings->maintenance_message,
        ]);
    }

    /**
     * @description Switches the public part on / off and / or sets the message - with the own
     *   password (PasswordGuard: 5 wrong ones lock it for 15 minutes, each one a security event).
     * @param Request $request confirm_password, is_booking_active?, maintenance_message?
     * @return JsonResponse 200 with the state, 403 wrong password, 429 locked.
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'confirm_password'    => 'required|string',
            'is_booking_active'   => 'sometimes|boolean',
            'maintenance_message' => 'sometimes|nullable|string|max:500',
        ]);
        $auth = $request->user();

        if ($locked = PasswordGuard::lockout($auth)) {
            return $locked;
        }
        if (!PasswordGuard::verify($request, $auth, $validated['confirm_password'], 'booking-maintenance')) {
            $this->logAction($request, BookingLog::class, 'unauthorized_maintenance_toggle_attempt', 'BookingSetting',
                "⚠️ UNAUTHORIZED attempt to toggle the maintenance of the reservations by {$auth->user_email}. Incorrect password provided.",
                null, 'BookingSetting');

            return response()->json(['message' => 'Invalid confirmation password.'], 403);
        }

        $settings = BookingSetting::current();
        $settings->fill(array_intersect_key($validated, array_flip(['is_booking_active', 'maintenance_message'])));
        $settings->save();
        Cache::forget(BookingSetting::ACTIVE_CACHE_KEY);

        if (array_key_exists('is_booking_active', $validated)) {
            $statusText = $validated['is_booking_active'] ? 'ENABLED (Operational)' : 'DISABLED (Maintenance)';
            $this->logAction($request, BookingLog::class, 'maintenance_status_changed', 'BookingSetting',
                "User {$auth->user_email} changed the status of the public reservations - {$statusText}.",
                $settings->id, 'BookingSetting');
        }

        return $this->respond([
            'is_booking_active'   => (bool) $settings->is_booking_active,
            'maintenance_message' => $settings->maintenance_message,
        ]);
    }
}
