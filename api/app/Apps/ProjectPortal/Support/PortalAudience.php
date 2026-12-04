<?php
/**
 * @file PortalAudience.php
 * @path app/Apps/ProjectPortal/Support/PortalAudience.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Client sessions of the project portal that receive a signal of the instant updates
 *   (backlog B-02): the live sessions (ProjectSession - not expired, not older than MAX_AGE_DAYS)
 *   of ONE project, or of one account. A client never receives anything of another project; the
 *   channel of a session is `private-portal.<hash>` (RealtimeChannels, scope SCOPE).
 * @usage PortalAudience::project($projectId), PortalAudience::account($accountId),
 *   PortalAudience::session($sessionId)
 * @dependencies ProjectSession, RealtimeChannels, Audience
 */

namespace App\Apps\ProjectPortal\Support;

use App\Apps\ProjectPortal\Models\ProjectSession;
use App\Support\Realtime\Audience;
use App\Support\Realtime\RealtimeChannels;

final class PortalAudience implements Audience
{
    /** @description Scope of the channels of the portal sessions. */
    public const SCOPE = 'portal';

    /**
     * @param string $column Column of ProjectSession the audience is chosen by.
     * @param int $id Its value.
     */
    private function __construct(private readonly string $column, private readonly int $id)
    {
    }

    /**
     * @description Every live session of the accounts of a project.
     * @param int $projectId Project.
     * @return self
     */
    public static function project(int $projectId): self
    {
        return new self('project_id', $projectId);
    }

    /**
     * @description Every live session of one account.
     * @param int $accountId Account.
     * @return self
     */
    public static function account(int $accountId): self
    {
        return new self('account_id', $accountId);
    }

    /**
     * @description One client session - its other tabs in the same browser (a logout there).
     * @param int $sessionId ProjectSession id.
     * @return self
     */
    public static function session(int $sessionId): self
    {
        return new self('id', $sessionId);
    }

    /**
     * @description Channel of one session.
     * @param ProjectSession|int $session Session (or its id).
     * @return string
     */
    public static function channelOf(ProjectSession|int $session): string
    {
        return RealtimeChannels::forSession(self::SCOPE, $session instanceof ProjectSession ? (int) $session->id : $session);
    }

    /** @description See Audience::channels(). */
    public function channels(): array
    {
        return ProjectSession::query()
            ->where($this->column, $this->id)
            ->where('expires_at', '>', now())
            ->where('created_at', '>', now()->subDays(ProjectSession::MAX_AGE_DAYS))
            ->pluck('id')
            ->map(fn ($id) => self::channelOf((int) $id))
            ->values()
            ->all();
    }
}
