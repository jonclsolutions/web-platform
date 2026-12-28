<?php

/**
 * @file DemoHelpdeskDataCommand.php
 * @path app/Apps/Helpdesk/Console/DemoHelpdeskDataCommand.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Demo data of the Helpdesk for a visual check on a LOCAL installation
 *   (`php artisan demo:helpdesk`): four projects of invented clients (one with the key of the button,
 *   one closed), their contacts, reports of every kind and state over the period with answers and
 *   notes, and the log. The rules of DemoDataCommand apply (local only, no e-mail sent, addresses only
 *   of example.com). The marks: the name of a demo project, the text of a general question and the
 *   description of a log row start with "[demo] "; the reports go with their project - also those
 *   written by hand on the page /helpdesk with the code of a demo project.
 * @usage php artisan demo:helpdesk [--days=180] [--remove]
 * @dependencies DemoDataCommand, HelpdeskProject, HelpdeskTicket, HelpdeskMessage, HelpdeskLog,
 *   HelpdeskTickets (deleting with the files).
 */

namespace App\Apps\Helpdesk\Console;

use App\Apps\Helpdesk\Models\HelpdeskLog;
use App\Apps\Helpdesk\Models\HelpdeskMessage;
use App\Apps\Helpdesk\Models\HelpdeskProject;
use App\Apps\Helpdesk\Models\HelpdeskTicket;
use App\Apps\Helpdesk\Support\HelpdeskTickets;
use App\Console\Commands\Demo\DemoDataCommand;
use Illuminate\Support\Carbon;

class DemoHelpdeskDataCommand extends DemoDataCommand
{
    /** @var string */
    protected $signature = 'demo:helpdesk
        {--days=180 : How many days back the data reach (7-365)}
        {--remove : Only delete the demo data, write nothing}';

    /** @var string */
    protected $description = 'Fill the Helpdesk with demo data for a visual check (local installation only)';

    /** @description Days after which a demo report is resolved. */
    private const OPEN_DAYS = 9;

    /** @description Projects: name, client, type, domain, contacts (name => mailbox), key of the button, closed. */
    private const PROJECTS = [
        ['E-shop s pečivem', 'Pekárna U Mlýna s.r.o.', 'web', 'eshop.example.com', ['Jana Nová' => 'jana.nova', 'Petr Malý' => 'petr.maly'], true, false],
        ['Rezervační systém', 'Fyzio Centrum', 'admin', null, ['Eva Horáková' => 'eva.horakova'], false, false],
        ['Mobilní aplikace pro techniky', 'Servis Kolář', 'mobile', null, ['Tomáš Kolář' => 'tomas.kolar'], false, false],
        ['Firemní web', 'Truhlářství Dub', 'web', 'www.example.com', ['Karel Dub' => 'karel.dub'], false, true],
    ];

    /** @description Reports: type, impact, text, place, our answer. */
    private const REPORTS = [
        ['bug', 'blocked', 'Nejde dokončit objednávka. Po kliknutí na Zaplatit se stránka jen znovu načte.', '/pokladna', 'Děkujeme, chybu vidíme i u nás. Opravu nasadíme dnes odpoledne.'],
        ['bug', 'limited', 'Na mobilu se nezobrazí tlačítko pro uložení, musím stránku otočit na šířku.', '/admin/objednavky', 'Tlačítko je teď vidět i na malém displeji. Prosíme o kontrolu.'],
        ['bug', 'minor', 'V patičce je starý rok.', '/', 'Rok už se mění sám.'],
        ['mismatch', 'limited', 'Součet v přehledu nesedí s exportem do tabulky, rozdíl je 120 Kč.', '/admin/prehled', 'Export nepočítal jednu zrušenou položku. Oba součty už sedí.'],
        ['mismatch', 'minor', 'U dvou položek je stejný obrázek, i když jsou to různé druhy.', '/katalog', 'Obrázek jsme vyměnili.'],
        ['question', null, 'Jak přidám nového kolegu, aby viděl jen objednávky?', null, 'V administraci otevřete Účty, založte kolegu a dejte mu roli jen pro objednávky.'],
        ['question', null, 'Můžeme si sami změnit text e-mailu, který chodí zákazníkům?', null, 'Ano, v nastavení e-mailů. Změna platí hned pro další zprávy.'],
        ['idea', null, 'Hodilo by se nám řazení seznamu podle poslední změny.', null, 'Děkujeme za nápad, přidáme ho do příští verze.'],
        ['idea', null, 'Šlo by posílat připomínku den předem i pomocí SMS?', null, 'Šlo. Připravíme vám odhad ceny a času.'],
    ];

