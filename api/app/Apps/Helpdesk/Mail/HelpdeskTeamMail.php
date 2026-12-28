<?php
/**
 * @file HelpdeskTeamMail.php
 * @path app/Apps/Helpdesk/Mail/HelpdeskTeamMail.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mail to an account that switched it on: a new report, or an answer of the client -
 *   the number, the project, the kind and the impact, a button to the administration. Never the text
 *   of the report nor who wrote it.
 * @dependencies HelpdeskTicket, CompanyContactInfo, view helpdesk::emails.team.
 */

namespace App\Apps\Helpdesk\Mail;

use App\Apps\Helpdesk\Models\HelpdeskTicket;
use App\Support\Mail\CompanyContactInfo;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class HelpdeskTeamMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @description Names of the values (the e-mails to the accounts are in English, like the others). */
    private const LABELS = [
        'bug' => 'Problem', 'question' => 'Question', 'mismatch' => 'Something does not match', 'idea' => 'Idea',
        'blocked' => 'Cannot work', 'limited' => 'It limits the client', 'minor' => 'A detail',
    ];

    /**
     * @param HelpdeskTicket $ticket The report.
     * @param bool $isAnswer An answer of the client in an existing report.
     */
    public function __construct(public HelpdeskTicket $ticket, public bool $isAnswer)
    {
    }

    /** @description Subject with the number; a report that stops the work says so. */
    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->heading() . ($this->ticket->impact === 'blocked' && !$this->isAnswer ? ' – cannot work' : ''));
    }

    /** @description The card e-mail with the summary. */
    public function content(): Content
    {
        $rows = [['label' => 'Project', 'value' => $this->ticket->project?->name ?? 'General question'], ['label' => 'Type', 'value' => self::LABELS[$this->ticket->type]]];
        if ($this->ticket->impact !== null) {
            $rows[] = ['label' => 'Impact', 'value' => self::LABELS[$this->ticket->impact]];
        }

        return new Content(view: 'helpdesk::emails.team', with: array_merge(CompanyContactInfo::get(), [
            'heading' => $this->heading(),
            'rows' => $rows,
            'adminUrl' => rtrim((string) config('app.frontend_url', ''), '/') . '/admin/helpdesk/tickets/' . $this->ticket->id,
        ]));
    }

    /** @description Heading of the e-mail. */
    private function heading(): string
    {
        return ($this->isAnswer ? 'Answer of the client: ' : 'New report: ') . $this->ticket->number;
    }
}
