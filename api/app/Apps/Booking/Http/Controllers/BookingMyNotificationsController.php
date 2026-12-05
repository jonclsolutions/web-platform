<?php
/**
 * @file BookingMyNotificationsController.php
 * @path app/Apps/Booking/Http/Controllers/BookingMyNotificationsController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The own choice of the e-mails about new reservations (zadání R7) - the envelope on
 *   the page Rezervace: every account switches them for itself only (there is no account id),
 *   off by default. Whether the e-mails really come decides BookingRecipients (active account,
 *   permission, e-mail policy) - the answer says it (`delivered`).
 * @note A change is written to the log of the application.
 * @dependencies BookingRecipients, BookingLog, LogsActivity
 */

namespace App\Apps\Booking\Http\Controllers;

use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Support\BookingRecipients;
use App\Http\Controllers\Controller;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BookingMyNotificationsController extends Controller
{
    use LogsActivity;

    /** @description Module of the log rows. */
    public const LOG_MODULE = 'BookingNotifications';

    /**
     * @description The own choice.
     * @param Request $request Signed-in account.
     * @return JsonResponse { data: { email: bool, delivered: bool } }
     */
    public function show(Request $request): JsonResponse
    {
        return $this->answer((int) $request->user()->id);
    }

    /**
     * @description Switches the e-mails on / off for the signed-in account only.
     * @param Request $request { email: boolean }
     * @return JsonResponse The same as show() | 422
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate(['email' => ['required', 'boolean']]);
        $id = (int) $request->user()->id;
        $on = (bool) $validated['email'];

        if (BookingRecipients::set($id, $on)) {
            $this->logAction($request, BookingLog::class, $on ? 'notifications_on' : 'notifications_off', self::LOG_MODULE,
                $on ? 'E-mails of new reservations switched on' : 'E-mails of new reservations switched off', $id, 'User');
        }

        return $this->answer($id);
    }

    /**
     * @description The answer of both endpoints: the choice and whether the account gets the
     *   e-mails now (e.g. not with an e-mail the e-mail policy refuses).
     * @param int $id Id of the signed-in account.
     * @return JsonResponse
     */
    private function answer(int $id): JsonResponse
    {
        $on = BookingRecipients::isOn($id);

        return response()->json(['data' => [
            'email'     => $on,
            'delivered' => $on && BookingRecipients::recipients()->contains('id', $id),
        ]]);
    }
}