    /** @description See DemoDataCommand::removeDemo(). */
    protected function removeDemo(): int
    {
        $projects = HelpdeskProject::query()->where('name', 'like', self::DEMO_MARK . '%')->pluck('id');
        $writer = new HelpdeskTickets();
        $count = 0;
        HelpdeskTicket::query()->where(fn ($any) => $any->whereIn('project_id', $projects)
            ->orWhere(fn ($general) => $general->whereNull('project_id')->where('description', 'like', self::DEMO_MARK . '%')))
            ->eachById(function (HelpdeskTicket $ticket) use ($writer, &$count) {
                $writer->delete($ticket);
                $count++;
            });
        // contacts and entries go by the foreign keys
        foreach (HelpdeskProject::query()->whereIn('id', $projects)->get() as $project) {
            $project->delete();
            $count++;
        }

        return $count + HelpdeskLog::query()->where('description', 'like', self::DEMO_MARK . '%')->delete();
    }

    /** @description See DemoDataCommand::writeDemo(). */
    protected function writeDemo(int $days): string
    {
        $authors = $this->authors() ?: ['system'];
        $start = now()->subDays($days)->startOfDay()->addHours(9);
        $logs = [];
        $projects = [];
        foreach (self::PROJECTS as [$name, $client, $type, $domain, $contacts, $button, $closed]) {
            $project = HelpdeskProject::create(['name' => self::DEMO_MARK . $name, 'client' => $client, 'type' => $type, 'domain' => $domain]);
            foreach ($contacts as $person => $mailbox) {
                $project->contacts()->create(['name' => $person, 'email' => $mailbox . '@' . self::DEMO_DOMAIN]);
            }
            if ($button) {
                $project->renewKey();
                $project->secret_used_at = now()->subDay();
            }
            $project->forceFill(['is_closed' => $closed, 'closed_at' => $closed ? now()->subDays(self::OPEN_DAYS) : null, 'created_at' => $start->copy()->utc()])->saveQuietly();
            $logs[] = $this->logRow('HelpdeskProject', 'project_created', "Project \"{$name}\" was created.", $start, $this->pick($authors));
            $projects[] = $project->load('contacts');
        }

        $tickets = 0;
        $messages = 0;
        $this->dayLoop($days, function (Carbon $day, bool $weekend, float $growth, int $back) use ($projects, $authors, &$logs, &$tickets, &$messages) {
            // every day of the last ones has a report, so every state is there also for --days=7
            if ($back >= self::OPEN_DAYS && mt_rand(0, 99) >= ($weekend ? 8 : 22) * $growth) {
                return;
            }
            $open = array_values(array_filter($projects, fn (HelpdeskProject $project) => !$project->is_closed || $back > self::OPEN_DAYS));
            $messages += $this->report($this->pick($open), $this->moment($day), $back, $this->pick($authors), $logs);
            $tickets++;
        });

        return sprintf('%d projects, %d reports, %d messages, %d log rows', count($projects), $tickets, $messages, $this->insertRows(HelpdeskLog::class, $logs));
    }

