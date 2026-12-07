<?php
/**
 * @file UserController.php
 * @path app/Http/Controllers/Api/UserController.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Manages user account lifecycles, including creation, role assignment,
 * explicit permission grants, password security policies, and administrative audit
 * logging.
 * @note Accounts audit 2026-11-29 (AC-01 - AC-11, AC-15):
 *   - an account is managed (changed, deleted, restored, sent a link) only by someone who has
 *     every permission of it - an account with more permissions is read-only for the others
 *     (AccountAuthority, 403 ACCOUNT_ABOVE_YOU); `can_manage` of UserResource tells the admin;
 *   - deleting for good only from the trash (422 MOVE_TO_TRASH_FIRST);
 *   - the 2FA of another account is switched off only by a sysadmin, and its owner gets an e-mail;
 *   - nobody sets another account's password - an administrator sends a link to a new password
 *     (sendPasswordReset(), 24 h), the owner chooses it; activation / reset links at most
 *     3 per account and hour (429 TOO_MANY_LINKS);
 *   - list: at most 100 rows per page, `%` / `_` in the search are plain characters, filter
 *     `status` (active / pending / blocked);
 *   - an e-mail of an account in the trash: 422 EMAIL_IN_TRASH (restore it or delete it there).
 *   - (security monitoring audit) e-mails about critical security events are the own choice of the
 *     account (`notify_security_alerts`, `notify_security_probing` - issue #84; off for a new account,
 *     403 OWN_CHOICE_ONLY for another one).
 *   - (logs audit LG-04) an account deleted for good leaves its id in the logs, not its e-mail
 *     (AuditLogPseudonymizer: "deleted account #id").
 * @dependencies AccountAuthority, PasswordResetLink, TwoFactorDisabledNotification (+ the mails above),
 *   AuditLogPseudonymizer.
 */

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\Auth\AccountActivationMail;
use App\Mail\Auth\EmailChangedNotification;
use App\Mail\Auth\PasswordChangedNotification;
use App\Models\AccountActivationToken;
use App\Models\User;
use App\Models\Core\CoreEmailAccessRule;
use App\Models\Core\CorePermission;
use App\Models\Core\CoreRole;
use App\Models\Core\CoreLog;
use App\Models\Core\CoreSecurityEvent;
use App\Mail\Auth\TwoFactorDisabledNotification;
use App\Support\Audit\AuditLogPseudonymizer;
use App\Support\Auth\AccountAuthority;
use App\Support\Auth\PasswordGuard;
use App\Support\Auth\PasswordResetLink;
use App\Support\Auth\UserSessions;
use App\Support\Realtime\AdminAudience;
use App\Support\Realtime\Realtime;
use App\Support\Images\UserAvatar;
use App\Support\Time\AppTime;
use App\Traits\LogsActivity;
use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Requests\PasswordChangeRequest;
use App\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use App\Traits\AppliesSafeSorting;
use App\Traits\RequiresPasswordConfirmation;
use App\Support\Http\ListField;
use App\Support\Http\ListFilter;
use App\Support\History\RecordHistory;

class UserController extends Controller
{
    use LogsActivity, AppliesSafeSorting, RequiresPasswordConfirmation;

    private const SYSADMIN_ROLE_NAME = 'sysadmin';
    private const PASSWORD_CHANGE_NOTIFY_MAX_ATTEMPTS = 5;
    private const PASSWORD_CHANGE_NOTIFY_DECAY_SECONDS = 3600;

    /**
     * @description Role names whose accounts can NEVER be blocked - an absolute
     * prohibition that applies even to sysadmin itself (project decision).
     */
    private const NEVER_BLOCK_ROLE_NAMES = ['sysadmin'];

    /** Permission that lets an account edit accounts - and its own name / login e-mail. */
    private const ADMINISTRATORS_UPDATE_PERMISSION = 'core-administrators-update';

    /** Fields of the OWN account an account without ADMINISTRATORS_UPDATE_PERMISSION may change. */
    private const SELF_SERVICE_FIELDS = ['enable_2fa', 'notify_security_alerts', 'notify_security_probing'];

    /** Choices only the account itself makes (an administrator does not subscribe others to e-mails). */
    private const OWN_CHOICE_FIELDS = ['notify_security_alerts', 'notify_security_probing'];

    /** Most rows of one page of the list (also an export asks for all rows, not a huge page). */
    private const MAX_PER_PAGE = 100;

    /** Activation / password links sent by an administrator: at most this many per account and window. */
    private const LINKS_MAX_PER_ACCOUNT = 3;

    /** Window of the link limit (seconds). */
    private const LINKS_DECAY_SECONDS = 3600;

    /** Values of the `status` filter of the list: active, waiting for the activation, blocked. */
    private const STATUSES = ['active', 'pending', 'blocked'];

       /**
     * @description Fields the account list may be filtered by with the conditions of the filter
     *   builder (ListFilter): ID, name, e-mail, role (any of the chosen) and state of the account.
     * @return array<string, ListField>
     */
    private function filterFields(): array
    {
        // One state of an account as a condition (the "Stav" column: active / pending / blocked).
        $state = function ($q, string $status): void {
            match ($status) {
                'blocked' => $q->where('users.is_blocked', true),
                'pending' => $q->where('users.is_blocked', false)->whereNull('users.activated_at'),
                default   => $q->where('users.is_blocked', false)->whereNotNull('users.activated_at'),
            };
        };

        return [
            'id'         => ListField::number('users.id'),
            'full_name'  => ListField::text('users.full_name'),
            'user_email' => ListField::text('users.user_email'),
            'role_id'    => ListField::choice(null, null, function ($q, string $op, array $ids): void {
                $roles = fn ($r) => $r->whereIn('core_roles.id', $ids);
                $op === 'eq' ? $q->whereHas('roles', $roles) : $q->whereDoesntHave('roles', $roles);
            }),
            'status'     => ListField::choice(null, self::STATUSES, function ($q, string $op, array $values) use ($state): void {
                $any = function ($w) use ($values, $state) {
                    foreach ($values as $status) {
                        $w->orWhere(fn ($one) => $state($one, $status));
                    }
                };
                $op === 'eq' ? $q->where($any) : $q->whereNot($any);
            }),
        ];
    }

