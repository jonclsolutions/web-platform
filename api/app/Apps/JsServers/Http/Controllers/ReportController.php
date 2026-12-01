<?php
/**
 * @file ReportController.php
 * @path app/Apps/JsServers/Http/Controllers/ReportController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Endpoint receiving the reports of the servers (`POST /api/js-servers/report`) - no
 *   sign-in: a server proves itself by the HMAC signature of its own key (ReportReceiver checks
 *   everything). Answers: 202 accepted; 401 refused (any problem of the headers, the time, the id
 *   or the signature - the same answer); 409 the same report again; 413 too large; 422 the body
 *   breaks the format; 429 too many (per address by the route, per server here - only the
 *   accepted reports of a server count, so a forged report naming its id cannot use up its limit).
 * @note A body announced (Content-Length) over 64 KB is refused before it is read.
 * @note Exists only on the central installation (the application switched on). The answers carry
 *   nothing of the server or of the reason (the server log has it).
 * @dependencies ReportReceiver, RateLimiter
 */

namespace App\Apps\JsServers\Http\Controllers;

use App\Apps\JsServers\Support\ReportReceiver;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class ReportController extends Controller
{
    /** @description Most reports of one server per minute (a server sends one per run - about every 10 minutes). */
    public const PER_SERVER_PER_MINUTE = 20;

    /** @description HTTP status of each result of ReportReceiver::receive(). */
    private const STATUS = [
        ReportReceiver::ACCEPTED  => 202,
        ReportReceiver::TOO_LARGE => 413,
        ReportReceiver::REFUSED   => 401,
        ReportReceiver::INVALID   => 422,
        ReportReceiver::REPLAYED  => 409,
    ];

    /**
     * @description Receives one report (see the class description).
     * @param Request $request The signed report.
     * @param ReportReceiver $receiver Checks and stores it.
     * @return JsonResponse
     */
    public function store(Request $request, ReportReceiver $receiver): JsonResponse
    {
        // a body announced over the limit is refused before it is read
        if ((int) $request->header('Content-Length', '0') > ReportReceiver::MAX_BYTES) {
            [$result] = $receiver->refuseTooLarge((string) $request->ip());

            return response()->json(['message' => 'Report refused.'], self::STATUS[$result]);
        }

        // only accepted (validly signed) reports count - a forged report naming the id of a server
        // can never use up its limit and silence it (the route limits every address)
        $id = (string) $request->header('X-Report-Id', '');
        $limiter = 'js-servers-report:' . $id;
        $named = (bool) preg_match('/^srv_[0-9a-f]{24}$/', $id);
        if ($named && RateLimiter::tooManyAttempts($limiter, self::PER_SERVER_PER_MINUTE)) {
            return response()->json(['message' => 'Too many reports.'], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($limiter));
        }

        [$result] = $receiver->receive($request->getContent(), [
            'id'        => $id,
            'timestamp' => $request->header('X-Report-Timestamp'),
            'nonce'     => $request->header('X-Report-Nonce'),
            'signature' => $request->header('X-Report-Signature'),
        ], (string) $request->ip());
        if ($result === ReportReceiver::ACCEPTED) {
            RateLimiter::hit($limiter, 60);
        }

        return $result === ReportReceiver::ACCEPTED
            ? response()->json(['data' => ['accepted' => true]], 202)
            : response()->json(['message' => 'Report refused.'], self::STATUS[$result]);
    }
}
