<?php
/**
 * @file ServerAlertMail.php
 * @path app/Apps/JsServers/Mail/ServerAlertMail.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mail of JS Servery (ServerAlerts) to a sysadmin: servers got a problem (`problem`
 *   - silent, failing checks) or their problems are gone (`resolved` - also because a server was
 *   blocked or removed). One e-mail names every server it is about; the subject names the server
 *   when it is one. A button opens the server (or the list when there are more or it was removed).
 * @note Only the names of the servers, their domains, the names of the checks and the sentences of
 *   their results (SystemStatusTexts) - no secrets, keys, paths or personal data. Sent at once
 *   (not ShouldQueue).
 * @dependencies js-servers::emails.alert (Resources/views/emails/alert.blade.php),
 *   CompanyContactInfo, config app.frontend_url.
 */

namespace App\Apps\JsServers\Mail;

use App\Support\Mail\CompanyContactInfo;
use App\Support\Time\AppTime;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class ServerAlertMail extends Mailable
{
    use Queueable;

    public const PROBLEM = 'problem';
    public const RESOLVED = 'resolved';

    /**
     * @param string $kind PROBLEM or RESOLVED.
     * @param array<int, array{id: int, name: string, domain: string, removed: bool, note: string|null, items: array<int, array{key: string, label: string, text: string}>}> $servers
     *   The servers with the lines of their problems (ServerAlerts::entries()).
     */
    public function __construct(
        public string $kind,
        public array $servers,
    ) {}

    /** @description Subject: "[JS Servery] New problem: <name>" / "… on 3 servers". */
    public function envelope(): Envelope
    {
        $count = count($this->servers);
        $name = $this->servers[0]['name'] ?? '';
        $subject = match (true) {
            $this->kind === self::PROBLEM && $count === 1 => "New problem: {$name}",
            $this->kind === self::PROBLEM => "New problems on {$count} servers",
            $count === 1 => "Resolved: {$name}",
            default => "Resolved on {$count} servers",
        };

        return new Envelope(subject: '[JS Servery] ' . $subject);
    }

    /** @description The body (see the class description). */
    public function content(): Content
    {
        $list = rtrim((string) config('app.frontend_url'), '/') . '/admin/js-servers/servers';
        $single = count($this->servers) === 1 && !$this->servers[0]['removed'];

        return new Content(
            view: 'js-servers::emails.alert',
            with: CompanyContactInfo::get() + [
                'isProblem'   => $this->kind === self::PROBLEM,
                'servers'     => $this->servers,
                'time'        => AppTime::display(now(), 'd.m.Y H:i T'), // the zone of the installation (issue #86)
                'buttonUrl'   => $single ? $list . '/' . (int) $this->servers[0]['id'] : $list,
                'buttonText'  => $single ? 'Open the server' : 'Open JS Servery',
            ],
        );
    }

    /**
     * @description What the e-mail is about, as "<server id>:<key>" (tests, logs).
     * @return array<int, string>
     */
    public function keys(): array
    {
        $keys = [];
        foreach ($this->servers as $server) {
            foreach ($server['items'] as $item) {
                $keys[] = $server['id'] . ':' . $item['key'];
            }
        }

        return $keys;
    }
}