    /**
     * @note Search does NOT cover `role_name` (the assigned role) - that would
     * require an always-active JOIN onto `user_roles`/`roles`, whereas today it is
     * only joined conditionally (when sorting by role_name, see the block below). If
     * searching by role is needed in the future, that is a separate extension
     * (permanent LEFT JOIN), not a trivial addition to the existing search block.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(self::MAX_PER_PAGE, (int) $request->input('per_page', 15)));
        $onlyTrashed = filter_var($request->input('only_trashed', false), FILTER_VALIDATE_BOOLEAN)
                    || filter_var($request->input('is_deleted', false), FILTER_VALIDATE_BOOLEAN);

        [$sortBy, $dir] = $this->resolveSorting($request, 'users', 'id', 'desc', ['role_name']);

        $query = User::query()->withTrashed();

        $onlyTrashed ? $query->onlyTrashed() : $query->withoutTrashed();

        if ($request->filled('full_name')) $query->where('full_name', 'like', self::likePattern((string) $request->full_name));
        if ($request->filled('user_email')) $query->where('user_email', 'like', self::likePattern((string) $request->user_email));

        // State of the account (the "Stav" column of the admin): active / waiting for the activation / blocked.
        $status = (string) $request->input('status', '');
        if (in_array($status, self::STATUSES, true)) {
            match ($status) {
                'blocked' => $query->where('is_blocked', true),
                'pending' => $query->where('is_blocked', false)->whereNull('activated_at'),
                'active'  => $query->where('is_blocked', false)->whereNotNull('activated_at'),
            };
        }

        // Role filter.
        if ($request->filled('role_id')) {
            $query->whereHas('roles', function ($q) use ($request) {
                $q->where('core_roles.id', $request->input('role_id'));
            });
        }

        // Blocked/active filter.
        if ($request->filled('is_blocked')) {
            $query->where('is_blocked', filter_var($request->input('is_blocked'), FILTER_VALIDATE_BOOLEAN));
        }

        // Global fulltext search across full_name/user_email.
        if ($search = $request->input('search')) {
            $pattern = self::likePattern((string) $search);
            $query->where(function ($q) use ($pattern) {
                $q->where('full_name', 'like', $pattern)
                  ->orWhere('user_email', 'like', $pattern);
            });
        }

        // Conditions of the filter builder (field · operator · value, ListFilter).
        ListFilter::apply($query, $request, $this->filterFields());

        if ($sortBy === 'role_name') {
            $query->select('users.*')
                ->leftJoin('user_roles as ur', 'users.id', '=', 'ur.user_id')
                ->leftJoin('core_roles as r', 'ur.role_id', '=', 'r.id')
                ->orderBy('r.role_name', $dir);
        } else {
            $query->orderBy("users.$sortBy", $dir);
        }

        // admin charts and reports: only the chart columns and the date of the chosen period
        if ($this->isReportRequest($request)) {
            return $this->respondReport($request, $query, UserResource::class, ['is_blocked', 'enable_2fa', 'two_fa_forced_by_admin']);
        }

        $noPagination = filter_var($request->input('no_pagination', false), FILTER_VALIDATE_BOOLEAN);

        if ($noPagination) {
            $this->logAction($request, CoreLog::class, 'export', 'User', "Bulk export of users.");
            $users = $query->with(['roles.permissions', 'explicitPermissions', 'activationToken'])->get();
            return $this->respond(UserResource::collection($users));
        }

        $users = $query->with(['roles.permissions', 'explicitPermissions', 'activationToken'])->paginate($perPage);

        return $this->respondPaginated($users, UserResource::class);
    }

    /**
     * Creates a new user WITHOUT a password and sends an activation e-mail so the user
     * can set their own password (no one, not even the admin, ever knows it).
     * @note CRITICAL PROTECTION: only a caller who is themselves sysadmin may create a
     * new account with the sysadmin role. E-mail domain is checked BEFORE this check -
     * see `assertEmailDomainAllowed()`. A caller may also only assign a role whose
     * permissions are within the caller's own effective permissions - see
     * `actorCanAssignRole()`.
     */
    public function store(StoreUserRequest $request): JsonResponse
    {
        $validated = $request->validated();

        // An account in the trash keeps its e-mail (restore it, or delete it there for good).
        if ($refusal = $this->refuseEmailInTrash($validated['user_email'])) {
            return $refusal;
        }

        // ── Email domain whitelist ──────
        $domainCheck = $this->assertEmailDomainAllowed($request, $validated['user_email']);
        if ($domainCheck instanceof JsonResponse) {
            return $domainCheck;
        }

        $roleId = $validated['role_id'] ?? null;

        if ($roleId && $this->isSysadminRoleId((int) $roleId) && !$this->actorIsSysadmin($request)) {
            $this->logAction($request, CoreLog::class, 'create_denied', 'User', "Denied attempt to create a new sysadmin account: {$validated['user_email']}");
            return response()->json(['message' => 'Only another sysadmin may create a new account with the sysadmin role.'], 403);
        }

        if ($roleId && !$this->actorCanAssignRole($request, (int) $roleId)) {
            $this->logAction($request, CoreLog::class, 'create_denied', 'User', "Denied attempt to create an account with a role granting more than the actor's own permissions: {$validated['user_email']}");
            return response()->json(['message' => 'You cannot assign a role that grants permissions you do not yourself have.'], 403);
        }

        // New sysadmin: step-up password confirmation (see the header, 2026-10-26).
        if ($roleId && $this->isSysadminRoleId((int) $roleId)
            && ($refusal = $this->requirePasswordConfirmation($request, 'user:new'))) {
            return $refusal;
        }

        // permission_ids is handled separately after the user exists (pivot needs a
        // user_id) - strip it out of the mass-assignable payload here.
        $requestedPermissionIds = $validated['permission_ids'] ?? null;
        unset($validated['permission_ids']);

        DB::beginTransaction();
        try {
            $forced = $this->isRoleForced2fa($roleId);
            $validated['enable_2fa'] = $forced ? true : ($validated['enable_2fa'] ?? false);
            // two_fa_forced_by_admin cannot be set at creation time (a new account has
            // no history yet) - a sysadmin can set it in a follow-up update().
            unset($validated['two_fa_forced_by_admin']);

            // The account is created WITHOUT a password - the user sets their own via
            // the activation link (see AccountActivationController::activate()). Until
            // then, login is blocked at the AuthController::login() level
            // (user_password_hash IS NULL).
            $validated['user_password_hash'] = null;
            $validated['is_blocked'] = false;
            $validated['activated_at'] = null;

            $user = User::create($validated);

            if ($roleId) {
                $user->roles()->attach($roleId);
            }

            // the grants of a new account are part of its "Created" log row - no separate row
            $grants = $requestedPermissionIds !== null
                ? $this->applyExplicitPermissions($request, $user, $requestedPermissionIds, (int) $roleId, false)
                : 0;
            $this->noteAccessHistory($user, ['roles' => [], 'permissions' => []]);

            DB::commit();

            // The e-mail is sent AFTER the commit - a send failure (SMTP outage etc.)
            // must not roll back the account that was already created. The admin has a
            // row action "Activate" (resendActivation()) in case the e-mail gets lost,
            // expires, or fails to send right now - see $emailSent below, surfaced to
            // the frontend as a warning instead of a silent "success".
            $emailSent = $this->sendActivationEmail($user);

            $this->logAction(
                $request,
                CoreLog::class,
                'create',
                'User',
                "Created user (pending activation): {$user->user_email}" . ($grants > 0 ? " ({$grants} explicit permission grant(s))" : '') . (!$emailSent ? ' [ACTIVATION E-MAIL FAILED TO SEND]' : ''),
                $user->id,
                'User'
            );

            return $this->respond(
                new UserResource($user->load(['roles.permissions', 'explicitPermissions', 'activationToken'])),
                201,
                ['activation_email_sent' => $emailSent]
            );
        } catch (\Exception $e) {
            DB::rollBack();
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, CoreLog::class, 'error', 'User', "Error creating user: " . $e->getMessage());
            return response()->json(['message' => 'Error creating user.'], 500);
        }
    }

    /**
     * Displays details for a specific user.
     */
    public function show(string $id): JsonResponse
    {
        if (!ctype_digit($id)) {
            return response()->json(['message' => 'Invalid user ID.'], 422);
        }

        $user = User::withTrashed()->findOrFail($id);

        return $this->respond(new UserResource($user->load(['roles.permissions', 'explicitPermissions', 'activationToken'])));
    }

      /**
     * Updates an existing user's information.
     * @note CRITICAL PROTECTION: if the target account is sysadmin, OR the request
     * asks to promote the target to sysadmin, only a caller who is THEMSELVES
     * sysadmin may perform it. A caller may also only reassign a role whose
     * permissions are within the caller's own effective permissions - see
     * `actorCanAssignRole()`. `enable_2fa` cannot be explicitly turned off on
     * forced accounts/roles (422). `two_fa_forced_by_admin` may only be changed by a
     * sysadmin and only on accounts that do NOT already have 2FA forced some other
     * way (otherwise the override would be pointless - 422). `is_blocked` may only be
     * CHANGED (blocked or unblocked) by a sysadmin (403) and can NEVER be set on a
     * sysadmin account nor on the caller's own account (422). The login e-mail of
     * ANOTHER account may only be changed by a sysadmin (403). A password can NOT be set through this method at all - see
     * `changePassword()`. Any actual
     * ROLE CHANGE unconditionally wipes all of the target's explicit permission
     * grants BEFORE `permission_ids` (if present) is applied. Transitioning to `is_blocked = true` revokes all
     * active tokens. `permission_ids` is applied via `applyExplicitPermissions()`,
     * which enforces that an actor can only grant/revoke permissions they
     * themselves effectively hold - a hard anti-privilege-escalation guard, not a
     * UX nicety, and cannot be bypassed by the frontend.
     * @note Nobody may change their OWN role, sysadmin included (422).
     * @note (2026-11-29) Another account with a permission the actor does not have: 403
     *   ACCOUNT_ABOVE_YOU (AccountAuthority). 2FA of another account switched off: sysadmin only
     *   (403 TWO_FA_OFF_SYSADMIN_ONLY), the owner gets TwoFactorDisabledNotification. A new login
     *   e-mail of an account in the trash: 422 EMAIL_IN_TRASH.
     * @note Own account without `core-administrators-update` (and not sysadmin): only the
     * self-service fields (SELF_SERVICE_FIELDS - 2FA) may change, anything else is refused (403) -
     * name, login e-mail and the admin fields are changed by an administrator. The own login
     * e-mail (sysadmin, `core-administrators-update`) needs the step-up password confirmation.
     * @note A changed login e-mail ends the sessions of the account - all of them when an
     * administrator changed it, all except the current one when the account changed its own - and
     * is announced to the previous and the new address (EmailChangedNotification).
     * @note The e-mail access policy (`assertEmailDomainAllowed()`) is checked only
     * when the login e-mail actually CHANGES (422), for every caller including a
     * sysadmin. An account whose stored e-mail is no longer allowed can still be
     * edited as long as the e-mail stays the same.
     */
    public function update(UpdateUserRequest $request, string $id): JsonResponse
    {
        if (!ctype_digit($id)) {
            return response()->json(['message' => 'Invalid user ID.'], 422);
        }

        $user = User::findOrFail($id);
        $validated = $request->validated();

        $targetIsSysadmin = $user->roles()->where('role_name', self::SYSADMIN_ROLE_NAME)->exists();
        $promotingToSysadmin = isset($validated['role_id']) && !$targetIsSysadmin
            && $this->isSysadminRoleId((int) $validated['role_id']);

        if (($targetIsSysadmin || $promotingToSysadmin) && !$this->actorIsSysadmin($request)) {
            $reason = $targetIsSysadmin
                ? "Denied edit of sysadmin account: {$user->user_email}"
                : "Denied attempt to promote account to sysadmin: {$user->user_email}";
            $this->logAction($request, CoreLog::class, 'update_denied', 'User', $reason, (int) $id, 'User');
            return response()->json(['message' => 'Only another sysadmin may edit, or promote an account to, the sysadmin role.'], 403);
        }

        // ── Sysadmin-only changes on ANOTHER account
        // (2026-10-07). Both checks compare against the stored value, so a client that
        // sends the whole record back unchanged is not refused.
        $actorIsSysadmin = $this->actorIsSysadmin($request);
        $isSelfEdit = (int) $request->user()->id === (int) $user->id;

        // E-mails the account gets are its own choice - nobody switches them for another account.
        foreach (self::OWN_CHOICE_FIELDS as $field) {
            if (!$isSelfEdit && array_key_exists($field, $validated) && (bool) $validated[$field] !== (bool) $user->{$field}) {
                $this->logAction($request, CoreLog::class, 'update_denied', 'User', "Denied change of the own choice '{$field}' of another account: {$user->user_email}", (int) $id, 'User');
                return response()->json(['message' => 'Only the account itself chooses its e-mails.', 'error_code' => 'OWN_CHOICE_ONLY'], 403);
            }
        }

        // An account with permissions the actor does not have is read-only for them (AC-01).
        if (!$isSelfEdit && !AccountAuthority::of($request)->mayManage($user)) {
            return $this->refuseAboveActor($request, $user, 'update');
        }

        // Own account without the right to edit accounts: self-service fields only.
        $actorCanAdminister = $actorIsSysadmin
            || in_array(self::ADMINISTRATORS_UPDATE_PERMISSION, (array) ($request->user()->permissions ?? []), true);
        if ($isSelfEdit && !$actorCanAdminister && ($field = $this->changedAdminOnlyField($validated, $user)) !== null) {
            $this->logAction($request, CoreLog::class, 'update_denied', 'User', "Denied self-service change of '{$field}' (no administrators-update permission): {$user->user_email}", (int) $id, 'User');
            return response()->json(['message' => 'Contact an administrator to change this information.'], 403);
        }

        $previousEmail = (string) $user->user_email;
        $emailChanges = array_key_exists('user_email', $validated)
            && strcasecmp(trim((string) $validated['user_email']), $previousEmail) !== 0;

        // Login e-mail: whoever controls it controls the account (password reset and
        // 2FA codes are delivered there), so only a sysadmin may change someone else's.
        if (array_key_exists('user_email', $validated)
            && $validated['user_email'] !== $user->user_email
            && !$isSelfEdit
            && !$actorIsSysadmin) {
            $this->logAction($request, CoreLog::class, 'update_denied', 'User', "Denied attempt to change another account's login e-mail (not sysadmin): {$user->user_email}", (int) $id, 'User');
            return response()->json(['message' => "Only sysadmin may change another account's login e-mail."], 403);
        }

        // Block / unblock: both directions. Unblocking matters as much as blocking -
        // otherwise a compromised account could simply unblock one that was just locked.
        if (array_key_exists('is_blocked', $validated)
            && (bool) $validated['is_blocked'] !== (bool) $user->is_blocked
            && !$actorIsSysadmin) {
            $this->logAction($request, CoreLog::class, 'update_denied', 'User', "Denied attempt to block or unblock an account (not sysadmin): {$user->user_email}", (int) $id, 'User');
            return response()->json(['message' => 'Only sysadmin may block or unblock an account.'], 403);
        }

        // E-mail access policy: a NEW login e-mail must be allowed, whoever sets it
        // (sysadmin and self-edit included). Compared case-insensitively, so sending the
        // stored value back unchanged never triggers it - see the @note above.
        if (array_key_exists('user_email', $validated)
            && strcasecmp(trim((string) $validated['user_email']), (string) $user->user_email) !== 0) {
            if ($refusal = $this->refuseEmailInTrash($validated['user_email'])) {
                return $refusal;
            }
            $domainCheck = $this->assertEmailDomainAllowed($request, $validated['user_email'], 'update', (int) $id);
            if ($domainCheck instanceof JsonResponse) {
                return $domainCheck;
            }
        }

        // ── Role-change detection - captured BEFORE any mutation, using the ACTUAL
        // current role (not $effectiveRoleId below, which already folds in the
        // requested change and would make this comparison always false).
        //
        $oldRoleId = $user->roles()->first()?->id;
        $roleWillActuallyApply = $request->user()->id !== $user->id;
        $roleChanged = $roleWillActuallyApply
            && isset($validated['role_id'])
            && (int) $validated['role_id'] !== (int) $oldRoleId;

        // Own role: refused explicitly instead of being silently ignored, so the caller is
        // never told "saved" for a change that did not happen. Sending the current role back
        // unchanged (the admin form sends the whole record) is still fine.
        if (!$roleWillActuallyApply
            && isset($validated['role_id'])
            && (int) $validated['role_id'] !== (int) $oldRoleId) {
            $this->logAction($request, CoreLog::class, 'update_denied', 'User', "Denied attempt to change own role: {$user->user_email}", (int) $id, 'User');
            return response()->json(['message' => 'You cannot change your own role.'], 422);
        }

        if ($roleChanged && !$this->actorCanAssignRole($request, (int) $validated['role_id'])) {
            $this->logAction($request, CoreLog::class, 'update_denied', 'User', "Denied attempt to assign a role granting more than the actor's own permissions: {$user->user_email}", (int) $id, 'User');
            return response()->json(['message' => 'You cannot assign a role that grants permissions you do not yourself have.'], 403);
        }

        // ── 2FA enforcement (role) ─────────────────
        $effectiveRoleId = $roleWillActuallyApply ? ($validated['role_id'] ?? $oldRoleId) : $oldRoleId;
        $forcedByRole = $this->isRoleForced2fa($effectiveRoleId);

        // Effective enforcement = role OR an existing sysadmin override (if the
        // request does not change two_fa_forced_by_admin, the existing DB value is
        // used).
        $effectiveAdminForced = array_key_exists('two_fa_forced_by_admin', $validated)
            ? (bool) $validated['two_fa_forced_by_admin']
            : (bool) $user->two_fa_forced_by_admin;

        $isForced = $forcedByRole || $effectiveAdminForced;

        if ($isForced && array_key_exists('enable_2fa', $validated) && !$validated['enable_2fa']) {
            $this->logAction($request, CoreLog::class, 'update_denied', 'User', "Denied attempt to disable 2FA on a forced account: {$user->user_email}", (int) $id, 'User');
            return response()->json(['message' => 'Two-factor authentication cannot be disabled on this account - it is enforced.'], 422);
        }

        // Two-factor authentication of ANOTHER account is switched off only by a sysadmin (AC-03) -
        // an administrator must not quietly weaken the protection of someone else's account.
        $twoFactorWasOn = (bool) $user->enable_2fa;
        if (!$isSelfEdit && !$actorIsSysadmin && $twoFactorWasOn
            && array_key_exists('enable_2fa', $validated) && !$validated['enable_2fa']) {
            $this->logAction($request, CoreLog::class, 'update_denied', 'User', "Denied attempt to switch off 2FA of another account (not sysadmin): {$user->user_email}", (int) $id, 'User');
            return response()->json(['message' => 'Only a sysadmin may switch off two-factor authentication of another account.', 'error_code' => 'TWO_FA_OFF_SYSADMIN_ONLY'], 403);
        }

        $validated['enable_2fa'] = $isForced ? true : ($validated['enable_2fa'] ?? $user->enable_2fa);

        // ── two_fa_forced_by_admin (sysadmin override) ──
        if (array_key_exists('two_fa_forced_by_admin', $validated)) {
            if (!$this->actorIsSysadmin($request)) {
                $this->logAction($request, CoreLog::class, 'update_denied', 'User', "Denied attempt to change 2FA enforcement (not sysadmin): {$user->user_email}", (int) $id, 'User');
                return response()->json(['message' => 'Only sysadmin may change 2FA enforcement.'], 403);
            }

            if ($forcedByRole) {
                return response()->json(['message' => '2FA is automatically enforced for this role - a manual override is unnecessary and not allowed.'], 422);
            }
        } else {
            // Key was not present in the request at all - leave the existing value unchanged.
            unset($validated['two_fa_forced_by_admin']);
        }

        // ── is_blocked (account lock) - ABSOLUTE protection for sysadmin ───────────────
        // Checked BEFORE update() - we need to decide this before anything is written.
        if (array_key_exists('is_blocked', $validated) && $validated['is_blocked']) {
            if ((int) $request->user()->id === (int) $user->id) {
                return response()->json(['message' => 'You cannot block your own account.'], 422);
            }

            // Effective role after any change in this request (same logic as
            // $effectiveRoleId above, but explicitly through the role name for
            // readability).
            $effectiveRoleName = $effectiveRoleId ? CoreRole::find($effectiveRoleId)?->role_name : null;
            $currentRoleNames = $user->roles()->pluck('role_name');

            $isProtectedRole = in_array($effectiveRoleName, self::NEVER_BLOCK_ROLE_NAMES, true)
                || $currentRoleNames->intersect(self::NEVER_BLOCK_ROLE_NAMES)->isNotEmpty();

            if ($isProtectedRole) {
                $this->logAction($request, CoreLog::class, 'update_denied', 'User', "Denied attempt to block a protected account: {$user->user_email}", (int) $id, 'User');
                return response()->json(['message' => 'Accounts with the sysadmin role can never be blocked.'], 422);
            }
        }

        // Editing / demoting a sysadmin or promoting to sysadmin: step-up password confirmation -
        // the last check, so a request refused for another reason does not ask for the password.
        // The own login e-mail as well: a stolen session must not move the account to another address.
        if (($targetIsSysadmin || $promotingToSysadmin || ($isSelfEdit && $emailChanges))
            && ($refusal = $this->requirePasswordConfirmation($request, "user:{$user->id}"))) {
            return $refusal;
        }

        $wasBlocked = (bool) $user->is_blocked;

        // permission_ids is handled separately via applyExplicitPermissions() - strip
        // it out of the mass-assignable payload before $user->update().
        $requestedPermissionIds = array_key_exists('permission_ids', $validated) ? $validated['permission_ids'] : null;
        unset($validated['permission_ids']);

        // A password is NEVER written by update()
        // (2026-10-07). The rule was removed from UpdateUserRequest; this unset is a
        // second line of defence in case the key ever reappears in the validated data.
        unset($validated['user_password_hash']);

        $accessBefore = $this->accessOf($user);
        DB::beginTransaction();
        try {
            $user->update($validated);

            if (isset($validated['role_id'])) {
                if ($request->user()->id !== $user->id) {
                    $user->roles()->sync([$validated['role_id']]);
                }
            }

            // ── Role-change wipe. MUST
            // happen before applyExplicitPermissions() reads the account's current
            // explicit grants, otherwise it would treat pre-change grants as
            // "outside the actor's authority, leave untouched" and effectively
            // undo the wipe.
            if ($roleChanged) {
                $user->explicitPermissions()->sync([]);
                $this->logAction(
                    $request,
                    CoreLog::class,
                    'update',
                    'User',
                    "Role changed for {$user->user_email} - all explicit permission grants were reset to zero.",
                    $user->id,
                    'User'
                );
            }

            if ($requestedPermissionIds !== null) {
                $this->applyExplicitPermissions($request, $user, $requestedPermissionIds, (int) $effectiveRoleId);
            }

            // Transition false -> true: IMMEDIATELY invalidate all active access,
            // otherwise a compromised account could keep using the system until its
            // access token expires on its own.
            if (!$wasBlocked && $user->is_blocked) {
                // every session ends - its open tabs are told at once (instant updates)
                UserSessions::endAll($user);
                $this->logAction($request, CoreLog::class, 'account_blocked', 'User', "Account blocked, active tokens invalidated: {$user->user_email}", $user->id, 'User');
            }

            // New login e-mail: the account signs in with it again - everywhere, or (own change)
            // everywhere except here.
            if ($emailChanges) {
                $isSelfEdit ? UserSessions::endOthers($user, $request) : UserSessions::endAll($user);
                $this->logAction($request, CoreLog::class, 'email_changed', 'User', "Login e-mail changed from {$previousEmail} to {$user->user_email}" . ($isSelfEdit ? ' (own account, other sessions ended)' : ' (all sessions ended)'), $user->id, 'User');
            }
            $this->noteAccessHistory($user, $accessBefore);

            DB::commit();
            if ($emailChanges) {
                $this->notifyEmailChanged($user, $previousEmail);
            }
            // 2FA of the account switched off by someone else (a sysadmin): its owner learns about it.
            if ($twoFactorWasOn && !$user->enable_2fa && !$isSelfEdit) {
                $this->notifyTwoFactorDisabled($request, $user);
            }
            $this->logAction($request, CoreLog::class, 'update', 'User', "User updated: {$user->user_email}", $user->id, 'User');
            return $this->respond(new UserResource($user->load(['roles.permissions', 'explicitPermissions', 'activationToken'])));

        } catch (\Exception $e) {
            DB::rollBack();
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, CoreLog::class, 'error', 'User', "Error updating user ID {$id}: " . $e->getMessage(), (int) $id, 'User');
            return response()->json(['message' => 'Server error while saving.'], 500);
        }
    }


    /**
     * Changes the OWN password (the caller confirms it with the current one).
     * @note CRITICAL PROTECTION (accounts audit AC-06, 2026-11-29): nobody sets the password of
     * ANOTHER account, a sysadmin included (403 PASSWORD_OWN_ONLY) - an administrator who knew it
     * could act as the owner, and an account that was never activated would skip its activation.
     * An administrator sends a link to a new password instead (sendPasswordReset()). A success
     * notification (PasswordChangedNotification) is ALWAYS sent afterwards, rate-limited.
     * @note Sessions: every other session of the account ends (this one stays).
     * @note The current password is checked by PasswordGuard (security audit 2026-11-30, A-01):
     *   5 wrong passwords lock every own-password check of the account for 15 minutes (429).
     */
    public function changePassword(PasswordChangeRequest $request, string $id): JsonResponse
    {
        if (!ctype_digit($id)) {
            return response()->json(['message' => 'Invalid user ID.'], 422);
        }

        $user = User::findOrFail($id);

        try {
            $validated = $request->validated();
            $auth = $request->user() ?? auth('sanctum')->user();

            // Someone else's password: nobody (an administrator sends a link - sendPasswordReset()).
            if ((int) $user->id !== (int) $auth->id) {
                $this->logAction($request, CoreLog::class, 'password_change_denied', 'User', "Denied attempt to change another account's password: {$user->user_email}", (int) $id, 'User');
                return response()->json([
                    'message' => "Only the account itself sets its password - send it a link to a new password instead.",
                    'error_code' => 'PASSWORD_OWN_ONLY',
                ], 403);
            }

            // The current password shares the lock of every own-password check (A-01, 2026-11-30):
            // a stolen session cannot guess it here past the limit of /confirm-password.
            if ($locked = PasswordGuard::lockout($auth)) {
                return $locked;
            }
            if (!PasswordGuard::verify($request, $auth, $validated['old_password'] ?? null, 'password-change')) {
                $this->logAction($request, CoreLog::class, 'password_change_denied', 'User', "Wrong current password when changing the password: {$user->user_email}", (int) $id, 'User');
                return response()->json(['message' => 'Your confirmation (current) password is incorrect.'], 403);
            }

            $user->update(['user_password_hash' => Hash::make($validated['new_password'])]);
            // Sessions: only this one stays.
            UserSessions::endOthers($user, $request);

            $this->logAction($request, CoreLog::class, 'PasswordChanged', 'User', "Password changed for: {$user->user_email}", $user->id, 'User');

            $this->notifyPasswordChanged($request, $user);

            return response()->json(['message' => 'Password changed successfully.']);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, CoreLog::class, 'error', 'User', "Error changing password for ID {$id}: " . $e->getMessage(), (int) $id, 'User');
            return response()->json(['message' => 'Password change failed.'], 500);
        }
    }

    /**
     * Restores a soft-deleted user.
     * @note CRITICAL PROTECTION: an account with the 'sysadmin' role may only be restored by
     *   another sysadmin (the same rule as its deletion) - a restored sysadmin has every
     *   permission again - and only after the step-up password confirmation. Any other account only
     *   by someone who has all its permissions (403 ACCOUNT_ABOVE_YOU, 2026-11-29).
     */
    public function restore(string $id): JsonResponse
    {
        if (!ctype_digit($id)) {
            return response()->json(['message' => 'Invalid user ID.'], 422);
        }

        $user = User::withTrashed()->findOrFail($id);
        $targetIsSysadmin = $user->roles()->where('role_name', self::SYSADMIN_ROLE_NAME)->exists();

        if ($targetIsSysadmin && !$this->actorIsSysadmin(request())) {
            $this->logAction(request(), CoreLog::class, 'restore_denied', 'User', "Denied attempt to restore a sysadmin account: {$user->user_email}", (int) $id, 'User');
            return response()->json(['message' => 'Only another sysadmin may restore a sysadmin account.'], 403);
        }

        // A restored account has its permissions again - restored only by someone who has them (AC-01).
        if (!AccountAuthority::of(request())->mayManage($user)) {
            return $this->refuseAboveActor(request(), $user, 'restore');
        }

        // A restored sysadmin is a sysadmin again: step-up password confirmation (2026-10-26).
        if ($targetIsSysadmin && ($refusal = $this->requirePasswordConfirmation(request(), "user:{$user->id}"))) {
            return $refusal;
        }

        try {
            $user->restore();

            $this->logAction(request(), CoreLog::class, 'restore', 'User', "Restored user: {$user->user_email}", $user->id, 'User');
            return $this->respond(new UserResource($user->load(['roles.permissions', 'explicitPermissions', 'activationToken'])));
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction(request(), CoreLog::class, 'error', 'User', "Error restoring user ID {$id}: " . $e->getMessage(), (int) $id, 'User');
            return response()->json(['message' => 'Restoring user failed.'], 500);
        }
    }

    /**
     * Handles soft or hard deletion of a user.
     * @note A user cannot delete themselves. CRITICAL PROTECTION: an account with the
     * 'sysadmin' role may only be deleted by another sysadmin. A soft delete ends every session of
     * the account (access and refresh tokens), so a restore does not bring them back.
     * @note (2026-11-29) An account with a permission the actor does not have: 403 ACCOUNT_ABOVE_YOU.
     * Deleting for good (`force_delete`) only an account that is already in the trash (422
     * MOVE_TO_TRASH_FIRST) - one request must never wipe an active account without a way back.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        if (!ctype_digit($id)) {
            return response()->json(['message' => 'Invalid user ID.'], 422);
        }

        $user = User::withTrashed()->findOrFail($id);

        try {
            if ($request->user()->id == $id) {
                return response()->json(['message' => 'You cannot delete your own account.'], 403);
            }

            $targetIsSysadmin = $user->roles()->where('role_name', self::SYSADMIN_ROLE_NAME)->exists();

            if ($targetIsSysadmin && !$this->actorIsSysadmin($request)) {
                $this->logAction($request, CoreLog::class, 'delete_denied', 'User', "Denied attempt to delete a sysadmin account: {$user->user_email}", (int) $id, 'User');
                return response()->json(['message' => 'Only another sysadmin may delete a sysadmin account.'], 403);
            }

            if (!AccountAuthority::of($request)->mayManage($user)) {
                return $this->refuseAboveActor($request, $user, 'delete');
            }

            $force = filter_var($request->input('force_delete', false), FILTER_VALIDATE_BOOLEAN);
            if ($force && !$user->trashed()) {
                return response()->json([
                    'message' => 'Move the account to the trash first - only an account in the trash can be deleted for good.',
                    'error_code' => 'MOVE_TO_TRASH_FIRST',
                ], 422);
            }

            if ($targetIsSysadmin && ($refusal = $this->requirePasswordConfirmation($request, "user:{$user->id}"))) {
                return $refusal;
            }

            if ($force) {
                // The profile photo goes with the account; a soft-deleted account keeps it for a restore.
                $avatar = $user->avatar_path;
                $user->forceDelete();
                UserAvatar::deleteFile($avatar);
            } else {
                $user->delete();
                // A deleted account is signed out everywhere - a later restore must not revive its sessions.
                UserSessions::endAll($user);
            }

            $this->logAction($request, CoreLog::class, $force ? 'hard_delete' : 'soft_delete', 'User', "Deleted ID: $id", (int) $id, 'User');
            if ($force) {
                // Deleted for good: the logs keep the id, not the e-mail (GDPR art. 17, LG-04).
                AuditLogPseudonymizer::forgetAccount((int) $user->id, (string) $user->user_email);
            }
            return response()->json(null, 204);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction($request, CoreLog::class, 'error', 'User', "Error deleting user ID {$id}: " . $e->getMessage(), (int) $id, 'User');
            return response()->json(['message' => 'Deleting user failed.'], 500);
        }
    }

    /**
     * Permanently deletes all soft-deleted users.
     * @note CRITICAL PROTECTION: trashed accounts with the 'sysadmin' role are
     * excluded from a bulk trash-empty operation unless the caller is themselves
     * sysadmin; so are the accounts with a permission the caller does not have (2026-11-29 -
     * they stay in the trash, the answer is `{deleted_count, skipped_count}` like the other trashes).
     */
    public function forceDeleteAllTrashed(): JsonResponse
    {
        try {
            $query = User::onlyTrashed();
            $skipped = 0;

            if (!$this->actorIsSysadmin(request())) {
                $query->whereDoesntHave('roles', function ($q) {
                    $q->where('role_name', self::SYSADMIN_ROLE_NAME);
                });
                // Only the accounts the caller may manage (every permission of them is the caller's).
                $authority = AccountAuthority::of(request());
                $trashed = (clone $query)->with(['roles.permissions', 'explicitPermissions'])->get();
                $manageable = $trashed->filter(fn (User $user) => $authority->mayManage($user))->modelKeys();
                $skipped = $trashed->count() - count($manageable);
                $query->whereKey($manageable);
            } elseif ((clone $query)->whereHas('roles', fn ($q) => $q->where('role_name', self::SYSADMIN_ROLE_NAME))->exists()
                && ($refusal = $this->requirePasswordConfirmation(request(), 'users:trash'))) {
                // The trash holds a sysadmin: emptying it deletes that sysadmin for good (2026-10-26).
                return $refusal;
            }

            $count = $query->count();
            $avatars = (clone $query)->whereNotNull('avatar_path')->pluck('avatar_path');
            $forgotten = (clone $query)->pluck('user_email', 'id');
            $query->forceDelete();
            $avatars->each(fn (string $path) => UserAvatar::deleteFile($path));

            $this->logAction(request(), CoreLog::class, 'force_delete_all', 'User', "Trash emptied. Deleted: $count" . ($skipped ? ", kept (more permissions than the caller): $skipped" : ''));
            // The logs keep the ids of the deleted accounts, not their e-mails (LG-04).
            foreach ($forgotten as $forgottenId => $email) {
                AuditLogPseudonymizer::forgetAccount((int) $forgottenId, (string) $email);
            }
            // Partly kept: the same answer as the other trashes (the admin says how many stayed).
            return $skipped
                ? $this->respond(['deleted_count' => $count, 'skipped_count' => $skipped])
                : response()->json(null, 204);
        } catch (\Exception $e) {
            report($e); // full detail (class, file, trace) to the core log
            $this->logAction(request(), CoreLog::class, 'error', 'User', "Error emptying user trash: " . $e->getMessage());
            return response()->json(['message' => 'Emptying trash failed.'], 500);
        }
    }

    /**
     * @description Resends the activation e-mail (new token, old one becomes invalid) -
     * only for accounts that have never been activated. An account that already has a
     * password set (`activated_at` filled) could otherwise be bypassed this way -
     * hence the block below. (2026-11-29) Only for an account the caller may manage, at most
     * LINKS_MAX_PER_ACCOUNT e-mails per account and hour (429 TOO_MANY_LINKS) - no mailbox flooding.
     */
    public function resendActivation(Request $request, string $id): JsonResponse
    {
        if (!ctype_digit($id)) {
            return response()->json(['message' => 'Invalid user ID.'], 422);
        }

        $user = User::findOrFail($id);

        if ($user->activated_at) {
            return response()->json(['message' => 'This account is already activated.'], 422);
        }

        if (!AccountAuthority::of($request)->mayManage($user)) {
            return $this->refuseAboveActor($request, $user, 'resend_activation');
        }

        if ($refusal = $this->refuseTooManyLinks("activation-link:{$user->id}")) {
            return $refusal;
        }

        $emailSent = $this->sendActivationEmail($user);

        if (!$emailSent) {
            $this->logAction($request, CoreLog::class, 'resend_activation_failed', 'User', "Resending activation e-mail failed: {$user->user_email}", $user->id, 'User');
            return response()->json(['message' => 'Sending the e-mail failed. Check the mail configuration and try again.'], 500);
        }

        $this->logAction($request, CoreLog::class, 'resend_activation', 'User', "Activation e-mail resent: {$user->user_email}", $user->id, 'User');

        return response()->json(['message' => 'The activation e-mail has been resent.']);
    }

    /**
     * @description Sends the account a link to set a new password itself (accounts audit AC-06,
     *   2026-11-29) - what an administrator does when someone forgot the password or should change
     *   it: nobody but the owner ever knows the password. The current password keeps working until
     *   the owner sets a new one (the link is valid 24 h, only the newest one).
     * @note Only for an account the caller may manage (403 ACCOUNT_ABOVE_YOU, a sysadmin account
     *   only a sysadmin); an account that was never activated gets the activation e-mail instead
     *   (422 ACCOUNT_NOT_ACTIVATED), a blocked one could not sign in anyway (422 ACCOUNT_BLOCKED);
     *   at most LINKS_MAX_PER_ACCOUNT links per account and hour (429 TOO_MANY_LINKS).
     * @param Request $request Request of the administrator.
     * @param string $id Id of the account.
     * @return JsonResponse 200 with a message.
     */
    public function sendPasswordReset(Request $request, string $id): JsonResponse
    {
        if (!ctype_digit($id)) {
            return response()->json(['message' => 'Invalid user ID.'], 422);
        }

        $user = User::findOrFail($id);

        // A sysadmin account only a sysadmin, any other only someone with all its permissions.
        if (!AccountAuthority::of($request)->mayManage($user)) {
            return $this->refuseAboveActor($request, $user, 'password_link');
        }
        if (!$user->activated_at || $user->user_password_hash === null) {
            return response()->json([
                'message' => 'The account has not been activated yet - send it the activation e-mail instead.',
                'error_code' => 'ACCOUNT_NOT_ACTIVATED',
            ], 422);
        }
        if ($user->is_blocked) {
            return response()->json([
                'message' => 'The account is blocked - it could not sign in even with a new password.',
                'error_code' => 'ACCOUNT_BLOCKED',
            ], 422);
        }
        if ($refusal = $this->refuseTooManyLinks("password-link:{$user->id}")) {
            return $refusal;
        }

        PasswordResetLink::send($user, true);

        $this->logAction($request, CoreLog::class, 'password_link_sent', 'User', "Link to a new password sent to: {$user->user_email}", $user->id, 'User');

        return response()->json(['message' => 'The link to a new password has been sent.']);
    }

    /**
     * @description Whether the acting user may assign the given role to a target
     * account - the SAME anti-privilege-escalation principle already applied to
     * explicit permission grants (see `applyExplicitPermissions()`), extended to
     * whole-role assignment: an actor may only hand out a role whose ENTIRE
     * permission set is already within their own effective permissions (role ∪
     * explicit - see `User::getPermissionsAttribute()`). Sysadmin is exempt, same
     * as everywhere else in this controller. Without this check, any account with
     * `core-administrators-update` could reassign a user (or, via `store()`, create
     * a new one) onto ANY role - including one with more permissions than the actor
     * themselves holds - a direct privilege-escalation path one level above the
     * explicit-permissions guard.
     */
    private function actorCanAssignRole(Request $request, int $roleId): bool
    {
        if ($this->actorIsSysadmin($request)) {
            return true;
        }

        $role = CoreRole::with('permissions')->findOrFail($roleId);

        $rolePermissionKeys = $role->permissions->pluck('permission_key')->all();
        $actorPermissionKeys = $request->user()->permissions ?? [];

        return empty(array_diff($rolePermissionKeys, $actorPermissionKeys));
    }

    /**
     * @description The role and the explicit permissions of an account as names - what the history
     *   of the account shows of its access (issue #82).
     * @param User $user The account.
     * @return array{roles: array<int, string>, permissions: array<int, string>}
     */
    private function accessOf(User $user): array
    {
        return [
            'roles'       => $user->roles()->pluck('role_name')->all(),
            'permissions' => $user->explicitPermissions()->pluck('permission_key')->all(),
        ];
    }

    /**
     * @description Writes a changed role / explicit permissions into the history of the account.
     * @param User $user The account.
     * @param array{roles: array<int, string>, permissions: array<int, string>} $before Access before (accessOf()).
     * @return void
     */
    private function noteAccessHistory(User $user, array $before): void
    {
        $after = $this->accessOf($user);
        RecordHistory::noteRelation($user, 'roles', $before['roles'], $after['roles']);
        RecordHistory::noteRelation($user, 'permissions', $before['permissions'], $after['permissions']);
        $sorted = fn (array $access) => array_map(function (array $names) { sort($names); return $names; }, $access);
        if ($sorted($after) !== $sorted($before)) {
            // its open tabs reload the permissions and the menu at once (instant updates)
            Realtime::signal('auth.permissions.changed', [], AdminAudience::users([$user->id]));
        }
    }

    /**
     * @description Applies an explicit-permission request (`permission_ids`) to a
     * user's `user_permissions` pivot, protected by an anti-privilege-escalation
     * guard.
     *
     * SECURITY: an actor may only grant or revoke explicit permissions that they
     * THEMSELVES effectively hold (role ∪ their own explicit grants) - see
     * `User::getPermissionsAttribute()`. Sysadmin is exempt, matching how
     * `CheckPermission` middleware already treats sysadmin everywhere else. Without
     * this guard, any account with `core-administrators-update` could hand out
     * permissions it does not itself possess - a direct privilege-escalation path -
     * so this check is not optional and cannot be skipped by the caller.
     *
     * Permissions the TARGET's role already grants are silently filtered out before
     * saving: explicit grants only make sense for permissions the role does NOT
     * already carry.
     *
     * Any existing explicit grant on the target that falls OUTSIDE the actor's own
     * authority (i.e. was granted earlier by someone with broader permissions, most
     * likely sysadmin) is left untouched - the actor can only add/remove within the
     * slice of permission-space they themselves control. (On a ROLE CHANGE, `update()`
     * empties the pivot BEFORE calling this method, so this only applies when the role
     * stays the same.)
     *
     * @param Request $request The current request (used for the acting user and audit log).
     * @param User $target The user whose explicit permissions are being updated.
     * @param array<int> $requestedPermissionIds Permission ids the caller wants the target to explicitly have.
     * @param int|null $targetRoleId The role_id the target will end up with, used to filter out redundant grants.
     * @param bool $logChange Write the "Explicit permissions updated" log row (only when a grant was
     *   added or removed - saving the form unchanged writes none; 2026-12-03). False for a new
     *   account: its "Created" row carries the count.
     * @return int Number of the active explicit grants after the change.
     */
    private function applyExplicitPermissions(Request $request, User $target, array $requestedPermissionIds, ?int $targetRoleId, bool $logChange = true): int
    {
        $actor = $request->user();
        $actorIsSysadmin = $this->actorIsSysadmin($request);

        // The set of permission ids the actor is allowed to touch. Sysadmin may touch
        // anything; everyone else is limited to permission keys they themselves
        // effectively hold.
        if ($actorIsSysadmin) {
            $allowedPermissionIds = CorePermission::pluck('id')->all();
        } else {
            $actorPermissionKeys = $actor->permissions ?? [];
            $allowedPermissionIds = CorePermission::whereIn('permission_key', $actorPermissionKeys)->pluck('id')->all();
        }

        // Permissions the target's role already carries - explicit grants for these
        // would be redundant, so they are filtered out rather than stored.
        $rolePermissionIds = $targetRoleId
            ? CoreRole::find($targetRoleId)?->permissions()->pluck('core_permissions.id')->all() ?? []
            : [];

        $requestedWithinAuthority = array_values(array_intersect($requestedPermissionIds, $allowedPermissionIds));
        $requestedFinal = array_values(array_diff($requestedWithinAuthority, $rolePermissionIds));

        $existingExplicitIds = array_map('intval', $target->explicitPermissions()->pluck('core_permissions.id')->all());
        $outsideActorAuthority = array_values(array_diff($existingExplicitIds, $allowedPermissionIds));

        // Final pivot state = (existing grants outside the actor's authority, left
        // untouched) UNION (whatever the actor is requesting, within their authority
        // and not already covered by the role).
        $finalIds = array_map('intval', array_values(array_unique(array_merge($outsideActorAuthority, $requestedFinal))));

        // Only the changes are written: a kept grant keeps who granted it (`granted_by`, accounts
        // audit AC-10) - a sync with pivot data would rewrite it to whoever saved the form last.
        $removed = array_values(array_diff($existingExplicitIds, $finalIds));
        $added = array_values(array_diff($finalIds, $existingExplicitIds));
        if ($removed) {
            $target->explicitPermissions()->detach($removed);
        }
        if ($added) {
            $target->explicitPermissions()->attach(array_fill_keys($added, ['granted_by' => $actor->id]));
        }

        if ($logChange && ($added || $removed)) {
            $this->logAction(
                $request,
                CoreLog::class,
                'update',
                'User',
                "Explicit permissions updated for: {$target->user_email} (+" . count($added) . ' / -' . count($removed) . ', ' . count($finalIds) . ' active grant(s))',
                $target->id,
                'User'
            );
        }

        return count($finalIds);
    }

    /**
     * @description Generates a new activation token and sends the e-mail. A send
     * failure must NEVER fail the request that creates/re-activates the user (hence
     * the try/catch), but the caller (store()/resendActivation()) gets the return
     * value and reflects it in the response - no silent failure, the admin sees a
     * warning in the UI and can use the row action "Activate" (visible only for
     * non-activated accounts).
     */
    private function sendActivationEmail(User $user): bool
    {
        $rawToken = AccountActivationToken::issueFor($user);
        try {
            Mail::to($user->user_email)->send(new AccountActivationMail($user, $rawToken));
            return true;
        } catch (\Throwable $e) {
            Log::error("Activation email failed for user {$user->id}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * @description Verifies that an e-mail (new account, or a changed login e-mail)
     * matches the e-mail access policy - the rules themselves live in
     * `CoreEmailAccessRule::isEmailAllowed()`, shared with the login check in
     * AuthController. Denials are recorded as a security event and in the audit log.
     * @param Request $request The current request (actor, IP, audit log).
     * @param string $email The e-mail to check.
     * @param string $action 'create' (store) or 'update' (login e-mail change).
     * @param int|null $targetId Id of the edited account ('update' only).
     * @return JsonResponse|null `null` = allowed, otherwise a ready-made 422 response to return.
     */
    private function assertEmailDomainAllowed(Request $request, string $email, string $action = 'create', ?int $targetId = null): ?JsonResponse
    {
        if (CoreEmailAccessRule::isEmailAllowed($email)) {
            return null;
        }

        $emailLower = strtolower(trim($email));
        $atPosition = strrpos($emailLower, '@');
        $domain = $atPosition !== false ? substr($emailLower, $atPosition + 1) : '';

        CoreSecurityEvent::record(
            "user_{$action}_domain_not_whitelisted",
            'warning',
            $request->ip(),
            CoreSecurityEvent::contextFromRequest($request, [
                'attempted_email'  => $emailLower,
                'attempted_domain' => $domain,
            ])
        );

        if ($action === 'create') {
            $this->logAction($request, CoreLog::class, 'create_denied', 'User', "Denied attempt to create an account with a non-whitelisted e-mail domain: {$emailLower}");
        } else {
            $this->logAction($request, CoreLog::class, 'update_denied', 'User', "Denied attempt to change a login e-mail to a non-whitelisted domain: {$emailLower}", $targetId, 'User');
        }

        // The domain is the caller's own input and the caller is an administrator, so
        // naming it here does not reveal the policy to an outsider.
        $purpose = $action === 'create' ? 'for creating new accounts' : 'as a login e-mail';

        return response()->json([
            'message' => "The e-mail domain \"{$domain}\" is not allowed {$purpose}. Contact sysadmin to add an exception.",
        ], 422);
    }

    /**
     * @description Sends PasswordChangedNotification to the account whose password
     * was just changed, protected by a per-target rate limiter against flooding the
     * recipient.
     */
    private function notifyPasswordChanged(Request $request, User $user): void
    {
        $notifyKey = 'password-change-notify:' . $user->id;

        if (RateLimiter::tooManyAttempts($notifyKey, self::PASSWORD_CHANGE_NOTIFY_MAX_ATTEMPTS)) {
            $this->logAction($request, CoreLog::class, 'password_notification_rate_limited', 'User', "Password-change notification suppressed (rate limit) for: {$user->user_email}", $user->id, 'User');
            return;
        }

        RateLimiter::hit($notifyKey, self::PASSWORD_CHANGE_NOTIFY_DECAY_SECONDS);

        try {
            Mail::to($user->user_email)->send(
                new PasswordChangedNotification($user, AppTime::display(now(), 'd.m.Y H:i T'))
            );
        } catch (\Throwable $e) {
            Log::error("Password changed notification failed for user {$user->id}: " . $e->getMessage());
        }
    }

    /**
     * @description First field of an own-account update that only an administrator may change.
     * @param array<string, mixed> $validated Validated request data.
     * @param User $user The own account (stored values).
     * @return string|null Name of the field; null = only self-service fields change. Values sent
     *   back unchanged are not a change.
     */
    private function changedAdminOnlyField(array $validated, User $user): ?string
    {
        foreach ($validated as $field => $value) {
            if (in_array($field, self::SELF_SERVICE_FIELDS, true)) {
                continue;
            }
            if ($field === 'permission_ids') {
                return $field;
            }
            $current = $field === 'role_id' ? $user->roles()->first()?->id : $user->getAttribute($field);
            $changed = $field === 'user_email'
                ? strcasecmp(trim((string) $value), (string) $current) !== 0
                : $value != $current;
            if ($changed) {
                return $field;
            }
        }

        return null;
    }

    /**
     * @description Announces a changed login e-mail to the previous and the new address (a failed
     *   delivery is logged, the change stays).
     * @param User $user Account with the new e-mail.
     * @param string $previousEmail Login e-mail before the change.
     * @return void
     */
    private function notifyEmailChanged(User $user, string $previousEmail): void
    {
        $changedAt = AppTime::display(now(), 'd.m.Y H:i T');
        foreach ([$previousEmail, (string) $user->user_email] as $address) {
            try {
                Mail::to($address)->send(new EmailChangedNotification($user, $previousEmail, $changedAt));
            } catch (\Throwable $e) {
                Log::error("E-mail changed notification failed for user {$user->id}: " . $e->getMessage());
            }
        }
    }

    /**
     * @description Refusal of an action on an account with a permission the actor does not have
     *   (AccountAuthority, AC-01) - logged as `<action>_denied`.
     * @param Request $request Request of the actor.
     * @param User $user Target account.
     * @param string $action Action for the log (update, delete, restore, resend_activation, password_link).
     * @return JsonResponse 403 ACCOUNT_ABOVE_YOU.
     */
    private function refuseAboveActor(Request $request, User $user, string $action): JsonResponse
    {
        $this->logAction($request, CoreLog::class, "{$action}_denied", 'User', "Denied {$action} of an account with permissions the actor does not have: {$user->user_email}", $user->id, 'User');

        return response()->json(['message' => AccountAuthority::MESSAGE, 'error_code' => AccountAuthority::ERROR_CODE], 403);
    }

    /**
     * @description Refusal of an e-mail that belongs to an account in the trash (AC-15) - the
     *   e-mail stays unique, so the account has to be restored or deleted there for good first.
     * @param string $email New login e-mail.
     * @return JsonResponse|null 422 EMAIL_IN_TRASH (`errors.user_email` too), null = not in the trash.
     */
    private function refuseEmailInTrash(string $email): ?JsonResponse
    {
        $inTrash = User::onlyTrashed()->where('user_email', User::normalizeEmail($email))->exists();
        if (!$inTrash) {
            return null;
        }

        $message = 'An account with this e-mail is in the trash - restore it, or delete it there for good first.';

        return response()->json(['message' => $message, 'error_code' => 'EMAIL_IN_TRASH', 'errors' => ['user_email' => [$message]]], 422);
    }

    /**
     * @description Limit of the e-mails with a link an administrator sends to one account (activation,
     *   new password): LINKS_MAX_PER_ACCOUNT per LINKS_DECAY_SECONDS - the recipient's mailbox is not
     *   flooded by repeated clicks or a script.
     * @param string $key Limiter key (kind + account id).
     * @return JsonResponse|null 429 TOO_MANY_LINKS, null = the link may be sent (counted).
     */
    private function refuseTooManyLinks(string $key): ?JsonResponse
    {
        if (RateLimiter::tooManyAttempts($key, self::LINKS_MAX_PER_ACCOUNT)) {
            return response()->json([
                'message' => 'Too many e-mails were sent to this account - try again in an hour.',
                'error_code' => 'TOO_MANY_LINKS',
                'retry_after' => RateLimiter::availableIn($key),
            ], 429);
        }
        RateLimiter::hit($key, self::LINKS_DECAY_SECONDS);

        return null;
    }

    /**
     * @description LIKE pattern "contains the text": `%`, `_` and `\` of the text are plain
     *   characters (a search for "_" does not match everything).
     * @param string $text Searched text (at most 100 characters are used).
     * @return string Pattern for `where(..., 'like', ...)`.
     */
    private static function likePattern(string $text): string
    {
        return '%' . addcslashes(mb_substr($text, 0, 100), '%_\\') . '%';
    }

    /**
     * @description Tells the owner that someone else switched off the 2FA of the account (AC-03);
     *   a failed delivery is logged, the change stays.
     * @param Request $request Request of the sysadmin (for the log).
     * @param User $user Account whose 2FA was switched off.
     * @return void
     */
    private function notifyTwoFactorDisabled(Request $request, User $user): void
    {
        $this->logAction($request, CoreLog::class, 'two_factor_disabled', 'User', "Two-factor authentication switched off by an administrator: {$user->user_email}", $user->id, 'User');
        try {
            Mail::to($user->user_email)->send(new TwoFactorDisabledNotification($user, AppTime::display(now(), 'd.m.Y H:i T')));
        } catch (\Throwable $e) {
            Log::error("Two-factor disabled notification failed for user {$user->id}: " . $e->getMessage());
        }
    }

    /**
     * @description Checks whether the logged-in user from the given request has the
     * sysadmin role.
     */
    private function actorIsSysadmin(Request $request): bool
    {
        return $request->user()
            ?->roles()
            ->where('role_name', self::SYSADMIN_ROLE_NAME)
            ->exists() ?? false;
    }

    /**
     * @description Checks whether the given role corresponds to the sysadmin role.
     */
    private function isSysadminRoleId(int $roleId): bool
    {
        return CoreRole::where('id', $roleId)
            ->where('role_name', self::SYSADMIN_ROLE_NAME)
            ->exists();
    }

    /**
     * @description Checks whether the given role forces 2FA - either because it is
     * sysadmin (hardcoded, see User::FORCED_2FA_ROLE_NAMES), or because sysadmin set
     * `forces_2fa=true` on a custom role (see CoreRole).
     */
    private function isRoleForced2fa(?int $roleId): bool
    {
        if (!$roleId) {
            return false;
        }

        $role = CoreRole::find($roleId);

        return $role !== null && (in_array($role->role_name, User::FORCED_2FA_ROLE_NAMES, true) || (bool) $role->forces_2fa);
    }
}
