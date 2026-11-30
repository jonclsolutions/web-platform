<?php

/**
 * @file AccountAuthority.php
 * @path app/Support/Auth/AccountAuthority.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Who may manage which admin account (accounts audit AC-01, 2026-11-29): the same
 *   principle as giving out roles and extra permissions ("never more than you have yourself"),
 *   applied to the TARGET account as well. A manager may change, block, delete, restore, send links
 *   to or change the photo of an account only when every permission of that account is one of
 *   their own - an account with more permissions (a superior) is read-only for them. The own
 *   account is always the actor's own (its own rules apply: own role, own deletion); a sysadmin
 *   manages every account, a sysadmin account is managed only by a sysadmin.
 * @usage `AccountAuthority::of($request)->mayManage($target)` - one instance per request keeps
 *   the actor's permissions (a list of accounts asks once per row).
 * @dependencies User (roles, explicitPermissions, `permissions` = role ∪ explicit).
 */

namespace App\Support\Auth;

use App\Models\User;
use Illuminate\Http\Request;

final class AccountAuthority
{
    /** Role with every permission - see UserController::SYSADMIN_ROLE_NAME. */
    public const SYSADMIN_ROLE_NAME = 'sysadmin';

    /** Key of the instance in the attributes of the request (one per request). */
    private const REQUEST_ATTRIBUTE = 'account_authority';

    /** Error code of a refusal - the admin shows its own text (data-handler `codes`). */
    public const ERROR_CODE = 'ACCOUNT_ABOVE_YOU';

    /** Message of a refusal (the API speaks English, the admin translates the code). */
    public const MESSAGE = 'This account has permissions you do not have yourself - only a sysadmin or an account with all of them may manage it.';

    /** @var array<string, true> Permission keys of the actor (as a set). */
    private array $actorPermissions;

    private bool $actorIsSysadmin;

    private function __construct(private readonly User $actor)
    {
        $this->actorIsSysadmin = self::isSysadmin($actor);
        $this->actorPermissions = array_fill_keys($actor->permissions ?? [], true);
    }

    /**
     * @description The authority of the signed-in account of the request (created once per request).
     * @param Request $request Current request (signed in).
     * @return self
     */
    public static function of(Request $request): self
    {
        $cached = $request->attributes->get(self::REQUEST_ATTRIBUTE);
        if ($cached instanceof self && $cached->actor->is($request->user())) {
            return $cached;
        }

        $authority = new self($request->user());
        $request->attributes->set(self::REQUEST_ATTRIBUTE, $authority);

        return $authority;
    }

    /**
     * @description Whether the account has the sysadmin role (uses the loaded roles when there are).
     * @param User $user Account.
     * @return bool
     */
    public static function isSysadmin(User $user): bool
    {
        return $user->relationLoaded('roles')
            ? $user->roles->contains('role_name', self::SYSADMIN_ROLE_NAME)
            : $user->roles()->where('role_name', self::SYSADMIN_ROLE_NAME)->exists();
    }

    /**
     * @description Whether the actor may manage the account (see the file header).
     * @param User $target Account to change / delete / restore / send a link to.
     * @return bool True for the own account, for a sysadmin actor and for an account whose every
     *   permission the actor has too; false for a sysadmin account managed by a non-sysadmin.
     */
    public function mayManage(User $target): bool
    {
        if ((int) $target->id === (int) $this->actor->id || $this->actorIsSysadmin) {
            return true;
        }
        if (self::isSysadmin($target)) {
            return false;
        }

        foreach ($target->permissions ?? [] as $permission) {
            if (!isset($this->actorPermissions[$permission])) {
                return false;
            }
        }

        return true;
    }

    /** @description Whether the actor is a sysadmin. */
    public function actorIsSysadmin(): bool
    {
        return $this->actorIsSysadmin;
    }
}
