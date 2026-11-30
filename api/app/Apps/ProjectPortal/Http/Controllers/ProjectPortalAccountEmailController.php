<?php
/**
 * @file ProjectPortalAccountEmailController.php
 * @path app/Apps/ProjectPortal/Http/Controllers/ProjectPortalAccountEmailController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Confirmation of a new e-mail address of a client account (audit of the public part
 *   2026-11, VP-09) - the change itself starts in "My account" (ProjectPublicController::
 *   updateAccount()), the address in use changes only here:
 *   - confirm(): the 6-digit code typed in "My account" (signed-in session);
 *   - confirmLink(): the link of the e-mail - works without a session (the e-mail may be opened on
 *     another device), the link itself proves the address;
 *   - resend() / cancel(): a new code for the waiting address / the change dropped.
 *   Every confirmation is logged without any address; the previous address gets a notice.
 * @security The link of this e-mail never signs in (ProjectLoginCode::SIGN_IN_PURPOSES); a code
 *   allows MAX_ATTEMPTS wrong tries; routes are throttled (routes.php).
 * @dependencies ProjectAccountEmail, ProjectLoginCode, CheckProjectSession, StartsPortalSession
 */

namespace App\Apps\ProjectPortal\Http\Controllers;

use App\Apps\ProjectPortal\Http\Controllers\Concerns\StartsPortalSession;
use App\Apps\ProjectPortal\Http\Resources\ProjectPublicResource;
use App\Apps\ProjectPortal\Models\Project;
use App\Apps\ProjectPortal\Models\ProjectAccount;
use App\Apps\ProjectPortal\Models\ProjectLoginCode;
use App\Apps\ProjectPortal\Models\ProjectPortalLog;
use App\Apps\ProjectPortal\Services\ProjectAccountEmail;
use App\Http\Controllers\Controller;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProjectPortalAccountEmailController extends Controller
{
    use LogsActivity;
    use StartsPortalSession;

    /** @description Request keys never written to the log (the code / link). */
    private const SECRET_KEYS = ['code', 'link'];

    /**
     * @param ProjectAccountEmail $accountEmail The change of the address.
     */
    public function __construct(private readonly ProjectAccountEmail $accountEmail) {}

    /**
     * @description Confirms the waiting address with the code from the e-mail.
     * @param Request $request {code}
     * @return JsonResponse The project with the account | 422 NO_PENDING_EMAIL | EMAIL_CODE_INVALID
     */
    public function confirm(Request $request): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:20']]);
        /** @var Project $project */
        $project = $request->attributes->get('current_project');
        /** @var ProjectAccount $account */
        $account = $request->attributes->get('current_project_account');

        if (empty($account->pending_email)) {
            return $this->noPendingEmail();
        }
        $code = ProjectLoginCode::matchCode($account, $validated['code'], ProjectLoginCode::PURPOSE_EMAIL);
        if ($code === null) {
            return response()->json([
                'message'    => 'The code is invalid or has expired.',
                'error_code' => 'EMAIL_CODE_INVALID',
                'errors'     => ['code' => ['The code is invalid or has expired.']],
            ], 422);
        }

        $this->accountEmail->confirm($project, $account, $code);
        $this->logConfirmed($request, $project, $account, 'code');

        return $this->respond(new ProjectPublicResource($project->load('checkpoints')));
    }

    /**
     * @description Confirms the waiting address with the link of the e-mail (no session needed).
     * @param Request $request {link}
     * @param string $token Access token of the project.
     * @return JsonResponse {email_confirmed: true} | 404 project | 410 EMAIL_LINK_INVALID
     */
    public function confirmLink(Request $request, string $token): JsonResponse
    {
        $validated = $request->validate(['link' => ['required', 'string', 'max:128']]);
        $project = $this->portalProject($request, $token);
        if (!$project) {
            return $this->projectUnavailable();
        }

        $code = ProjectLoginCode::findValidLink($project->id, $validated['link'], [ProjectLoginCode::PURPOSE_EMAIL]);
        $account = $code?->account;
        if ($code === null || $account === null || empty($account->pending_email)) {
            return response()->json([
                'message'    => 'The link is invalid, was already used or has expired.',
                'error_code' => 'EMAIL_LINK_INVALID',
            ], 410);
        }

        $this->accountEmail->confirm($project, $account, $code);
        $this->logConfirmed($request, $project, $account, 'link');

        return $this->respond(['email_confirmed' => true]);
    }

    /**
     * @description Sends a new code + link to the waiting address.
     * @param Request $request
     * @return JsonResponse 202 | 422 NO_PENDING_EMAIL | 429 EMAIL_CHANGE_LIMIT | 503 EMAIL_SEND_FAILED
     */
    public function resend(Request $request): JsonResponse
    {
        $project = $request->attributes->get('current_project');
        /** @var ProjectAccount $account */
        $account = $request->attributes->get('current_project_account');
        if (empty($account->pending_email)) {
            return $this->noPendingEmail();
        }

        $error = $this->accountEmail->request($project, $account, (string) $account->pending_email, $request->ip());
        if ($error !== null) {
            return response()->json([
                'message'    => $error === ProjectAccountEmail::LIMIT ? 'Too many e-mail changes. Please try again later.' : 'The confirmation e-mail could not be sent.',
                'error_code' => $error,
            ], $error === ProjectAccountEmail::LIMIT ? 429 : 503);
        }

        return response()->json(['message' => 'A new confirmation e-mail was sent.'], 202);
    }

    /**
     * @description Drops the waiting address - the address in use stays.
     * @param Request $request
     * @return JsonResponse The project with the account.
     */
    public function cancel(Request $request): JsonResponse
    {
        $project = $request->attributes->get('current_project');
        /** @var ProjectAccount $account */
        $account = $request->attributes->get('current_project_account');
        if (!empty($account->pending_email)) {
            $this->accountEmail->cancel($account);
            $this->logAction($request, ProjectPortalLog::class, 'portal_email_change_cancelled', 'ProjectPortal',
                "Client account #{$account->id} of project #{$project->id} cancelled the change of its e-mail", $project->id, 'Project');
        }

        return $this->respond(new ProjectPublicResource($project->load('checkpoints')));
    }

    /**
     * @description 422 for an account without a waiting address.
     * @return JsonResponse
     */
    private function noPendingEmail(): JsonResponse
    {
        return response()->json(['message' => 'No e-mail change is waiting.', 'error_code' => 'NO_PENDING_EMAIL'], 422);
    }

    /**
     * @description Log row of a confirmed change - no address.
     * @param Request $request
     * @param Project $project
     * @param ProjectAccount $account
     * @param string $method 'code' | 'link'
     * @return void
     */
    private function logConfirmed(Request $request, Project $project, ProjectAccount $account, string $method): void
    {
        $this->logAction($request, ProjectPortalLog::class, 'portal_email_changed', 'ProjectPortal',
            "Client account #{$account->id} of project #{$project->id} confirmed its new e-mail ({$method})", $project->id, 'Project', self::SECRET_KEYS);
    }
}
