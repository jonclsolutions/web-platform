<?php
/**
 * @file ProjectPublicController.php
 * @path app/Apps/ProjectPortal/Http/Controllers/ProjectPublicController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Client-facing endpoints of the project portal. `login()` is the ONLY
 * unauthenticated action (project link + login name + password of a client account) - everything
 * else sits behind the `project.session` middleware, which resolves the project AND the signed-in
 * account. The client sees only what is meant for them: no internal notes of the team
 * (`is_internal` messages), no internal checkpoint notes.
 * Every change of the client (sign-in / out, new thread, thread status) is written to the portal log
 * (module ProjectPortal; message texts never). Single messages are not logged - they are the
 * conversation itself.
 * @security The portal session travels only in the HttpOnly / Secure / SameSite=Strict cookie of
 * PortalCookie (Path = the routes of this project) - it is never in a body or in JavaScript. A wrong
 * login name and a wrong password answer the same and take the same time (a dummy hash check),
 * so login names cannot be probed. Wrong passwords of one login name of a project are limited
 * (LOGIN_FAILURES_PER_ACCOUNT within LOGIN_LOCK_SECONDS) on top of the per-IP limit of the route, so
 * a password cannot be guessed from many addresses (VP-14).
 * @note Audit of the public part (2026-11): the list of threads carries no messages (unread counts
 *   from the database, `?q=` searches the subjects and the client-visible messages - VP-10); a new
 *   e-mail address is used only after its confirmation (ProjectAccountEmail, VP-09).
 * @dependencies CheckProjectSession (current_project / current_project_account), ProjectNotifier,
 *   HandlesAttachments, LogsActivity
 */

namespace App\Apps\ProjectPortal\Http\Controllers;

