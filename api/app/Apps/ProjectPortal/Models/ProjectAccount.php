<?php
/**
 * @file ProjectAccount.php
 * @path app/Apps/ProjectPortal/Models/ProjectAccount.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Client account of the project portal. The administration creates it (login name,
 *   display name, password, optional e-mail) and is the only one who can change it: the client
 *   cannot change the password or anything else; a forgotten password is reset by the
 *   administration (which ends the account's sessions). Signs in with the project's link + login
 *   name + password; every message, sign-in and session of the client belongs to an account. The
 *   only things the client sets itself (portal, "My account") are its e-mail, the language of the
 *   e-mails and which notifications it wants - all off by default. An account signs in with its
 *   password (optional - an invited account may have none) or with a one-time code / link sent to
 *   its e-mail (ProjectLoginCode: invitation, "send me a code").
 * @property string $username Login name - unique within the project, lower case.
 * @property string $password_hash Bcrypt hash (never returned by the API).
 * @property bool $notify_replies E-mail about a new reply of the supplier (opt-in by the client).
 * @property bool $notify_checkpoint_status E-mail about a checkpoint status change (opt-in by the client).
 * @property bool $notify_checkpoint_dates E-mail about a new / changed checkpoint due date (opt-in by the client).
 * @property bool $notify_updates E-mail about a published update of the supplier (opt-in by the client).
 * @property bool $notify_approvals E-mail about a new approval request (opt-in by the client).
 * @property string $language Language of those e-mails ('cz' | 'en').
 * @property \Illuminate\Support\Carbon|null $email_verified_at The e-mail was proven by a code / link.
 * @property string|null $pending_email New address the client typed, used only after the code / link
 *   sent to it confirms it (audit of the public part 2026-11, VP-09).
 * @property \Illuminate\Support\Carbon|null $pending_email_requested_at When the change was asked for.
 * @property \Illuminate\Support\Carbon|null $news_seen_at Until when the client has seen the news.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - a part, its changes go into the history of
 *   its record (historyParent()).
 * @dependencies Project, ProjectSession
 */

namespace App\Apps\ProjectPortal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;

class ProjectAccount extends Model
{
    use HasAuthorship, HasHistory;

    /** @description Attributes the application changes by itself - no author / history change (issue #82). */
    public const UNTRACKED_ATTRIBUTES = ['last_login_at', 'news_seen_at', 'ui_theme'];

    /** @description Database table of the model. */
    protected $table = 'project_portal_project_accounts';

    /**
     * @description Personal data: the audit log notes that these attributes changed, never their
     *   values (App\Support\Audit\ModelChanges) - an erased / purged record leaves no copy in the logs.
     */
    public const AUDIT_MASKED = ['display_name', 'email', 'pending_email'];

    /**
     * @description A person: deleted for good, its entries in the history of the project lose its
     *   name and personal values (RecordHistory::scrubPart(), audit 2026-12-03 #24 / #34).
     */
    public const HISTORY_PERSON = true;

    /** @description Languages of the notification e-mails. */
    public const LANGUAGES = ['cz', 'en'];

    /**
     * @description Notification switches the client sets in the portal, by the kind of the e-mail
     *   (ProjectClientUpdateMail::KIND_*) they allow.
     */
    public const NOTIFICATIONS = [
        'reply'           => 'notify_replies',
        'checkpoint'      => 'notify_checkpoint_status',
        'checkpoint_date' => 'notify_checkpoint_dates',
        'update'          => 'notify_updates',
        'approval'        => 'notify_approvals',
    ];

    /** @description Length of a generated password. */
    public const GENERATED_PASSWORD_LENGTH = 14;

    protected $fillable = [
        'project_id',
        'username',
        'display_name',
        'email',
        'notify_replies',
        'notify_checkpoint_status',
        'notify_checkpoint_dates',
        'notify_updates',
        'notify_approvals',
        'language',
        'ui_theme',
    ];

