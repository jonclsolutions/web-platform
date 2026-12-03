<?php
/**
 * @file AgendaContext.php
 * @path app/Services/Agenda/AgendaContext.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description What an AgendaSource gets from the admin calendar: the permission check of the
 * signed-in user for its module (view permission of the page AND the tab permission of the
 * module, the sysadmin role sees everything) and builders of the calendar entries in the shape
 * the admin page expects (only ids, short names and dates - never personal details).
 * @note Days are the days of the person (X-Timezone, issue #86): the range of the calendar comes
 *   as times of that zone; a moment of the database (UTC) becomes its day by local(), a column of a
 *   date only is a day as it is.
 * @dependencies App\Support\Time\AppTime
 */

namespace App\Services\Agenda;

use App\Support\Time\AppTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

final class AgendaContext
{
    /** @description Most events of one kind in one answer (protection against huge answers). */
    public const MAX_EVENTS_PER_SOURCE = 300;

    /** @description Neutral icons of the calendar entries (the admin page draws these, nothing app-specific). */
    public const ICONS = ['clock', 'tag', 'flag', 'phone', 'link', 'user', 'bell', 'cart', 'box', 'mail', 'shield'];

    /**
     * @param string $module Module of the entries ('core' or an application id).
     * @param string $tabPermission Tab permission of the module.
     * @param array<int, string>|null $permissions Permission keys of the user (null = sysadmin).
     */
    public function __construct(
        private readonly string $module,
        private readonly string $tabPermission,
        private readonly ?array $permissions,
    ) {
    }

    /**
     * @description Module of the entries.
     * @return string
     */
    public function module(): string
    {
        return $this->module;
    }

    /**
     * @description A moment of the database (UTC) as a time of the person - its day is the day of
     *   the calendar (a coupon starting 1. 12. 00:00 Prague = 30. 11. 23:00 UTC is on 1. 12.).
     * @param Carbon|string $moment Stored moment.
     * @return Carbon
     */
    public function local(Carbon|string $moment): Carbon
    {
        return ($moment instanceof Carbon ? $moment->copy() : Carbon::parse($moment, 'UTC'))->setTimezone(AppTime::zone());
    }

    /**
     * @description Today of the person ("Y-m-d").
     * @return string
     */
    public function today(): string
    {
        return AppTime::today();
    }

    /**
     * @description May the user see entries of the admin page with this view permission?
     * @param string $permission View permission key of the page.
     * @return bool
     */
    public function can(string $permission): bool
    {
        return $this->permissions === null
            || (in_array($this->tabPermission, $this->permissions, true) && in_array($permission, $this->permissions, true));
    }

    /**
     * @description One dated event.
     * @param string $type Kind of the event (translated by the admin page).
     * @param string $id Id of the record (unique within the kind).
     * @param Carbon $date Day of the event (a moment: local() first; a date column as it is).
     * @param string $subject Short name shown in the calendar.
     * @param string $link Admin page of the record.
     * @param string $severity info | warning | danger.
     * @param string $icon Neutral icon key drawn by the calendar (ICONS) - the core page knows no
     *   kinds of the applications, the kind brings its icon.
     * @param int|string|null $recordId Record to open: `?record=ID` is added to the link (the admin
     *   page opens the record itself, not only its list).
     * @return array{id: string, type: string, module: string, date: string, subject: string, link: string, severity: string, icon: string}
     */
    public function event(string $type, string $id, Carbon $date, string $subject, string $link, string $severity = 'info', string $icon = 'clock', int|string|null $recordId = null): array
    {
        if ($recordId !== null && $recordId !== '') {
            $link .= (str_contains($link, '?') ? '&' : '?') . 'record=' . rawurlencode((string) $recordId);
        }

        return [
            'id' => "{$type}-{$id}", 'type' => $type, 'module' => $this->module, 'date' => $date->toDateString(),
            'subject' => $subject, 'link' => $link, 'severity' => $severity,
            'icon' => in_array($icon, self::ICONS, true) ? $icon : 'clock',
        ];
    }

    /**
     * @description One kind of open work - counted; null when there is none.
     * @param string $type Kind of the reminder (translated by the admin page).
     * @param string $link Admin page of the work - preferably with its list preset (`?preset=…`), so
     *   the page shows exactly the counted records.
     * @param Builder|QueryBuilder $query Records of the work (Eloquent or a plain table query).
     * @param string|null $dateColumn Column of the start of an item (`since` = the oldest); null
     *   for a state without a start (e.g. low stock).
     * @return array{type: string, module: string, count: int, since: string|null, link: string}|null
     */
    public function reminder(string $type, string $link, Builder|QueryBuilder $query, ?string $dateColumn = 'created_at'): ?array
    {
        $count = (clone $query)->count();
        if ($count === 0) {
            return null;
        }
        $oldest = $dateColumn ? (clone $query)->min($dateColumn) : null;

        return [
            'type' => $type, 'module' => $this->module, 'count' => $count, 'link' => $link,
            // a moment (date and time, UTC) is the day of the person; a date column is that day
            'since' => $oldest ? (strlen((string) $oldest) > 10 ? $this->local((string) $oldest)->toDateString() : substr((string) $oldest, 0, 10)) : null,
        ];
    }
}
