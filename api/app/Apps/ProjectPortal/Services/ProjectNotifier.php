<?php
/**
 * @file ProjectNotifier.php
 * @path app/Apps/ProjectPortal/Services/ProjectNotifier.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mails of the client project portal, both directions:
 *   - notifyTeam(): client activity in a thread → the administrator of the thread (thread
 *     assignee), else of the project (project assignee), else every administrator who can answer
 *     the client (Project::assignableUsers()) - never the project's contact e-mail, which is the
 *     client's (PP-01, 2026-11). Without those who switched these e-mails off
 *     (ProjectPortalUserPreference, VP-16) and at most one e-mail per thread and recipient within
 *     TEAM_MAIL_COOLDOWN_SECONDS (a new thread always e-mails and starts the pause);
 *   - notifyThreadAssigned() / notifyApprovalDecided(): a thread assigned to an administrator,
 *     a client decision on an approval → the team;
 *   - sendAccess(): an invitation / a requested sign-in code → the client account (sent at once,
 *     not queued - the client waits for it); sendEmailConfirmation() → the NEW address the client
 *     typed (code + link), notifyEmailChanged() → the old address after the change (VP-09);
 *   - notifyClients(): a supplier reply or new thread / a checkpoint status change / a checkpoint
 *     due date change / an update / an approval request → every client account of the project that
 *     turned that kind on in the portal (ProjectAccount::NOTIFICATIONS, all off by default) and has
 *     an e-mail. Nothing goes out for a private project - its clients cannot sign in (PP-03).
 *   Queued; a failure to queue is reported and never breaks the request that caused it.
 * @note No message text is ever sent - only the thread subject / checkpoint title and a link.
 * @dependencies ProjectThreadActivityMail, ProjectClientUpdateMail, Mail (queue)
 */

namespace App\Apps\ProjectPortal\Services;

use App\Apps\ProjectPortal\Mail\ProjectAccessMail;
use App\Apps\ProjectPortal\Mail\ProjectClientUpdateMail;
use App\Apps\ProjectPortal\Mail\ProjectTeamNotificationMail;
use App\Apps\ProjectPortal\Mail\ProjectThreadActivityMail;
use App\Models\User;
use App\Apps\ProjectPortal\Models\Project;
use App\Apps\ProjectPortal\Models\ProjectApproval;
use App\Apps\ProjectPortal\Models\ProjectAccount;
use App\Apps\ProjectPortal\Models\ProjectLoginCode;
use App\Apps\ProjectPortal\Models\ProjectPortalUserPreference;
use App\Apps\ProjectPortal\Models\ProjectThread;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

class ProjectNotifier
{
    /** @description Pause between two e-mails about one thread to one team member (seconds). */
    public const TEAM_MAIL_COOLDOWN_SECONDS = 600;

    /**
     * @description Client activity in a thread (new thread / new message) → the team.
     * @param Project $project Project of the thread.
     * @param ProjectThread $thread The thread.
     * @param bool $isNewThread The client opened the thread (else wrote a message).
     * @return void
     */
    public function notifyTeam(Project $project, ProjectThread $thread, bool $isNewThread): void
    {
        foreach ($this->teamRecipients($project, $thread, 'notify_client_messages') as $recipient) {
            $key = 'project-portal:team-mail:' . $thread->id . ':' . hash('sha256', mb_strtolower($recipient));
            if ($isNewThread) {
                Cache::put($key, true, self::TEAM_MAIL_COOLDOWN_SECONDS);
            } elseif (!Cache::add($key, true, self::TEAM_MAIL_COOLDOWN_SECONDS)) {
                continue; // an e-mail about this thread went out a moment ago
            }
            $this->queueSafely($recipient, new ProjectThreadActivityMail($project, $thread, $isNewThread));
        }
    }

    /**
     * @description Who in the team hears about a matter: the thread's assignee, else the project's
     *   assignee, else every administrator who can answer the client (Project::assignableUsers()).
     *   Blocked accounts and accounts without an e-mail are skipped. The project's contact e-mail
     *   is the client's and never gets a team e-mail.
     * @param Project $project Project.
     * @param ProjectThread|null $thread Thread, if the matter belongs to one.
     * @param string|null $switch ProjectPortalUserPreference switch of the e-mail - users who turned
     *   it off are left out (null = everybody, e.g. for a direct assignment).
     * @return list<string> E-mail addresses (unique).
     */
    public function teamRecipients(Project $project, ?ProjectThread $thread = null, ?string $switch = null): array
    {
        $users = null;
        foreach ([$thread?->assignee, $project->assignee] as $user) {
            if ($user && !$user->is_blocked && !empty($user->user_email)) {
                $users = collect([$user]);
                break;
            }
        }
        $users ??= Project::assignableUsers()->whereNotNull('user_email')->where('user_email', '!=', '')->get();

        // Those who switched the e-mail off are left out - nobody else gets it instead (VP-16).
        if ($switch !== null) {
            $off = ProjectPortalUserPreference::usersWithout($users->pluck('id')->map(fn ($id) => (int) $id)->all(), $switch);
            $users = $users->reject(fn (User $user) => in_array((int) $user->id, $off, true));
        }

        return $users->pluck('user_email')->unique()->values()->all();
    }

