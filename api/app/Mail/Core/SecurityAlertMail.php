<?php

/**
 * @file SecurityAlertMail.php
 * @path app/Mail/Core/SecurityAlertMail.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Alert of a critical security event (SecurityAlerts, SE-03) - the type, the time, the
 *   IP address and the page of the request, with a link to the event in the monitoring. No e-mail
 *   addresses or other personal data of the attacked account (they stay in the administration).
 *   KIND_PROBING (issue #84): one IP keeps trying to inject attack code - the same e-mail with its
 *   own heading (not "critical") and the window per IP.
 * @dependencies emails/core/security-alert.blade.php, CompanyContactInfo (brand / footer),
 *   config app.frontend_url (link).
 */

namespace App\Mail\Core;

use App\Models\Core\CoreSecurityEvent;
use App\Support\Mail\CompanyContactInfo;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SecurityAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @description A critical event (SecurityAlerts::critical()). */
    public const KIND_CRITICAL = 'critical';

    /** @description A repeated injection attempt of one IP (SecurityAlerts::probing()). */
    public const KIND_PROBING = 'probing';

    /**
     * @param CoreSecurityEvent $event The critical event.
     * @param int $windowMinutes Other events of the type (of the IP for KIND_PROBING) within this
     *   time are not e-mailed.
     * @param string $kind KIND_CRITICAL or KIND_PROBING.
     */
    public function __construct(
        public CoreSecurityEvent $event,
        public int $windowMinutes,
        public string $kind = self::KIND_CRITICAL,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: ($this->kind === self::KIND_PROBING ? 'Repeated attack attempt: ' : 'Security alert: ')
                . self::typeLabel($this->event->event_type),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.core.security-alert',
            with: CompanyContactInfo::get() + [
                'typeLabel' => self::typeLabel($this->event->event_type),
                'eventUrl'  => rtrim((string) config('app.frontend_url'), '/') . '/admin/core/security-events?record=' . $this->event->id,
            ],
        );
    }

    /**
     * @description Readable name of an event type ("login_brute_force_suspected" → "Login brute force suspected").
     * @param string $type Event type.
     * @return string
     */
    public static function typeLabel(string $type): string
    {
        return ucfirst(str_replace('_', ' ', $type));
    }
}
