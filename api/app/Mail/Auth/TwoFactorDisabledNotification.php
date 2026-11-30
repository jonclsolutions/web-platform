<?php

/**
 * @file TwoFactorDisabledNotification.php
 * @path app/Mail/Auth/TwoFactorDisabledNotification.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Information e-mail (no link) to the owner of an account whose two-factor
 *   authentication someone else (a sysadmin) switched off - the owner learns about a weaker
 *   protection of the account he did not choose (accounts audit AC-03, 2026-11-29).
 * @dependencies emails/auth/two-factor-disabled.blade.php, CompanyContactInfo (brand / footer).
 */

namespace App\Mail\Auth;

use App\Models\User;
use App\Support\Mail\CompanyContactInfo;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class TwoFactorDisabledNotification extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param User $user Account whose 2FA was switched off.
     * @param string $changedAt Time of the change (display format).
     */
    public function __construct(
        public User $user,
        public string $changedAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Two-factor authentication of your account was turned off',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.auth.two-factor-disabled',
            with: CompanyContactInfo::get(),
        );
    }
}
