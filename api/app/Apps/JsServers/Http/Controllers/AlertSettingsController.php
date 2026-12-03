<?php
/**
 * @file AlertSettingsController.php
 * @path app/Apps/JsServers/Http/Controllers/AlertSettingsController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The page Nastavení of JS Servery (sysadmin only, middleware `sysadmin` of the
 *   routes): the own choice of the e-mails of JS Servery (ServerAlerts) and how their delivery
 *   goes - how many accounts get them, how many e-mails wait for the next run, when the last run
 *   was and the rules (silent after, how often, cooldown).
 * @note Every account switches the e-mails for itself only (there is no account id); a change is
 *   written to the log of the application.
 * @dependencies ServerAlerts, JsServersRecipient, JsServersLog, LogsActivity
 */

namespace App\Apps\JsServers\Http\Controllers;

use App\Apps\JsServers\Models\JsServersLog;
use App\Apps\JsServers\Models\JsServersRecipient;
use App\Apps\JsServers\Support\ServerAlerts;
use App\Http\Controllers\Controller;
use App\Support\Time\AppTime;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AlertSettingsController extends Controller
{
    use LogsActivity;

    /** @description Module of the log rows. */
    public const LOG_MODULE = 'JsServersAlerts';

    /**
     * @description The own choice and the state of the delivery.
     * @param Request $request Signed-in sysadmin.
     * @return JsonResponse { data: { email, recipients, pending, last_run_at, silent_after_minutes, interval_minutes, cooldown_minutes } }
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
        $email = (bool) $validated['email'];
        $current = JsServersRecipient::query()->where('user_id', $id)->exists();

        if ($current !== $email) {
            if ($email) {
                JsServersRecipient::query()->firstOrCreate(['user_id' => $id]);
            } else {
                JsServersRecipient::query()->where('user_id', $id)->delete();
            }
            $this->logAction($request, JsServersLog::class, $email ? 'alerts_on' : 'alerts_off', self::LOG_MODULE,
                $email ? 'E-mails of JS Servery switched on' : 'E-mails of JS Servery switched off', $id, 'User');
        }

        return $this->answer($id);
    }

    /**
     * @description The answer of both endpoints.
     * @param int $id Id of the signed-in account.
     * @return JsonResponse
     */
    private function answer(int $id): JsonResponse
    {
        return response()->json(['data' => [
            'email'                => JsServersRecipient::query()->where('user_id', $id)->exists(),
            'recipients'           => ServerAlerts::recipients()->count(),
            'pending'              => ServerAlerts::pending(),
            'last_run_at'          => AppTime::api(ServerAlerts::lastRun()),
            'silent_after_minutes' => (int) config('js-servers.silent_after_minutes', 30),
            'interval_minutes'     => ServerAlerts::INTERVAL_MINUTES,
            'cooldown_minutes'     => (int) config('js-servers.alert_cooldown_minutes', 60),
        ]]);
    }
}
