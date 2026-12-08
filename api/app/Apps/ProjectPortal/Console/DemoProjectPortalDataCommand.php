<?php

/**
 * @file DemoProjectPortalDataCommand.php
 * @path app/Apps/ProjectPortal/Console/DemoProjectPortalDataCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Demo data of the project portal for a visual check on a LOCAL installation
 *   (`php artisan demo:project-portal`): sales leads and orders over the last days, private
 *   projects made from most of the orders with their steps (finished ones spread over the time, some late), threads with the
 *   messages of the clients and the team (a few waiting for our answer), the sign-ins of the
 *   clients and the changes and errors of the portal log - so the dashboard shows every metric
 *   and something that needs attention. The rules of DemoDataCommand apply (local only, invented
 *   details, no client account is created - the projects are private and have none); the marks:
 *   the subject of a lead, the client of an order, the name of a project and the descriptions of
 *   the log rows start with "[demo] " (the steps and threads go with their project).
 * @usage php artisan demo:project-portal [--days=180] [--remove]
 * @dependencies DemoDataCommand, SalesLead, SalesOrder, Project, ProjectCheckpoint,
 *   ProjectThread, ProjectThreadMessage, ProjectPortalLog.
 */

namespace App\Apps\ProjectPortal\Console;

use App\Apps\ProjectPortal\Models\Project;
use App\Apps\ProjectPortal\Models\ProjectCheckpoint;
use App\Apps\ProjectPortal\Models\ProjectPortalLog;
use App\Apps\ProjectPortal\Models\ProjectThread;
use App\Apps\ProjectPortal\Models\ProjectThreadMessage;
use App\Apps\ProjectPortal\Models\SalesLead;
use App\Apps\ProjectPortal\Models\SalesOrder;
use App\Console\Commands\Demo\DemoDataCommand;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class DemoProjectPortalDataCommand extends DemoDataCommand
{
    /** @var string */
    protected $signature = 'demo:project-portal
        {--days=180 : How many days back the data reach (7-365)}
        {--remove : Only delete the demo data, write nothing}';

    /** @var string */
    protected $description = 'Fill the project portal with demo data for a visual check (local installation only)';

    /** @description Invented companies. */
    private const COMPANIES = ['Alfa Stavby', 'Bistro U Lípy', 'Kovo Beta', 'Studio Gama', 'Pekárna Delta', 'Autoservis Omega', 'Zahrady Sigma', 'Fyzio Theta'];

    /** @description Channels of the leads. */
    private const CHANNELS = ['web_form', 'referral', 'linkedin_dm', 'phone_inbound', 'email_cold', 'former_client'];

    /** @description States of an older lead that is closed (most of them) / still open. */
    private const CLOSED_LEAD_STATES = ['closed_won', 'closed_lost', 'closed_lost', 'order_received'];
    private const OPEN_LEAD_STATES = ['in_communication', 'offer_sent', 'negotiating', 'on_hold'];

    /** @description Steps of a project. */
    private const STEPS = ['Analýza', 'Návrh', 'Vývoj', 'Testování', 'Spuštění'];

    /** @description See DemoDataCommand::removeDemo(). */
    protected function removeDemo(): int
    {
        $projects = Project::withTrashed()->where('name', 'like', '[demo] %')->pluck('id');
        $threads = ProjectThread::query()->whereIn('project_id', $projects)->pluck('id');

        return ProjectThreadMessage::query()->whereIn('thread_id', $threads)->delete()
            + ProjectThread::query()->whereIn('id', $threads)->delete()
            + ProjectCheckpoint::query()->whereIn('project_id', $projects)->delete()
            + Project::withTrashed()->whereIn('id', $projects)->forceDelete()
            + SalesOrder::withTrashed()->where('client_name', 'like', '[demo] %')->forceDelete()
            + SalesLead::withTrashed()->where('subject_name', 'like', '[demo] %')->forceDelete()
            + ProjectPortalLog::query()->where('description', 'like', '[demo] %')->delete();
    }

    /** @description See DemoDataCommand::writeDemo(). */
    protected function writeDemo(int $days): string
    {
        $authors = $this->authors() ?: ['system'];
        $leads = [];
        $orders = [];
        $logs = [];
        $projects = 0;
        $this->dayLoop($days, function (Carbon $day, bool $weekend, float $growth, int $back) use ($authors, &$leads, &$orders, &$logs, &$projects) {
            for ($i = 0, $n = $weekend ? mt_rand(0, 1) : mt_rand(0, 2) + (mt_rand(0, 99) < 30 * ($growth - 1) ? 1 : 0); $i < $n; $i++) {
                $at = $this->moment($day);
                $company = $this->pick(self::COMPANIES);
                $leads[] = [
                    'salesman_name' => 'Demo obchodník', 'subject_name' => self::DEMO_MARK . $company, 'contact_person' => 'Kontakt ' . (count($leads) + 1),
                    'contact_email' => 'lead' . (count($leads) + 1) . '@' . self::DEMO_DOMAIN, 'source_channel' => $this->pick(self::CHANNELS),
                    'priority' => 'neutral', 'status' => $status = $this->leadState($back),
                    // an open lead was contacted lately - a few not for weeks ("Leady bez kontaktu")
                    'last_contact_date' => in_array($status, self::OPEN_LEAD_STATES, true)
                        ? now()->subDays(mt_rand(0, 99) < 80 ? mt_rand(0, 12) : mt_rand(15, 40))->max($day)->toDateString() : null,
                    'created_at' => $at->copy()->utc(), 'updated_at' => $at->copy()->utc(),
                ];
            }
            if (!$weekend && mt_rand(0, 99) < 30) {
                $at = $this->moment($day);
                $orders[] = $orderId = SalesOrder::query()->insertGetId([
                    'client_name' => self::DEMO_MARK . $this->pick(self::COMPANIES), 'client_email' => 'objednavka' . (count($orders) + 1) . '@' . self::DEMO_DOMAIN,
                    'salesman_name' => 'Demo obchodník', 'order_description' => 'Ukázková objednávka.', 'lang' => 'cz',
                    'data_processing_agreement' => true, 'tos_agreement' => true, 'consent_at' => $at->copy()->utc(),
                    'created_at' => $at->copy()->utc(), 'updated_at' => $at->copy()->utc(),
                ]);
                // most orders become a project a few days later; the newest wait ("Objednávky bez projektu")
                if ($back > 5 && mt_rand(0, 99) < 85) {
                    $this->project($this->past($at->copy()->addDays(mt_rand(1, 3))), $back, $projects++, $orderId);
                }
            }
            for ($i = 0, $n = mt_rand(0, $weekend ? 1 : 4); $i < $n; $i++) {
                $logs[] = $this->logRow('ProjectPortal', 'portal_login', 'Client account signed in to the portal of a project (password)', $this->moment($day, 420, 1320));
            }
            for ($i = 0, $n = $weekend ? mt_rand(0, 1) : mt_rand(1, 5); $i < $n; $i++) {
                [$module, $type] = $this->pick([['SalesLead', 'update'], ['SalesLead', 'create'], ['SalesOrder', 'update'], ['Project', 'update'],
                    ['ProjectCheckpoint', 'checkpoint_status'], ['ProjectCheckpoint', 'checkpoint_status'], ['ProjectTemplate', 'template_update']]);
                $logs[] = $this->logRow($module, $type, "{$module} #" . mt_rand(1, 60) . " {$type}", $this->moment($day), $this->pick($authors));
            }
            if ($back === 1 || mt_rand(0, 13) === 0) {
                $logs[] = $this->logRow('ProjectPortal', 'error', 'Notification e-mail failed (timeout)', $back === 1 ? $this->past(now()->subHours(5)) : $this->moment($day, 0, 1439));
            }
        });

        return sprintf('%d leads, %d orders, %d projects, %d log rows',
            $this->insertRows(SalesLead::class, $leads), count($orders), $projects,
            $this->insertRows(ProjectPortalLog::class, $logs));
    }

    /**
     * @description State of a demo lead: the newest are new, older ones mostly closed, some still
     *   in progress.
     * @param int $back Days back.
     * @return string
     */
    private function leadState(int $back): string
    {
        if ($back <= 10) {
            return 'new';
        }

        return mt_rand(0, 99) < 70 ? $this->pick(self::CLOSED_LEAD_STATES) : $this->pick(self::OPEN_LEAD_STATES);
    }

    /**
     * @description One private project made from an order: its steps (the finished ones by the
     *   moment of the change, a late one in an unfinished project), a thread with messages of the
     *   client and the team - the newest projects wait for our answer.
     * @param Carbon $at Moment of the project.
     * @param int $back Days back of its order.
     * @param int $index Number of the project.
     * @param int $orderId The order it was made from.
     * @return void
     */
    private function project(Carbon $at, int $back, int $index, int $orderId): void
    {
        $status = $back > 60 ? $this->pick(['finished', 'finished', 'development']) : ($back > 10 ? 'development' : 'new');
        $projectId = Project::query()->insertGetId([
            'name' => self::DEMO_MARK . 'Projekt ' . ($index + 1) . ' – ' . $this->pick(self::COMPANIES), 'description' => 'Ukázkový projekt.',
            'order_id' => $orderId, 'visibility' => 'private', 'status' => $status, 'access_token' => Str::random(48),
            'estimated_completion_to' => $at->copy()->addDays(mt_rand(30, 90))->toDateString(),
            'created_at' => $at->copy()->utc(), 'updated_at' => $at->copy()->utc(),
        ]);
        $steps = [];
        foreach (self::STEPS as $n => $label) {
            $due = $at->copy()->addDays(($n + 1) * mt_rand(6, 14));
            $done = $status === 'finished' || ($due->isPast() && mt_rand(0, 11) > 0);
            $steps[] = [
                'project_id' => $projectId, 'label' => $label, 'sort_order' => $n, 'due_date' => $due->toDateString(),
                'status' => $done ? 'done' : ($due->isPast() ? 'active' : 'new'),
                'status_changed_at' => $done ? $this->past($due->copy()->subDays(mt_rand(0, 4)))->utc() : null,
                'created_at' => $at->copy()->utc(), 'updated_at' => $at->copy()->utc(),
            ];
        }
        ProjectCheckpoint::query()->insert($steps);

        $waiting = $back <= 20 && mt_rand(0, 2) === 0;
        $first = $this->past($at->copy()->addDays(mt_rand(1, 5)));
        $threadId = ProjectThread::query()->insertGetId([
            'project_id' => $projectId, 'subject' => 'Dotaz k projektu', 'priority' => 'medium', 'status' => 'active', 'opened_by' => 'customer',
            'last_public_author' => $waiting ? 'customer' : 'admin', 'last_message_at' => $first->copy()->utc(),
            'created_at' => $first->copy()->utc(), 'updated_at' => $first->copy()->utc(),
        ]);
        $messages = [];
        for ($m = 0, $count = mt_rand(2, 6); $m < $count; $m++) {
            $customer = $m % 2 === 0 || ($waiting && $m === $count - 1);
            $moment = $this->past($first->copy()->addHours($m * mt_rand(3, 30)));
            $messages[] = [
                'thread_id' => $threadId, 'author_type' => $customer ? 'customer' : 'admin', 'author_label' => $customer ? 'Klient' : 'Tým',
                'is_internal' => false, 'body' => $customer ? 'Ukázková zpráva klienta.' : 'Ukázková odpověď týmu.',
                'created_at' => $moment->utc(), 'updated_at' => $moment->utc(),
            ];
        }
        ProjectThreadMessage::query()->insert($messages);
    }
}
