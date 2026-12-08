<?php

/**
 * @file DemoWebDataCommand.php
 * @path app/Apps/Web/Console/DemoWebDataCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Demo data of the web for a visual check on a LOCAL installation
 *   (`php artisan demo:web`): inquiries of the contact form and job applications over the last
 *   days (more on working days, the newest still new - the dashboard shows them as needing
 *   attention), and the web log - changes of the content, now and then an error (one in the last
 *   hours). The rules of DemoDataCommand apply (local only, nothing on the public pages, invented
 *   details); the marks: the subject of an inquiry and the position of an application start
 *   with "[demo] ", so do the descriptions of the log rows.
 * @usage php artisan demo:web [--days=180] [--remove]
 * @dependencies DemoDataCommand, WebRawRequestCommission, WebJobApplication, WebLog.
 */

namespace App\Apps\Web\Console;

use App\Apps\Web\Models\WebJobApplication;
use App\Apps\Web\Models\WebLog;
use App\Apps\Web\Models\WebRawRequestCommission;
use App\Console\Commands\Demo\DemoDataCommand;
use Illuminate\Support\Carbon;

class DemoWebDataCommand extends DemoDataCommand
{
    /** @var string */
    protected $signature = 'demo:web
        {--days=180 : How many days back the data reach (7-365)}
        {--remove : Only delete the demo data, write nothing}';

    /** @var string */
    protected $description = 'Fill the web with demo data for a visual check (local installation only)';

    /** @description Subjects of the inquiries. */
    private const THEMES = ['Nový firemní web', 'Redesign e-shopu', 'Úprava formuláře', 'Správa webu', 'Mobilní aplikace', 'SEO audit'];

    /** @description Positions of the applications. */
    private const POSITIONS = ['Frontend vývojář', 'Backend vývojář', 'UX designér', 'Projektový manažer'];

    /** @description Invented applicants (first name, last name). */
    private const PEOPLE = [
        ['Eva', 'Nováková'], ['Jan', 'Dvořák'], ['Petra', 'Svobodová'], ['Tomáš', 'Černý'], ['Lucie', 'Procházková'],
        ['Martin', 'Kučera'], ['Klára', 'Veselá'], ['Ondřej', 'Horák'], ['Hana', 'Marková'], ['Pavel', 'Pokorný'],
    ];

    /** @description Changes of the web log: [area, action] (only actions the area really has). */
    private const CHANGES = [
        ['WebFaqItem', 'update'], ['WebFaqItem', 'create'], ['WebJob', 'update'], ['WebReference', 'update'], ['WebKbItem', 'update'],
        ['WebSiteSetting', 'update'], ['WebRawRequestCommission', 'update'], ['WebRawRequestCommission', 'update'],
        ['WebJobApplication', 'update'], ['WebRawRequestCommission', 'soft_delete'], ['WebRawRequestCommission', 'restore'],
    ];

    /** @description See DemoDataCommand::removeDemo(). */
    protected function removeDemo(): int
    {
        return WebRawRequestCommission::withTrashed()->where('thema', 'like', '[demo] %')->forceDelete()
            + WebJobApplication::withTrashed()->where('position_name', 'like', '[demo] %')->forceDelete()
            + WebLog::query()->where('description', 'like', '[demo] %')->delete();
    }

    /** @description See DemoDataCommand::writeDemo(). */
    protected function writeDemo(int $days): string
    {
        $authors = $this->authors() ?: ['system'];
        $inquiries = [];
        $applications = [];
        $logs = [];
        $this->dayLoop($days, function (Carbon $day, bool $weekend, float $growth, int $back) use ($authors, &$inquiries, &$applications, &$logs) {
            for ($i = 0, $n = mt_rand(0, $weekend ? 1 : 3) + (mt_rand(0, 99) < 40 * ($growth - 1) ? 1 : 0); $i < $n; $i++) {
                $at = $this->moment($day, 360, 1380);
                $inquiries[] = [
                    'thema' => self::DEMO_MARK . $this->pick(self::THEMES), 'contact_email' => 'poptavka' . (count($inquiries) + 1) . '@' . self::DEMO_DOMAIN,
                    'order_description' => 'Ukázková poptávka pro kontrolu administrace.', 'lang' => 'cz', 'priority' => 'neutral',
                    'status' => $back <= 4 ? 'new' : $this->pick(['done', 'done', 'in_progress', 'cancelled']),
                    'created_at' => $at->copy()->utc(), 'updated_at' => $at->copy()->utc(),
                ];
                $logs[] = $this->logRow('WebRawRequestCommission (Public)', 'create', 'New inquiry from the contact form', $at);
            }
            if (mt_rand(0, 99) < ($weekend ? 15 : 35)) {
                $at = $this->moment($day, 420, 1320);
                [$first, $last] = $this->pick(self::PEOPLE);
                $applications[] = [
                    'first_name' => $first, 'last_name' => $last, 'email' => 'uchazec' . (count($applications) + 1) . '@' . self::DEMO_DOMAIN,
                    'position_name' => self::DEMO_MARK . $this->pick(self::POSITIONS), 'message' => 'Ukázková přihláška.',
                    'state' => $back <= 6 ? 'new' : $this->pick(['interview', 'rejected', 'pool', 'selected', 'rejected']),
                    'created_at' => $at->copy()->utc(), 'updated_at' => $at->copy()->utc(),
                ];
            }
            for ($i = 0, $n = $weekend ? mt_rand(0, 1) : mt_rand(1, 6); $i < $n; $i++) {
                [$module, $type] = $this->pick(self::CHANGES);
                $logs[] = $this->logRow($module, $type, "{$module} #" . mt_rand(1, 40) . " {$type}", $this->moment($day), $this->pick($authors));
            }
            if ($back === 0 || mt_rand(0, 11) === 0) {
                $logs[] = $this->logRow('Application', 'error', 'Mail delivery failed (timeout)', $back === 0 ? $this->past(now()->subHours(2)) : $this->moment($day, 0, 1439));
            }
        });

        return sprintf('%d inquiries, %d job applications, %d log rows',
            $this->insertRows(WebRawRequestCommission::class, $inquiries),
            $this->insertRows(WebJobApplication::class, $applications),
            $this->insertRows(WebLog::class, $logs));
    }
}