    /**
     * @description One report with its answers.
     * @param HelpdeskProject $project
     * @param Carbon $at Moment of the report.
     * @param int $back Days back (the state follows from it).
     * @param string $author E-mail of the account that answers.
     * @param array<int, array<string, mixed>> $logs Rows of the log (added to).
     * @return int Number of the messages.
     */
    private function report(HelpdeskProject $project, Carbon $at, int $back, string $author, array &$logs): int
    {
        [$type, $impact, $text, $place, $answer] = $this->pick(self::REPORTS);
        $contact = $project->contacts->random();
        // a stranger with the code, the button, a contact by e-mail; a question sometimes without a project
        $source = $project->secret_changed_at !== null && mt_rand(0, 1) === 1 ? 'button' : (mt_rand(0, 3) === 0 ? 'code' : 'email');
        $general = $source === 'email' && $type === 'question' && mt_rand(0, 2) === 0;
        $status = match (true) {
            $back > self::OPEN_DAYS => HelpdeskTicket::STATUS_RESOLVED,
            default => [HelpdeskTicket::STATUS_NEW, HelpdeskTicket::STATUS_IN_PROGRESS, HelpdeskTicket::STATUS_WAITING, HelpdeskTicket::STATUS_RESOLVED][$back % 4],
        };
        $replied = $this->past($at->copy()->addMinutes(mt_rand(20, 300)));
        $resolved = $status === HelpdeskTicket::STATUS_RESOLVED ? $this->past($replied->copy()->addMinutes(mt_rand(60, 2000))) : null;

        $ticket = new HelpdeskTicket([
            'number' => HelpdeskTicket::nextNumber(),
            'project_id' => $general ? null : $project->id,
            'source' => $source, 'is_verified' => $source !== 'code',
            'type' => $type, 'impact' => $impact, 'status' => $status,
            'priority' => $impact === 'blocked' ? 'high' : ($impact === 'minor' ? 'low' : 'normal'),
            'description' => ($general ? self::DEMO_MARK : '') . $text,
            'reporter_name' => $source === 'code' ? 'Lucie Veselá' : $contact->name,
            'reporter_email' => $source === 'code' ? 'lucie.vesela@' . self::DEMO_DOMAIN : $contact->email,
            'place' => $place, 'lang' => 'cz', 'resolved_at' => $resolved?->copy()->utc(),
        ]);
        $ticket->timestamps = false;
        $ticket->forceFill(['created_at' => $at->copy()->utc(), 'updated_at' => ($resolved ?? ($status === HelpdeskTicket::STATUS_NEW ? $at : $replied))->copy()->utc()])->save();
        if ($status === HelpdeskTicket::STATUS_NEW) {
            return 0;
        }

        $logs[] = $this->logRow('HelpdeskTicket', 'ticket_replied', "Answer in the report {$ticket->number}.", $replied, $author);
        $rows = [$this->message($ticket, 'team', $status === HelpdeskTicket::STATUS_WAITING ? 'Můžete nám prosím poslat snímek obrazovky?' : $answer, $replied, $author)];
        if (mt_rand(0, 2) === 0) {
            $rows[] = $this->message($ticket, 'team', 'Prověřit, jestli se to netýká i ostatních projektů.', $replied, $author, true);
        }
        if ($resolved !== null && mt_rand(0, 1) === 1) {
            $rows[] = $this->message($ticket, 'client', 'Děkuji, už je to v pořádku.', $resolved, $ticket->reporter_name);
        }

        return $this->insertRows(HelpdeskMessage::class, $rows);
    }

    /**
     * @description Row of a message.
     * @param HelpdeskTicket $ticket
     * @param string $author client | team.
     * @param string $body
     * @param Carbon $at
     * @param string $name Name shown to the team.
     * @param bool $internal Note of the team.
     * @return array<string, mixed>
     */
    private function message(HelpdeskTicket $ticket, string $author, string $body, Carbon $at, string $name, bool $internal = false): array
    {
        return ['ticket_id' => $ticket->id, 'author' => $author, 'is_internal' => $internal, 'author_name' => $name, 'body' => $body,
            'created_at' => $at->copy()->utc(), 'updated_at' => $at->copy()->utc()];
    }
}
