<?php
/**
 * @file ProjectAccessMail.php
 * @path app/Apps/ProjectPortal/Mail/ProjectAccessMail.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Access e-mail of a client account of the project portal, in the account's
 *   language (cz / en, built-in texts):
 *   - KIND_INVITE: invitation sent by the administration - the project, the login name and a
 *     one-time sign-in link valid 7 days (later sign-ins: password or "send me a code");
 *   - KIND_LOGIN: a sign-in requested by the client - a 6-digit code and a one-time link, valid
 *     15 minutes;
 *   - KIND_EMAIL_CHANGE: confirmation of a new address the client typed in "My account" - sent TO
 *     THE NEW ADDRESS, a code and a link opening "My account" (valid 24 hours); the address in use
 *     changes only after it (audit of the public part 2026-11, VP-09);
 *   - KIND_EMAIL_CHANGED: notice to the OLD address that the address was changed (no code, no
 *     link; the new address only masked).
 * @security The code / link are one-time (ProjectLoginCode) and never stored in plaintext;
 *   the e-mail says what to do when the client did not ask for it.
 * @dependencies project-portal::emails.project-access, CompanyContactInfo (footer), PublicUrl (link
 *   with the language)
 */

namespace App\Apps\ProjectPortal\Mail;

use App\Apps\ProjectPortal\Models\Project;
use App\Apps\ProjectPortal\Models\ProjectAccount;
use App\Support\Mail\CompanyContactInfo;
use App\Support\Seo\PublicUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ProjectAccessMail extends Mailable
{
    use Queueable, SerializesModels;

    public const KIND_INVITE = 'invite';
    public const KIND_LOGIN = 'login';
    public const KIND_EMAIL_CHANGE = 'email_change';
    public const KIND_EMAIL_CHANGED = 'email_changed';

    /** @description Built-in texts; {project}, {name}, {username}, {minutes}, {days} are replaced. */
    private const TEXTS = [
        'cz' => [
            'subject_invite' => 'Pozvánka do portálu projektu {project}',
            'intro_invite'   => 'Dobrý den {name}, byli jste pozváni do portálu projektu {project}. Zde sledujete postup, schvalujete výstupy a komunikujete s námi.',
            'button_invite'  => 'Otevřít portál a přihlásit se',
            'note_invite'    => 'Odkaz platí {days} dní a lze ho použít jednou. Vaše přihlašovací jméno je {username}. Příště se přihlásíte jednorázovým kódem, který si necháte poslat na tento e-mail, nebo heslem, pokud vám ho dodavatel nastavil.',
            'subject_login'  => 'Přihlašovací kód do portálu projektu {project}',
            'intro_login'    => 'Dobrý den {name}, váš přihlašovací kód do portálu projektu {project} je:',
            'button_login'   => 'Přihlásit se jedním kliknutím',
            'note_login'     => 'Kód i odkaz platí {minutes} minut a lze je použít jen jednou.',
            'subject_email_change' => 'Potvrďte nový e-mail pro portál projektu {project}',
            'intro_email_change'   => 'Dobrý den {name}, v portálu projektu {project} jste zadali tuto adresu pro upozornění. Potvrďte ji kódem v Můj účet, nebo tlačítkem:',
            'button_email_change'  => 'Potvrdit e-mail',
            'note_email_change'    => 'Kód i odkaz platí 24 hodin a lze je použít jednou. Do potvrzení chodí upozornění na původní adresu.',
            'subject_email_changed' => 'E-mail u vašeho účtu v portálu projektu {project} byl změněn',
            'intro_email_changed'   => 'Dobrý den {name}, e-mail pro upozornění u vašeho účtu v portálu projektu {project} byl změněn na {email}. Na tuto adresu už upozornění chodit nebudou.',
            'note_email_changed'    => 'Pokud jste změnu neprovedli vy, kontaktujte prosím dodavatele.',
            'outro'          => 'Pokud jste o nic nežádali, e-mail ignorujte – bez kódu nebo odkazu se k vašemu účtu nikdo nepřihlásí. Kód nikomu nesdělujte.',
        ],
        'en' => [
            'subject_invite' => 'Invitation to the portal of the project {project}',
            'intro_invite'   => 'Hello {name}, you were invited to the portal of the project {project}. Here you follow the progress, approve deliverables and talk to us.',
            'button_invite'  => 'Open the portal and sign in',
            'note_invite'    => 'The link is valid for {days} days and works once. Your login name is {username}. Next time sign in with a one-time code sent to this e-mail, or with a password if the supplier set one for you.',
            'subject_login'  => 'Sign-in code for the portal of the project {project}',
            'intro_login'    => 'Hello {name}, your sign-in code for the portal of the project {project} is:',
            'button_login'   => 'Sign in with one click',
            'note_login'     => 'The code and the link are valid for {minutes} minutes and work only once.',
            'subject_email_change' => 'Confirm your new e-mail for the portal of the project {project}',
            'intro_email_change'   => 'Hello {name}, you entered this address for notifications in the portal of the project {project}. Confirm it with the code in My account, or with the button:',
            'button_email_change'  => 'Confirm the e-mail',
            'note_email_change'    => 'The code and the link are valid for 24 hours and work once. Until then the notifications go to the previous address.',
            'subject_email_changed' => 'The e-mail of your account in the portal of the project {project} was changed',
            'intro_email_changed'   => 'Hello {name}, the notification e-mail of your account in the portal of the project {project} was changed to {email}. No notifications will come to this address any more.',
            'note_email_changed'    => 'If you did not make the change, please contact the supplier.',
            'outro'          => 'If you did not ask for anything, ignore this e-mail – nobody can sign in to your account without the code or the link. Never share the code.',
        ],
    ];

    /**
     * @param Project $project Project of the portal.
     * @param ProjectAccount $account Recipient account (language, name).
     * @param string $kind KIND_INVITE | KIND_LOGIN | KIND_EMAIL_CHANGE | KIND_EMAIL_CHANGED.
     * @param string $link Plaintext one-time link token ('' for KIND_EMAIL_CHANGED - no button).
     * @param string|null $code Plaintext 6-digit code (KIND_LOGIN, KIND_EMAIL_CHANGE).
     * @param int $validMinutes Validity of the code / link.
     * @param string|null $detail The new address, masked (KIND_EMAIL_CHANGED).
     */
    public function __construct(
        public readonly Project $project,
        public readonly ProjectAccount $account,
        public readonly string $kind,
        public readonly string $link,
        public readonly ?string $code,
        public readonly int $validMinutes,
        public readonly ?string $detail = null,
    ) {}

    /**
     * @description Text of the account's language with the placeholders replaced.
     * @param string $key Text key.
     * @return string
     */
    private function localized(string $key): string
    {
        $texts = self::TEXTS[$this->account->language] ?? self::TEXTS['cz'];

        return strtr($texts[$key], [
            '{project}'  => $this->project->name,
            '{name}'     => $this->account->display_name,
            '{username}' => $this->account->username,
            '{minutes}'  => (string) $this->validMinutes,
            '{days}'     => (string) intdiv($this->validMinutes, 24 * 60),
            '{email}'    => (string) $this->detail,
        ]);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->localized('subject_' . $this->kind));
    }

    public function content(): Content
    {
        return new Content(
            view: 'project-portal::emails.project-access',
            with: array_merge(CompanyContactInfo::get(), [
                'emailHtmlLang' => $this->account->language === 'en' ? 'en' : 'cs',
                'projectName'   => $this->project->name,
                'intro'         => $this->localized('intro_' . $this->kind),
                'code'          => $this->code,
                'buttonText'    => $this->link === '' ? '' : $this->localized('button_' . $this->kind),
                'note'          => $this->localized('note_' . $this->kind),
                'outro'         => $this->kind === self::KIND_EMAIL_CHANGED ? '' : $this->localized('outro'),
                'accessUrl'     => $this->accessUrl(),
            ]),
        );
    }

    /**
     * @description Address of the button: the sign-in link of the portal, or "My account" with the
     *   confirmation of a new address; null for the notice without a button. The portal opens in
     *   the language of the e-mail (`/cs/projects/…`, `/en/projects/…`).
     * @return string|null
     */
    private function accessUrl(): ?string
    {
        if ($this->link === '') {
            return null;
        }
        $lang = $this->account->language === 'en' ? 'en' : 'cz';
        $base = '/projects/' . $this->project->access_token;

        return $this->kind === self::KIND_EMAIL_CHANGE
            ? PublicUrl::to($base . '/account', $lang) . '?confirm-email=' . $this->link
            : PublicUrl::to($base, $lang) . '?access=' . $this->link;
    }
}