use App\Models\Core\CoreAttachment;
use App\Http\Controllers\Controller;
use App\Apps\ProjectPortal\Http\Requests\ProjectLoginRequest;
use App\Apps\ProjectPortal\Http\Requests\StoreProjectThreadRequest;
use App\Apps\ProjectPortal\Http\Requests\StoreProjectThreadMessageRequest;
use App\Apps\ProjectPortal\Http\Requests\UpdatePortalAccountRequest;
use App\Apps\ProjectPortal\Http\Resources\ProjectFileResource;
use App\Apps\ProjectPortal\Http\Resources\ProjectPublicResource;
use App\Apps\ProjectPortal\Http\Resources\ProjectThreadResource;
use App\Apps\ProjectPortal\Http\Resources\ProjectThreadMessageResource;
use App\Apps\ProjectPortal\Models\ProjectPortalLog;
use App\Apps\ProjectPortal\Models\Project;
use App\Apps\ProjectPortal\Models\ProjectAccount;
use App\Apps\ProjectPortal\Models\ProjectThread;
use App\Apps\ProjectPortal\Models\ProjectThreadMessage;
use App\Apps\ProjectPortal\Services\ProjectAccountEmail;
use App\Apps\ProjectPortal\Services\ProjectNotifier;
use App\Support\Database\Like;
use App\Support\Http\RequestText;
use App\Apps\ProjectPortal\Support\PortalCookie;
use App\Traits\HandlesAttachments;
use App\Apps\ProjectPortal\Http\Controllers\Concerns\StartsPortalSession;
use App\Apps\ProjectPortal\Support\PortalAudience;
use App\Apps\ProjectPortal\Support\PortalSignals;
use App\Traits\LogsActivity;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class ProjectPublicController extends Controller
{
    use HandlesAttachments;
    use LogsActivity;
    use StartsPortalSession;

    /** Module of the portal log rows of the client portal. */
    private const LOG_MODULE = 'ProjectPortal';

    /** @description Wrong passwords of one login name of a project before a pause (VP-14). */
    public const LOGIN_FAILURES_PER_ACCOUNT = 5;

    /** @description The pause after LOGIN_FAILURES_PER_ACCOUNT wrong passwords (seconds). */
    public const LOGIN_LOCK_SECONDS = 900;

    /** @description Longest search text of the list of threads. */
    private const THREAD_SEARCH_MAX = 100;

    /**
     * @description Bcrypt hash (cost 12, as BCRYPT_ROUNDS) of a random value nobody knows - checked
     *   instead of a real one when the login name does not exist, so both answers take the same time.
     */
    private const DUMMY_PASSWORD_HASH = '$2y$12$KzEnK4vVbE4Y2wYvpqXmOeFDfBL77F1ifnwqHCfOQAIdxdIlTU8zW';

    /** Request keys never written to the log (the client's message texts, the password). */
    private const PRIVATE_KEYS = ['body', 'attachments'];

    /** Storage folder for thread message attachments within the private disk - shared with ProjectThreadController. */
    private const ATTACHMENT_FOLDER = 'web/project_threads';

    public function __construct(
        private readonly ProjectNotifier $notifier,
        private readonly ProjectAccountEmail $accountEmail,
    ) {}

    /**
     * @description Sign-in of a client account. Unknown project / private project → 404; wrong
     *   login name or password → 401 (one answer for both, a security event either way).
     * @param ProjectLoginRequest $request username + password
     * @param string $token Permanent access token of the project (the link).
     * @return JsonResponse {expires_in, project (with the signed-in account)} + the session cookie
     */
    public function login(ProjectLoginRequest $request, string $token): JsonResponse
    {
        $project = $this->portalProject($request, $token);
        if (!$project) {
            return $this->projectUnavailable();
        }

        $validated = $request->validated();
        $username = mb_strtolower(trim($validated['username']));
        $lockKey = 'portal-login-account:' . hash('sha256', $project->id . '|' . $username);
        if (RateLimiter::tooManyAttempts($lockKey, self::LOGIN_FAILURES_PER_ACCOUNT)) {
            $this->recordFailedSignIn($request, $project, 'password_locked');
            $retry = RateLimiter::availableIn($lockKey);

            return response()->json(['message' => 'Too many attempts. Please try again later.', 'retry_after' => $retry], 429, ['Retry-After' => $retry]);
        }
        $account = $project->accounts()->where('username', $username)->first();
        // Without an account the password is checked against a dummy hash of the same cost, so the
        // answer takes the same time (login names cannot be probed by timing).
        if ($account === null) {
            Hash::check($validated['password'], self::DUMMY_PASSWORD_HASH);
        }
        $valid = $account !== null && $account->verifyPassword($validated['password']);

        if (!$valid) {
            RateLimiter::hit($lockKey, self::LOGIN_LOCK_SECONDS);
            $this->recordFailedSignIn($request, $project, 'password');
            return response()->json(['message' => 'Invalid login name or password.'], 401);
        }
        RateLimiter::clear($lockKey);

        return $this->startPortalSession($request, $project, $account, $token, 'password');
    }

    /**
     * @description The project of the signed-in account (with its checkpoints and the account).
     * @param Request $request
     * @return JsonResponse
     */
    public function me(Request $request): JsonResponse
    {
        $project = $request->attributes->get('current_project');
        return $this->respond(new ProjectPublicResource($project->load('checkpoints')));
    }

    /**
     * @description The client changes the settings of its own account ("My account"): e-mail,
     *   e-mail language and the notifications it wants. A notification turned on needs an e-mail -
     *   in use or waiting for its confirmation (422 otherwise); removing the e-mail turns all of
     *   them off at once. A NEW address is not used before it is confirmed (VP-09): it waits in
     *   `pending_email` and a code + link go to it (ProjectAccountEmail) - typing the address in use
     *   again cancels a waiting change. The log names only the changed fields, never an address.
     * @param UpdatePortalAccountRequest $request
     * @return JsonResponse The project with the updated account (+ meta `email_confirmation_sent`)
     *   | 422 | 429 EMAIL_CHANGE_LIMIT | 503 EMAIL_SEND_FAILED.
     */
    public function updateAccount(UpdatePortalAccountRequest $request): JsonResponse
    {
        $project = $request->attributes->get('current_project');
        /** @var ProjectAccount $account */
        $account = $request->attributes->get('current_project_account');
        $validated = $request->validated();

        $newEmail = null;
        $dropWaiting = false;
        if (array_key_exists('email', $validated)) {
            $typed = $validated['email'] === null ? null : trim((string) $validated['email']);
            unset($validated['email']);
            if ($typed === null || $typed === '') {
                // No e-mail at all: nothing is sent anywhere, so no confirmation is needed.
                $account->email = null;
                $dropWaiting = $account->pending_email !== null;
            } elseif (mb_strtolower($typed) === mb_strtolower((string) $account->email)) {
                $dropWaiting = $account->pending_email !== null;
            } elseif (mb_strtolower($typed) !== mb_strtolower((string) $account->pending_email)) {
                $newEmail = $typed;
            }
        }
        $account->fill($validated);
        if ($dropWaiting) {
            $account->pending_email = null;
            $account->pending_email_requested_at = null;
        }

        $hasAddress = !empty($account->email) || $newEmail !== null || !empty($account->pending_email);
        if (!$hasAddress) {
            $turnedOn = collect(ProjectAccount::NOTIFICATIONS)->contains(fn (string $column) => $request->boolean($column));
            if ($turnedOn) {
                return response()->json([
                    'message' => 'An e-mail is needed for notifications.',
                    'errors'  => ['email' => ['An e-mail is needed for notifications.']],
                ], 422);
            }
            $account->disableNotifications();
        }

        // The colour mode is a display choice - not worth a line in the portal log.
        $changed = array_keys(array_diff_key($account->getDirty(), array_flip(['updated_at', 'pending_email', 'pending_email_requested_at', 'ui_theme'])));
        $account->save();
        if ($dropWaiting) {
            $this->accountEmail->cancel($account);
            $changed[] = 'email change cancelled';
        }

        $sent = false;
        if ($newEmail !== null) {
            $error = $this->accountEmail->request($project, $account, $newEmail, $request->ip());
            if ($error !== null) {
                return response()->json([
                    'message'    => $error === ProjectAccountEmail::LIMIT
                        ? 'Too many e-mail changes. Please try again later.'
                        : 'The confirmation e-mail could not be sent. Please check the address.',
                    'error_code' => $error,
                ], $error === ProjectAccountEmail::LIMIT ? 429 : 503);
            }
            $sent = true;
            $changed[] = 'email (waiting for confirmation)';
        }

        if ($changed !== []) {
            $this->logAction($request, ProjectPortalLog::class, 'portal_account_settings', self::LOG_MODULE,
                "Client account #{$account->id} of project #{$project->id} changed its settings: " . implode(', ', $changed),
                $project->id, 'Project', ['email']);
        }

        return $this->respond(new ProjectPublicResource($project->load('checkpoints')), 200, ['email_confirmation_sent' => $sent]);
    }

    public function logout(Request $request, string $token): JsonResponse
    {
        $session = $request->attributes->get('current_project_session');
        if ($session !== null) {
            // the other tabs of this browser share the session - they open the login at once
            // (instant updates, audit R-03)
            PortalSignals::sessionsEnding(PortalAudience::session((int) $session->id));
            $session->delete();
        }
        $project = $request->attributes->get('current_project');
        $account = $request->attributes->get('current_project_account');
        $this->logAction($request, ProjectPortalLog::class, 'portal_logout', self::LOG_MODULE,
            'Client account #' . ($account?->id ?? '?') . ' signed out of the portal of project #' . ($project?->id ?? '?'), $project?->id, 'Project');

        // The middleware re-issues the session cookie on every request - replace it with the
        // expired one so the browser deletes it.
        $request->attributes->set('project_session_cookie', PortalCookie::forget($request, $token));

        return response()->json(['message' => 'Logout successful.']);
    }

    /**
     * @description Threads of the project WITHOUT their messages - the list of the portal is asked
     *   for every 15 s, so it stays small (VP-10): subject, state, whose turn, the number of unread
     *   supplier messages (counted by the database). `?q=` keeps the threads whose subject or a
     *   client-visible message contains the text (never the internal notes).
     * @param Request $request Optional `q` (search, at most THREAD_SEARCH_MAX characters).
     * @return JsonResponse
     */
    public function threadsIndex(Request $request): JsonResponse
    {
        $project = $request->attributes->get('current_project');
        $query = $project->threads()->withClientUnreadCount();

        $search = mb_substr(trim(RequestText::of($request, 'q')), 0, self::THREAD_SEARCH_MAX);
        if ($search !== '') {
            $query->where(function ($w) use ($search) {
                Like::contains($w, 'subject', $search);
                $w->orWhereHas('clientMessages', fn ($m) => Like::contains($m, 'body', $search));
            });
        }

        return $this->respond(ProjectThreadResource::collection($query->get()));
    }

    /**
     * @description Every file of the project's conversations the client can see (attachments of
     *   client-visible messages), newest first, with the thread and author - "Files" of the portal.
     * @param Request $request
     * @return JsonResponse
     */
    public function files(Request $request): JsonResponse
    {
        $project = $request->attributes->get('current_project');

        return $this->respond(ProjectFileResource::collection(app(\App\Apps\ProjectPortal\Services\ProjectFiles::class)->of($project, forClient: true)));
    }

    public function threadShow(Request $request): JsonResponse
    {
        $project = $request->attributes->get('current_project');
        $threadId = $request->route('threadId');

        $thread = $project->threads()->find($threadId);
        if (!$thread) {
            return response()->json(['message' => 'Thread not found.'], 404);
        }

        [$messages, $hasMore] = $thread->pagedMessages(null);
        $thread->setRelation('messages', $messages);

        $thread->update(['customer_last_read_at' => now()]);

        return $this->respond(new ProjectThreadResource($thread), 200, ['has_more_older_messages' => $hasMore]);
    }

    /**
     * @description Returns `$limit` messages OLDER than `before_message_id` ("Load older
     * messages" in the client portal). Scoped to `$project` (`$project->threads()->find(...)`) -
     * the same IDOR protection as the other methods of this controller. No internal notes.
     */
    public function olderMessages(Request $request): JsonResponse
    {
        $project = $request->attributes->get('current_project');
        $threadId = $request->route('threadId');

        $thread = $project->threads()->find($threadId);
        if (!$thread) {
            return response()->json(['message' => 'Thread not found.'], 404);
        }

        $beforeId = (int) RequestText::of($request, 'before_message_id');
        // 1-100: a zero / negative limit used to load the whole thread (VP-27).
        $limit = max(1, min((int) RequestText::of($request, 'limit', (string) ProjectThread::DEFAULT_MESSAGE_PAGE_SIZE), 100));

        [$messages, $hasMore] = $thread->pagedMessages($beforeId > 0 ? $beforeId : null, $limit);

        return $this->respond(ProjectThreadMessageResource::collection($messages), 200, ['has_more_older_messages' => $hasMore]);
    }

    /**
     * @description Polled every 15s by the customer portal while a thread is open -
     * returns only messages newer than `after_id` (the currently last-known message id
     * on the frontend), so the customer sees new admin replies without a manual
     * refresh. Updates `customer_last_read_at` when new messages are found (the
     * customer is actively viewing the thread at poll time). The meta carries the status and
     * whose turn it is.
     */
    public function newMessages(Request $request): JsonResponse
    {
        $project = $request->attributes->get('current_project');
        $threadId = $request->route('threadId');

        $thread = $project->threads()->find($threadId);
        if (!$thread) {
            return response()->json(['message' => 'Thread not found.'], 404);
        }

        $afterId = (int) $request->input('after_id', 0);
        $messages = $thread->newerMessages($afterId);

        if ($messages->isNotEmpty()) {
            $thread->update(['customer_last_read_at' => now()]);
        }

        return $this->respond(ProjectThreadMessageResource::collection($messages), 200,
            ['status' => $thread->status, 'waiting_on' => $thread->waitingOn()]);
    }

    public function threadStore(StoreProjectThreadRequest $request): JsonResponse
    {
        $project = $request->attributes->get('current_project');
        $account = $request->attributes->get('current_project_account');
        $validated = $request->validated();

        $thread = $project->threads()->create([
            'subject'               => $validated['subject'],
            'priority'              => $validated['priority'],
            'status'                => 'active',
            'opened_by'             => 'customer',
            'last_public_author'    => 'customer',
            'last_message_at'       => now(),
            'customer_last_read_at' => now(),
        ]);

        $message = $thread->messages()->create($this->clientMessage($account, $validated['body']));

        $this->storeAttachments($request, $message, self::ATTACHMENT_FOLDER);
        $this->logAction($request, ProjectPortalLog::class, 'portal_thread_create', self::LOG_MODULE,
            "Client account #{$account->id} opened thread #{$thread->id} in project #{$project->id} (" . count($message->attachments()->get()) . ' attachments)', $thread->id, 'ProjectThread', self::PRIVATE_KEYS);

        $this->notifier->notifyTeam($project, $thread, isNewThread: true);

        return $this->respond(new ProjectThreadResource($thread->load('messages.attachments')), 201);
    }

    public function messageStore(StoreProjectThreadMessageRequest $request): JsonResponse
    {
        $project = $request->attributes->get('current_project');
        $account = $request->attributes->get('current_project_account');
        $threadId = $request->route('threadId');

        $thread = $project->threads()->find($threadId);
        if (!$thread) {
            return response()->json(['message' => 'Thread not found.'], 404);
        }

        $message = $thread->messages()->create($this->clientMessage($account, $request->validated()['body']));

        $this->storeAttachments($request, $message, self::ATTACHMENT_FOLDER);

        $thread->update(['last_message_at' => now(), 'customer_last_read_at' => now(), 'last_public_author' => 'customer']);
        // Not logged: single messages are the conversation itself; the log keeps the client's
        // sign-ins, new requests (threads) and closing / reopening them.

        $this->notifier->notifyTeam($project, $thread, isNewThread: false);

        return $this->respond(new ProjectThreadMessageResource($message->load('attachments')), 201);
    }

    /**
     * @description Customer-driven thread status change - BIDIRECTIONAL (active <-> closed): a
     * customer can accidentally close a thread and needs a way back without waiting on an admin.
     * Scoped on `$project` (`$project->threads()->find(...)`) - same IDOR guard as the rest of this
     * controller.
     */
    public function updateStatus(Request $request): JsonResponse
    {
        $project = $request->attributes->get('current_project');
        $account = $request->attributes->get('current_project_account');
        $threadId = $request->route('threadId');

        $thread = $project->threads()->find($threadId);
        if (!$thread) {
            return response()->json(['message' => 'Thread not found.'], 404);
        }

        $validated = $request->validate([
            'status' => ['required', 'in:' . implode(',', ProjectThread::STATUSES)],
        ]);

        $oldStatus = $thread->status;
        $thread->update(['status' => $validated['status']]);
        if ($oldStatus !== $thread->status) {
            $this->logAction($request, ProjectPortalLog::class, 'portal_thread_status', self::LOG_MODULE,
                "Client account #{$account->id} " . ($thread->status === 'closed' ? 'closed' : 'reopened') . " thread #{$thread->id} of project #{$project->id}", $thread->id, 'ProjectThread');
        }

        return $this->respond(new ProjectThreadResource($thread->fresh()));
    }

    /**
     * @description Attributes of a client message: the author account and a snapshot of its name
     *   (kept in the history when the account is removed later).
     * @param ProjectAccount $account Signed-in account.
     * @param string $body Message text.
     * @return array<string, mixed>
     */
    private function clientMessage(ProjectAccount $account, string $body): array
    {
        return [
            'author_type'  => 'customer',
            'author_label' => $account->display_name,
            'account_id'   => $account->id,
            'is_internal'  => false,
            'body'         => $body,
        ];
    }
}
