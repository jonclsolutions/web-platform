<?php

/**
 * @file SystemStatusAlertMail.php
 * @path app/Mail/Core/SystemStatusAlertMail.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mail of the system status (SystemStatusAlerts) to a sysadmin: a check started to
 *   fail (`problem` - the new failures, the other failures and the warnings of the run) or works
 *   again (`resolved` - what is fixed and what still fails). The subject names the installation
 *   (company name and host), so the e-mails of several installations can be told apart. A button
 *   opens Core → Stav systému.
 * @note Only the names of the checks and the sentences of their results (SystemStatusTexts) - no
 *   secrets, paths, error texts or personal data. Sent at once (not ShouldQueue).
 * @dependencies emails/core/system-status-alert.blade.php, SystemStatusTexts, CompanyContactInfo,
 *   config app.frontend_url.
 */

namespace App\Mail\Core;

use App\Models\Core\CoreSystemCheck;
use App\Support\Mail\CompanyContactInfo;
use App\Support\SystemStatus\SystemStatusTexts;
use App\Support\Time\AppTime;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class SystemStatusAlertMail extends Mailable
{
    use Queueable;

    public const PROBLEM = 'problem';
    public const RESOLVED = 'resolved';

    /**
     * @param string $kind PROBLEM or RESOLVED.
     * @param CoreSystemCheck $run The run that found it.
     * @param array<int, string> $keys Checks the e-mail is about (new failures / resolved ones).
     */
    public function __construct(
        public string $kind,
        public CoreSystemCheck $run,
        public array $keys,
    ) {}

    public function envelope(): Envelope
    {
        $subject = $this->kind === self::PROBLEM
            ? 'System status: ' . count($this->keys) . ' new problem' . (count($this->keys) === 1 ? '' : 's')
            : 'System status: resolved';

        return new Envelope(subject: '[' . self::installation() . '] ' . $subject);
    }

    public function content(): Content
    {
        $line = function (string $key): array {
            $check = $this->check($key);

            return [
                'label' => SystemStatusTexts::label($key),
                // a resolved check the run no longer has (removed from the configuration)
                'text'  => $check === null ? 'Not part of the checks any more.' : SystemStatusTexts::describe($check),
            ];
        };
        $failing = $this->run->keysWith('fail');

        return new Content(
            view: 'emails.core.system-status-alert',
            with: CompanyContactInfo::get() + [
                'isProblem'    => $this->kind === self::PROBLEM,
                'installation' => self::installation(),
                'time'         => AppTime::display($this->run->created_at, 'd.m.Y H:i T'), // the zone of the installation (issue #86)
                'items'        => array_map($line, $this->keys),
                'otherFailing' => array_map($line, array_values(array_diff($failing, $this->keys))),
                'warnings'     => array_map($line, $this->run->keysWith('warn')),
                'statusUrl'    => rtrim((string) config('app.frontend_url'), '/') . '/admin/core/system-status',
            ],
        );
    }

    /**
     * @description Stored result of a check of the run.
     * @param string $key Key of the check.
     * @return array<string, mixed>|null
     */
    private function check(string $key): ?array
    {
        foreach ($this->run->checks ?? [] as $check) {
            if (($check['key'] ?? null) === $key) {
                return $check;
            }
        }

        return null;
    }

    /**
     * @description Name of the installation: the company name and the host of the public address.
     * @return string
     */
    public static function installation(): string
    {
        $host = parse_url((string) (config('app.frontend_url') ?: config('app.url')), PHP_URL_HOST);
        $name = (string) (CompanyContactInfo::get()['companyName'] ?? config('app.name'));

        return is_string($host) && $host !== '' ? "{$name} - {$host}" : $name;
    }
}