    /**
     * @description A thread was assigned to an administrator by a colleague → e-mail to them (not
     *   when they assigned it to themselves, nor to a blocked account).
     * @param Project $project Project of the thread.
     * @param ProjectThread $thread The thread.
     * @param User $assignee New assignee.
     * @param User|null $by Who assigned it.
     * @return bool Whether an e-mail was queued.
     */
    public function notifyThreadAssigned(Project $project, ProjectThread $thread, User $assignee, ?User $by): bool
    {
        if (($by && $by->id === $assignee->id) || $assignee->is_blocked || empty($assignee->user_email)) {
            return false;
        }

        return $this->queueSafely($assignee->user_email,
            new ProjectTeamNotificationMail($project, ProjectTeamNotificationMail::KIND_THREAD_ASSIGNED, $thread->subject, $by?->full_name));
    }

    /**
     * @description The client decided on an approval → e-mail to the team (teamRecipients()).
     * @param Project $project Project.
     * @param ProjectApproval $approval The approval.
     * @param string $decision approved | changes_requested.
     * @return bool Whether an e-mail was queued.
     */
    public function notifyApprovalDecided(Project $project, ProjectApproval $approval, string $decision): bool
    {
        $queued = false;
        foreach ($this->teamRecipients($project, null, 'notify_approval_decisions') as $recipient) {
            $queued = $this->queueSafely($recipient,
                new ProjectTeamNotificationMail($project, ProjectTeamNotificationMail::KIND_APPROVAL_DECIDED, $approval->title, $decision)) || $queued;
        }

        return $queued;
    }

    /**
     * @description Sends an access e-mail (invitation / sign-in code) at once.
     * @param Project $project Project of the portal.
     * @param ProjectAccount $account Recipient account (must have an e-mail).
     * @param string $kind ProjectAccessMail::KIND_*.
     * @param array{code: string|null, link: string} $issued Plaintext code / link (ProjectLoginCode::issue()).
     * @param int $validMinutes Validity.
     * @return bool Whether the e-mail was handed over to the mailer.
     */
    public function sendAccess(Project $project, ProjectAccount $account, string $kind, array $issued, int $validMinutes): bool
    {
        if (!$account->hasEmail()) {
            return false;
        }
        try {
            Mail::to($account->email)->send(new ProjectAccessMail($project, $account, $kind, $issued['link'], $issued['code'], $validMinutes));

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * @description Code + link confirming a new address the client typed → THAT new address (sent
     *   at once - the client waits for it; the address in use does not change before, VP-09).
     * @param Project $project Project of the portal.
     * @param ProjectAccount $account Account with `pending_email`.
     * @param array{code: string|null, link: string} $issued ProjectLoginCode::issue() of PURPOSE_EMAIL.
     * @return bool The e-mail was handed to the mailer.
     */
    public function sendEmailConfirmation(Project $project, ProjectAccount $account, array $issued): bool
    {
        if (empty($account->pending_email)) {
            return false;
        }
        try {
            Mail::to($account->pending_email)->send(new ProjectAccessMail($project, $account, ProjectAccessMail::KIND_EMAIL_CHANGE,
                $issued['link'], $issued['code'], ProjectLoginCode::EMAIL_TTL_MINUTES));

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * @description Notice to the previous address that the address was changed (the new one only
     *   masked) - a change the client did not make is noticed (VP-09).
     * @param Project $project Project of the portal.
     * @param ProjectAccount $account Account with the new address already in use.
     * @param string $oldEmail Previous address.
     * @return bool Queued.
     */
    public function notifyEmailChanged(Project $project, ProjectAccount $account, string $oldEmail): bool
    {
        return $this->queueSafely($oldEmail, new ProjectAccessMail($project, $account, ProjectAccessMail::KIND_EMAIL_CHANGED,
            '', null, 0, self::maskEmail((string) $account->email)));
    }

    /**
     * @description An address with most of the local part hidden (`j***@acme.cz`).
     * @param string $email Address.
     * @return string
     */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1) . '***' . ($domain !== '' ? '@' . $domain : '');
    }

    /**
     * @description Queues an e-mail; a failure is reported, never thrown.
     * @param string $to Recipient.
     * @param \Illuminate\Mail\Mailable $mail E-mail.
     * @return bool
     */
    private function queueSafely(string $to, \Illuminate\Mail\Mailable $mail): bool
    {
        try {
            Mail::to($to)->queue($mail);

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * @description A change for the client → every client account of the project that turned this
     *   kind of notification on and has an e-mail. Nothing for a private project (its clients
     *   cannot sign in, so the link of the e-mail would lead nowhere).
     * @param Project $project Project of the change.
     * @param string $kind ProjectClientUpdateMail::KIND_* (reply, thread, checkpoint, checkpoint_date, update, approval).
     * @param string $itemTitle Thread subject / checkpoint title.
     * @param string|null $status New checkpoint status (KIND_CHECKPOINT).
     * @param string|null $dueDate New due date, null = removed (KIND_CHECKPOINT_DATE).
     * @return int Number of queued e-mails.
     */
    public function notifyClients(Project $project, string $kind, string $itemTitle, ?string $status = null, ?string $dueDate = null): int
    {
        $column = ProjectAccount::NOTIFICATIONS[ProjectClientUpdateMail::PREFERENCES[$kind] ?? $kind] ?? null;
        if ($column === null || $project->visibility !== 'public') {
            return 0;
        }
        $accounts = $project->accounts()->where($column, true)->whereNotNull('email')->where('email', '!=', '')->get();
        $queued = 0;

        foreach ($accounts as $account) {
            try {
                Mail::to($account->email)->queue(new ProjectClientUpdateMail($project, $account, $kind, $itemTitle, $status, $dueDate));
                $queued++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $queued;
    }
}
