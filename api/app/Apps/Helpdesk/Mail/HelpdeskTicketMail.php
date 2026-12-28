<?php
/**
 * @file HelpdeskTicketMail.php
 * @path app/Apps/Helpdesk/Mail/HelpdeskTicketMail.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mail to the reporter in the language of the report: it was received, the team
 *   answered (with the text of the answer), it was resolved. The link after `#` opens the report.
 * @note The confirmation repeats nothing the reporter typed - with a support code the address is not
 *   verified, so the e-mail must not carry a text of somebody else.
 * @dependencies HelpdeskTicket, PublicUrl, CompanyContactInfo, view helpdesk::emails.ticket.
 */

namespace App\Apps\Helpdesk\Mail;

use App\Apps\Helpdesk\Models\HelpdeskTicket;
use App\Support\Mail\CompanyContactInfo;
use App\Support\Seo\PublicLanguage;
use App\Support\Seo\PublicUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class HelpdeskTicketMail extends Mailable
{
    use Queueable, SerializesModels;

    public const RECEIVED = 'received';
    public const REPLY = 'reply';
    public const RESOLVED = 'resolved';

    /** @description Texts by language and kind. */
    private const TEXTS = [
        'cz' => [
            self::RECEIVED => ['Přijali jsme vaše hlášení {number}', 'Dobrý den, vaše hlášení máme. Jeho stav a naše odpovědi najdete pod tlačítkem.'],
            self::REPLY => ['Odpověď k hlášení {number}', 'Dobrý den, k vašemu hlášení máme odpověď:'],
            self::RESOLVED => ['Hlášení {number} je vyřešené', 'Dobrý den, vaše hlášení jsme vyřešili. Pokud něco stále nesedí, stačí nám pod tlačítkem odpovědět.'],
            'button' => 'Otevřít hlášení', 'note' => 'Na tento e-mail prosím neodpovídejte, napište nám přímo v hlášení.',
        ],
        'en' => [
            self::RECEIVED => ['We received your report {number}', 'Hello, we have your report. You will find its state and our answers under the button.'],
            self::REPLY => ['Answer to the report {number}', 'Hello, we have an answer to your report:'],
            self::RESOLVED => ['The report {number} is resolved', 'Hello, we resolved your report. If something is still not right, just answer us under the button.'],
            'button' => 'Open the report', 'note' => 'Please do not reply to this e-mail, write to us in the report.',
        ],
    ];

    /**
     * @param HelpdeskTicket $ticket The report.
     * @param string $kind RECEIVED | REPLY | RESOLVED.
     * @param string $reply Text of the reply ('' = none).
     */
    public function __construct(public HelpdeskTicket $ticket, public string $kind, public string $reply = '')
    {
    }

    /** @description Subject with the number. */
    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->heading());
    }

    /** @description The card e-mail with the button to the report. */
    public function content(): Content
    {
        $texts = $this->texts();

        return new Content(view: 'helpdesk::emails.ticket', with: array_merge(CompanyContactInfo::get(), [
            'emailHtmlLang' => PublicLanguage::urlCode($this->ticket->lang),
            'heading' => $this->heading(),
            'intro' => $texts[$this->kind][1],
            'reply' => $this->reply,
            'button' => $texts['button'],
            'note' => $texts['note'],
            'url' => PublicUrl::to('/helpdesk', $this->ticket->lang) . '#' . $this->ticket->linkToken(),
        ]));
    }

    /** @description Heading and subject. */
    private function heading(): string
    {
        return str_replace('{number}', $this->ticket->number, $this->texts()[$this->kind][0]);
    }

    /** @return array<string, mixed> Texts in the language of the report. */
    private function texts(): array
    {
        return self::TEXTS[$this->ticket->lang] ?? self::TEXTS['cz'];
    }
}
