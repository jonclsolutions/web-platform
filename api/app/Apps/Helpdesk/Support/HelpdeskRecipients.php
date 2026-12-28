<?php
/**
 * @file HelpdeskRecipients.php
 * @path app/Apps/Helpdesk/Support/HelpdeskRecipients.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The own choice of an account to get e-mails about the reports (a new one, an answer of
 *   a client) and who gets them now: activated, not blocked, allowed by the e-mail policy and by the
 *   permissions of the page Hlášení.
 * @note A failed e-mail is reported, it never refuses the report of the client.
 * @dependencies HelpdeskRecipient, HelpdeskTeamMail, CoreEmailAccessRule, User.
 */

namespace App\Apps\Helpdesk\Support;

use App\Apps\Helpdesk\Mail\HelpdeskTeamMail;
use App\Apps\Helpdesk\Models\HelpdeskRecipient;
use App\Apps\Helpdesk\Models\HelpdeskTicket;
use App\Models\Core\CoreEmailAccessRule;
use App\Models\User;
use App\Support\Auth\AccountAuthority;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

final class HelpdeskRecipients
{
    /** @description Permissions of the page the e-mail leads to. */
    private const PERMISSIONS = ['view-helpdesk', 'helpdesk-tickets-view'];

    /**
     * @param int $userId Account.
     * @return bool Whether it switched the e-mails on.
     */
    public static function isOn(int $userId): bool
    {
        return HelpdeskRecipient::query()->where('user_id', $userId)->exists();
    }

    /**
     * @param int $userId Account.
     * @param bool $on On.
     * @return bool Whether the choice changed.
     */
    public static function set(int $userId, bool $on): bool
    {
        if (self::isOn($userId) === $on) {
            return false;
        }
        $on ? HelpdeskRecipient::query()->firstOrCreate(['user_id' => $userId]) : HelpdeskRecipient::query()->where('user_id', $userId)->delete();

        return true;
    }

    /**
     * @description Accounts that get the e-mails now (see the header).
     * @return Collection<int, User>
     */
    public static function recipients(): Collection
    {
        $allowed = CoreEmailAccessRule::policyChecker();

        return User::query()->with(['roles.permissions', 'explicitPermissions'])
            ->whereIn('id', HelpdeskRecipient::query()->select('user_id'))
            ->where('is_blocked', false)->whereNotNull('activated_at')->whereNotNull('user_email')->where('user_email', '!=', '')
            ->orderBy('id')->get()
            ->filter(fn (User $user) => $allowed((string) $user->user_email)
                && (AccountAuthority::isSysadmin($user) || array_diff(self::PERMISSIONS, $user->permissions) === []))
            ->values();
    }

    /**
     * @description Announces a new report or an answer of the client.
     * @param HelpdeskTicket $ticket The report.
     * @param bool $isAnswer An answer in an existing report.
     * @return void
     */
    public static function announce(HelpdeskTicket $ticket, bool $isAnswer): void
    {
        foreach (self::recipients() as $user) {
            try {
                Mail::to((string) $user->user_email)->queue(new HelpdeskTeamMail($ticket, $isAnswer));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
