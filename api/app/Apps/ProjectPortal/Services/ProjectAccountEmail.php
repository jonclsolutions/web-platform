<?php
/**
 * @file ProjectAccountEmail.php
 * @path app/Apps/ProjectPortal/Services/ProjectAccountEmail.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Change of the e-mail of a client account by the client itself (audit of the public
 *   part 2026-11, VP-09). A typo must never send the portal's sign-in codes and links to a
 *   stranger, so:
 *   - request(): the new address waits in `pending_email`; a code + link (ProjectLoginCode
 *     PURPOSE_EMAIL, valid 24 h) go to THAT address; the address in use does not change. When the
 *     e-mail cannot be sent, nothing waits (the previous state is restored);
 *   - confirm(): the code typed in "My account" or the link of the e-mail moves the waiting
 *     address into `email` (proven at once) and tells the previous address about the change;
 *   - cancel(): the waiting address and its codes are dropped.
 *   Removing the address (no e-mail at all) needs no confirmation - nothing is sent anywhere.
 * @security The confirmation link is no sign-in link (ProjectLoginCode::SIGN_IN_PURPOSES); requests
 *   per account are limited like the sign-in codes (MAX_REQUESTS_PER_HOUR).
 * @dependencies ProjectLoginCode, ProjectNotifier
 */

namespace App\Apps\ProjectPortal\Services;

use App\Apps\ProjectPortal\Models\Project;
use App\Apps\ProjectPortal\Models\ProjectAccount;
use App\Apps\ProjectPortal\Models\ProjectLoginCode;

class ProjectAccountEmail
{
    /** @description Error code: too many requests of the account within an hour. */
    public const LIMIT = 'EMAIL_CHANGE_LIMIT';

    /** @description Error code: the confirmation e-mail could not be sent. */
    public const SEND_FAILED = 'EMAIL_SEND_FAILED';

    /**
     * @param ProjectNotifier $notifier Sends the confirmation and the notice.
     */
    public function __construct(private readonly ProjectNotifier $notifier) {}

    /**
     * @description Starts (or repeats) the change: the address waits, the code + link go to it.
     * @param Project $project Project of the portal.
     * @param ProjectAccount $account Signed-in account.
     * @param string $email New address (validated).
     * @param string|null $ip Address of the request (kept with the code).
     * @return string|null Null when sent, else LIMIT | SEND_FAILED.
     */
    public function request(Project $project, ProjectAccount $account, string $email, ?string $ip): ?string
    {
        $recent = $account->loginCodes()->where('purpose', ProjectLoginCode::PURPOSE_EMAIL)
            ->where('created_at', '>', now()->subHour())->count();
        if ($recent >= ProjectLoginCode::MAX_REQUESTS_PER_HOUR) {
            return self::LIMIT;
        }

        $previous = ['pending_email' => $account->pending_email, 'pending_email_requested_at' => $account->pending_email_requested_at];
        $account->forceFill(['pending_email' => $email, 'pending_email_requested_at' => now()])->save();
        $issued = ProjectLoginCode::issue($account, ProjectLoginCode::PURPOSE_EMAIL, $ip);

        if (!$this->notifier->sendEmailConfirmation($project, $account, $issued)) {
            $this->expireCodes($account);
            $account->forceFill($previous)->save();

            return self::SEND_FAILED;
        }

        return null;
    }

    /**
     * @description Moves the waiting address into use (proven) and tells the previous address.
     * @param Project $project Project of the portal.
     * @param ProjectAccount $account Account with `pending_email`.
     * @param ProjectLoginCode $code The matching code / link (spent here).
     * @return void
     */
    public function confirm(Project $project, ProjectAccount $account, ProjectLoginCode $code): void
    {
        $old = $account->email;
        $code->consume();
        $account->forceFill([
            'email'                      => $account->pending_email,
            'email_verified_at'          => now(),
            'pending_email'              => null,
            'pending_email_requested_at' => null,
        ])->save();

        if (!empty($old) && mb_strtolower($old) !== mb_strtolower((string) $account->email)) {
            $this->notifier->notifyEmailChanged($project, $account, $old);
        }
    }

    /**
     * @description Drops the waiting address and its unused codes.
     * @param ProjectAccount $account Account.
     * @return void
     */
    public function cancel(ProjectAccount $account): void
    {
        $this->expireCodes($account);
        $account->forceFill(['pending_email' => null, 'pending_email_requested_at' => null])->save();
    }

    /**
     * @description Unused confirmation codes of the account stop working.
     * @param ProjectAccount $account Account.
     * @return void
     */
    private function expireCodes(ProjectAccount $account): void
    {
        ProjectLoginCode::where('account_id', $account->id)->where('purpose', ProjectLoginCode::PURPOSE_EMAIL)
            ->whereNull('used_at')->where('expires_at', '>', now())->update(['expires_at' => now()->subSecond()]);
    }
}
