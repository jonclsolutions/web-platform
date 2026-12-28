<?php
/**
 * @file HelpdeskLinkMail.php
 * @path app/Apps/Helpdesk/Mail/HelpdeskLinkMail.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mail with the one-time link to the Helpdesk for a contact of a client (Czech or
 *   English, by the page). The token is after `#` - it is not sent to any server by opening the
 *   address and a scanner of a mailbox does not use the link up.
 * @dependencies PublicUrl, CompanyContactInfo, view helpdesk::emails.link.
 */

namespace App\Apps\Helpdesk\Mail;

use App\Apps\Helpdesk\Models\HelpdeskSession;
use App\Support\Mail\CompanyContactInfo;
use App\Support\Seo\PublicLanguage;
use App\Support\Seo\PublicUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class HelpdeskLinkMail extends Mailable implements ShouldBeEncrypted
{
    use Queueable;

    /** @description Texts by language. */
    private const TEXTS = [
        'cz' => [
            'subject' => 'Odkaz do helpdesku',
            'intro' => 'Dobrý den, tímto odkazem otevřete helpdesk, kde nám můžete poslat chybu, dotaz nebo nápad.',
            'button' => 'Otevřít helpdesk',
            'note' => 'Odkaz platí {minutes} minut a jde použít jednou. Pokud jste o něj nežádali, nemusíte nic dělat.',
        ],
        'en' => [
            'subject' => 'Link to the helpdesk',
            'intro' => 'Hello, this link opens the helpdesk where you can send us a problem, a question or an idea.',
            'button' => 'Open the helpdesk',
            'note' => 'The link is valid for {minutes} minutes and works once. If you did not ask for it, you do not have to do anything.',
        ],
    ];

    /**
     * @param string $token Token of the link.
     * @param string $lang Language of the page (`cz` | `en`).
     */
    public function __construct(public string $token, public string $lang)
    {
    }

    /** @description Subject in the language of the page. */
    public function envelope(): Envelope
    {
        return new Envelope(subject: self::TEXTS[$this->lang]['subject']);
    }

    /** @description The card e-mail with the button. */
    public function content(): Content
    {
        $texts = self::TEXTS[$this->lang];

        return new Content(view: 'helpdesk::emails.link', with: array_merge(CompanyContactInfo::get(), [
            'emailHtmlLang' => PublicLanguage::urlCode($this->lang),
            'heading' => $texts['subject'],
            'intro' => $texts['intro'],
            'button' => $texts['button'],
            'note' => strtr($texts['note'], ['{minutes}' => (string) HelpdeskSession::LINK_MINUTES]),
            'url' => PublicUrl::to('/helpdesk', $this->lang) . '#' . $this->token,
        ]));
    }
}
