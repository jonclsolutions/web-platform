<?php
/**
 * @file PasswordConfirmationController.php
 * @path app/Http/Controllers/Api/Auth/PasswordConfirmationController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description POST /api/confirm-password - the signed-in user confirms its password for ONE
 *   sensitive operation (scope), see App\Traits\RequiresPasswordConfirmation. A wrong password
 *   is a security event (a stolen session trying to escalate); after PasswordGuard::MAX_FAILURES
 *   wrong passwords the account may not try again for PasswordGuard::FAILURE_DECAY_SECONDS (429) -
 *   guessing is not possible, while a legitimate sysadmin doing several operations in a row is not
 *   slowed down. The counter is shared with every other own-password check (PasswordGuard).
 * @dependencies
 * - RequiresPasswordConfirmation (storing the confirmation), PasswordGuard, CoreLog.
 */

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\Core\CoreLog;
use App\Support\Auth\PasswordGuard;
use App\Traits\LogsActivity;
use App\Traits\RequiresPasswordConfirmation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PasswordConfirmationController extends Controller
{
    use LogsActivity;
    use RequiresPasswordConfirmation;

    /**
     * @description Checks the password and stores a single-use confirmation for the scope.
     * @param Request $request {password, scope} of the signed-in user.
     * @return JsonResponse 204 confirmed; 403 PASSWORD_INCORRECT; 422 invalid input; 429 locked.
     */
    public function confirm(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string', 'max:255'],
            'scope'    => ['required', 'string', 'max:64', 'regex:' . self::CONFIRMATION_SCOPE_PATTERN],
        ]);

        $user = $request->user();

        if ($locked = PasswordGuard::lockout($user)) {
            return $locked;
        }

        if (!PasswordGuard::verify($request, $user, $validated['password'], $validated['scope'])) {
            $this->logAction($request, CoreLog::class, 'password_confirmation_failed', 'Auth', "Wrong password when confirming '{$validated['scope']}': {$user->user_email}", $user->id, 'User');

            return response()->json(['message' => 'The password is incorrect.', 'error_code' => 'PASSWORD_INCORRECT'], 403);
        }

        $this->grantPasswordConfirmation($request, $validated['scope']);
        $this->logAction($request, CoreLog::class, 'password_confirmed', 'Auth', "Password confirmed for '{$validated['scope']}': {$user->user_email}", $user->id, 'User');

        return response()->json(null, 204);
    }
}
