<?php
/**
 * @file HelpdeskRetentionSource.php
 * @path app/Apps/Helpdesk/Services/HelpdeskRetentionSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Retention of the Helpdesk (Core → Uchovávání dat): a resolved report is deleted with
 *   its messages and files 2 years after the solution (default); the audit log goes with the other
 *   logs; the expired entries of the public page always.
 * @dependencies RetentionSource, HelpdeskTickets, HelpdeskLog, HelpdeskSession.
 */

namespace App\Apps\Helpdesk\Services;

use App\Apps\Helpdesk\Models\HelpdeskLog;
use App\Apps\Helpdesk\Models\HelpdeskSession;
use App\Apps\Helpdesk\Models\HelpdeskTicket;
use App\Apps\Helpdesk\Support\HelpdeskTickets;
use App\Services\Retention\RetentionSource;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

final class HelpdeskRetentionSource implements RetentionSource
{
    /** @description Data key of the resolved reports. */
    public const TICKETS = 'helpdesk_tickets';

    /** @description Default period of the reports (days after the solution). */
    public const DEFAULT_DAYS = 730;

    /** @description See RetentionSource::defaults(). */
    public function defaults(): array
    {
        return [self::TICKETS => self::DEFAULT_DAYS];
    }

    /**
     * @description See RetentionSource::purge() - a report not resolved is never deleted.
     * @param string $key helpdesk_tickets.
     * @param Carbon $cutoff
     * @return int Number of deleted reports.
     */
    public function purge(string $key, Carbon $cutoff): int
    {
        if ($key !== self::TICKETS) {
            throw new InvalidArgumentException("Unknown helpdesk retention key: {$key}");
        }
        $deleted = 0;
        HelpdeskTicket::query()->where('status', HelpdeskTicket::STATUS_RESOLVED)->where('resolved_at', '<', $cutoff)
            ->eachById(function (HelpdeskTicket $ticket) use (&$deleted) {
                (new HelpdeskTickets())->delete($ticket);
                $deleted++;
            });

        return $deleted;
    }

    /** @description See RetentionSource::auditLogModels(). */
    public function auditLogModels(): array
    {
        return [HelpdeskLog::class];
    }

    /** @description See RetentionSource::cleanUp(). */
    public function cleanUp(): array
    {
        return [
            // links not opened and entries over - kept no longer than they work
            'expired_helpdesk_sessions' => HelpdeskSession::where('expires_at', '<', Carbon::now())->delete(),
        ];
    }
}
