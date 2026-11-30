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
 *     client's (PP-01, 2026-11);
 *   - notifyThreadAssigned() / notifyApprovalDecided(): a thread assigned to an administrator,
 *     a client decision on an approval → the team;
 *   - sendAccess(): an invitation / a requested sign-in code → the client account (sent at once,
 *     not queued - the client waits for it);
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
use App\Apps\ProjectPortal\Models\ProjectThread;
use Illuminate\Support\Facades\Mail;

class ProjectNotifier
{
    /**
     * @description Client activity in a thread (new thread / new message) → the team.
     * @param Project $project Project of the thread.
     * @param ProjectThread $thread The thread.
     * @param bool $isNewThread The client opened the thread (else wrote a message).
     * @return void
     */
    public function notifyTeam(Project $project, ProjectThread $thread, bool $isNewThread): void
    {
        foreach ($this->teamRecipients($project, $thread) as $recipient) {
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
     * @return list<string> E-mail addresses (unique).
     */
    public function teamRecipients(Project $project, ?ProjectThread $thread = null): array
    {
        foreach ([$thread?->assignee, $project->assignee] as $user) {
            if ($user && !$user->is_blocked && !empty($user->user_email)) {
                return [$user->user_email];
            }
        }

        return Project::assignableUsers()->whereNotNull('user_email')->where('user_email', '!=', '')
            ->pluck('user_email')->unique()->values()->all();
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
        foreach ($this->teamRecipients($project) as $recipient) {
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