    protected $hidden = [
        'password_hash',
    ];

    protected $casts = [
        'notify_replies'           => 'boolean',
        'notify_checkpoint_status' => 'boolean',
        'notify_checkpoint_dates'  => 'boolean',
        'notify_updates'           => 'boolean',
        'notify_approvals'         => 'boolean',
        'email_verified_at'        => 'datetime',
        'pending_email_requested_at' => 'datetime',
        'invited_at'               => 'datetime',
        'news_seen_at'             => 'datetime',
        'password_set_at' => 'datetime',
        'last_login_at'   => 'datetime',
    ];

    /**
     * @description A changed e-mail is not proven any more (a code / link proves it again); a new
     *   address set otherwise (the administration) drops a change the client is still confirming.
     * @return void
     */
    protected static function booted(): void
    {
        static::saving(function (self $account) {
            // The waiting address that was just confirmed (ProjectAccountEmail::confirm()) is proven.
            $confirmed = $account->getOriginal('pending_email') !== null
                && mb_strtolower((string) $account->getOriginal('pending_email')) === mb_strtolower((string) $account->email);
            if ($account->exists && $account->isDirty('email') && !$account->isDirty('email_verified_at') && !$confirmed) {
                $account->email_verified_at = null;
            }
            if ($account->exists && $account->isDirty('email') && !$account->isDirty('pending_email')) {
                $account->pending_email = null;
                $account->pending_email_requested_at = null;
            }
        });
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(ProjectSession::class, 'account_id');
    }

    public function loginCodes(): HasMany
    {
        return $this->hasMany(ProjectLoginCode::class, 'account_id');
    }

    /**
     * @description The account has a password (else it signs in by a code / link only).
     * @return bool
     */
    public function hasPassword(): bool
    {
        return !empty($this->password_hash);
    }

    /**
     * @description The account has an e-mail a code / invitation can be sent to.
     * @return bool
     */
    public function hasEmail(): bool
    {
        return !empty($this->email);
    }

    /**
     * @description Login names are compared in lower case without surrounding spaces.
     * @param string|null $value Login name as entered.
     * @return void
     */
    public function setUsernameAttribute(?string $value): void
    {
        $this->attributes['username'] = Str::lower(trim((string) $value));
    }

    /**
     * @description Turns every notification off (the e-mail was removed or changed by the
     *   administration - the client confirms the new address by turning them on again).
     * @return void
     */
    public function disableNotifications(): void
    {
        foreach (self::NOTIFICATIONS as $column) {
            $this->{$column} = false;
        }
    }

    /**
     * @description A random password for a new account / a reset (letters and digits, no symbols
     *   that are easy to mistype when the client copies it from a message).
     * @return string Plaintext password.
     */
    public static function generatePassword(): string
    {
        return Str::password(self::GENERATED_PASSWORD_LENGTH, symbols: false);
    }

    /**
     * @description Stores a new password (hash only) - the caller passes the plaintext on to the
     *   client once; it is never readable again.
     * @param string $plaintext New password.
     * @return void
     */
    public function setPassword(string $plaintext): void
    {
        $this->password_hash = Hash::make($plaintext);
        $this->password_set_at = now();
    }

    /**
     * @description Checks a password of a sign-in. A stored value that is not a hash of the
     *   configured algorithm (damaged / foreign data) is a failed sign-in, never an error.
     * @param string $plaintext Password as entered.
     * @return bool
     */
    public function verifyPassword(string $plaintext): bool
    {
        if (!$this->hasPassword()) {
            return false;
        }
        try {
            return Hash::check($plaintext, (string) $this->password_hash);
        } catch (\RuntimeException) {
            return false;
        }
    }

    /**
     * @description The record whose history shows the changes of this part (HasHistory, issue #82).
     * @return array{0: class-string, 1: int|null}
     */
    public function historyParent(): ?array
    {
        return [Project::class, $this->project_id];
    }
}
