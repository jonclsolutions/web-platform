<?php

/**
 * @file PasswordResetRequested.php
 * @path app/Mail/Auth/PasswordResetRequested.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description E-mail with the link to the frontend page for setting a new password.
 *              The RAW token exists only here (in the e-mail); the database stores its hash.
 */

namespace App\Mail\Auth;

use App\Models\User;
use App\Support\Mail\CompanyContactInfo;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PasswordResetRequested extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param User $user Account whose password is to be reset.
     * @param string $resetUrl Link with the one-time token.
     * @param int $expiresInMinutes Validity of the link.
     * @param bool $sentByAdministrator True when an administrator sent the link (accounts audit
     *   AC-06) - the text says so instead of "we've received your request".
     */
    public function __construct(
        public User $user,
        public string $resetUrl,
        public int $expiresInMinutes,
        public bool $sentByAdministrator = false,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->sentByAdministrator ? 'Set a new password for your account' : 'Password reset request',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.auth.password-reset',
            with: CompanyContactInfo::get(),
        );
    }
}
