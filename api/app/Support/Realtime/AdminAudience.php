<?php
/**
 * @file AdminAudience.php
 * @path app/Support/Realtime/AdminAudience.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Admin sessions that receive a signal, chosen with the rules of the API: the view
 *   permission of the page AND the tab permission of its application (the sysadmin role sees
 *   all) - the same as NotificationContext::can(). A session = a live refresh token family
 *   (UserSessions); access tokens without a family (older logins) have no channel and keep the
 *   polling.
 * @usage
 *   AdminAudience::permission('project-portal-projects-view', 'project-portal')
 *   AdminAudience::app('shop')           // anybody with the tab of the application
 *   AdminAudience::everyone()            // every signed-in admin
 *   AdminAudience::users([3, 7])         // all sessions of these accounts (also blocked / deleted)
 *   AdminAudience::sessionsOf($user, $exceptFamily)
 * @dependencies RefreshToken, User (roles, permissions), AppRegistry, RealtimeChannels
 */

namespace App\Support\Realtime;

use App\Models\RefreshToken;
use App\Models\User;
use App\Support\Apps\AppRegistry;
use Closure;

final class AdminAudience implements Audience
{
    /** @description Name of the role that sees everything. */
    public const SYSADMIN_ROLE = 'sysadmin';

    /**
     * @param array<int, int>|null $userIds Only these accounts (null = all).
     * @param Closure(User): bool $allows Whether the account may receive the signal.
     * @param string|null $exceptFamily Session left out (the one making the change).
     * @param bool $personal Signals of the accounts themselves (their sessions, permissions): no
     *   permission is needed and a blocked / deleted account still gets them - "your session
     *   ended" must reach exactly the account that is being blocked.
     */
    private function __construct(
        private readonly ?array $userIds,
        private readonly Closure $allows,
        private readonly ?string $exceptFamily = null,
        private readonly bool $personal = false,
    ) {
    }

    /**
     * @description Admins who may open a page: its view permission and the tab of its application.
     * @param string $permission View permission of the page.
     * @param string|null $app Application of the page (null = a page of the core).
     * @return self
     */
    public static function permission(string $permission, ?string $app = null): self
    {
        $tab = $app === null ? null : AppRegistry::app($app)?->tabPermission();
        if ($app !== null && $tab === null) {
            // a switched-off / removed application has no audience
            return new self([], fn () => false);
        }

        return new self(null, function (User $user) use ($permission, $tab) {
            $granted = $user->permissions;

            return in_array($permission, $granted, true) && ($tab === null || in_array($tab, $granted, true));
        });
    }

    /**
     * @description Admins with the tab of an application (any of its pages).
     * @param string $app Application id.
     * @return self
     */
    public static function app(string $app): self
    {
        $tab = AppRegistry::app($app)?->tabPermission();
        if ($tab === null) {
            return new self([], fn () => false);
        }

        return new self(null, fn (User $user) => in_array($tab, $user->permissions, true));
    }

    /**
     * @description Only the sysadmins (parts open to the sysadmin role alone, e.g. Stav systému).
     * @return self
     */
    public static function sysadmins(): self
    {
        return new self(null, fn () => false);
    }

    /**
     * @description Every signed-in admin (each one then loads only what the API gives it).
     * @return self
     */
    public static function everyone(): self
    {
        return new self(null, fn () => true);
    }

    /**
     * @description All sessions of some accounts.
     * @param array<int, int> $userIds Accounts.
     * @return self
     */
    public static function users(array $userIds): self
    {
        return new self(array_values(array_map('intval', $userIds)), fn () => true, null, true);
    }

    /**
     * @description All sessions of one account, optionally without one of them.
     * @param User|int $user Account.
     * @param string|null $exceptFamily Family of the session to leave out.
     * @return self
     */
    public static function sessionsOf(User|int $user, ?string $exceptFamily = null): self
    {
        return new self([$user instanceof User ? (int) $user->id : $user], fn () => true, $exceptFamily, true);
    }

    /** @description See Audience::channels(). */
    public function channels(): array
    {
        if ($this->userIds === []) {
            return [];
        }
        $now = now();
        $families = RefreshToken::query()
            ->whereNull('rotated_at')
            ->whereNotNull('family')
            ->where('expires_at', '>', $now)
            ->where(fn ($query) => $query->whereNull('session_expires_at')->orWhere('session_expires_at', '>', $now))
            ->when($this->userIds !== null, fn ($query) => $query->whereIn('user_id', $this->userIds))
            ->when($this->exceptFamily !== null, fn ($query) => $query->where('family', '!=', $this->exceptFamily))
            ->get(['user_id', 'family']);
        if ($families->isEmpty()) {
            return [];
        }
        if ($this->personal) {
            return array_values(array_unique($families
                ->map(fn ($row) => RealtimeChannels::forSession(RealtimeChannels::ADMIN, (string) $row->family))
                ->all()));
        }

        $users = User::with(['roles.permissions', 'explicitPermissions'])
            ->whereIn('id', $families->pluck('user_id')->unique()->all())
            ->get()
            ->keyBy('id');
        $channels = [];
        foreach ($families as $row) {
            $user = $users->get($row->user_id);
            if ($user === null || $user->is_blocked) {
                continue;
            }
            $sysadmin = $user->roles->contains('role_name', self::SYSADMIN_ROLE);
            if ($sysadmin || ($this->allows)($user)) {
                $channels[] = RealtimeChannels::forSession(RealtimeChannels::ADMIN, (string) $row->family);
            }
        }

        return array_values(array_unique($channels));
    }
}
