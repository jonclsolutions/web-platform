<?php
/**
 * @file HelpdeskSession.php
 * @path app/Apps/Helpdesk/Models/HelpdeskSession.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One entry to the public page /helpdesk: by the support code of a project, by a
 *   one-time link sent to the address of a contact, by the link of one report, or by
 *   the button of the client's administration (one-time link too). What it may report is worked out on every
 *   request, so a closed project, a new support code or a removed contact end it at once.
 * @security The link and the session are random tokens stored only as SHA-256; the link works once.
 * @dependencies HelpdeskProject, HelpdeskTicket.
 */

namespace App\Apps\Helpdesk\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int         $id
 * @property string      $source      code | email | ticket | button
 * @property int|null    $project_id
 * @property int|null    $ticket_id   Of the link of one report
 * @property string      $email
 * @property string      $lang
 * @property string|null $reporter_name Of the button
 * @property string|null $place
 * @property string|null $version
 * @property string|null $link_hash
 * @property string|null $token_hash
 * @property Carbon      $expires_at
 * @property Carbon      $created_at
 */
class HelpdeskSession extends Model
{
    public const SOURCE_CODE = 'code';
    public const SOURCE_EMAIL = 'email';
    public const SOURCE_TICKET = 'ticket';
    public const SOURCE_BUTTON = 'button';

    /** @description Life of the link of the e-mail and of a session (minutes), of the link of the button. */
    public const LINK_MINUTES = 15;
    public const BUTTON_LINK_MINUTES = 5;
    public const SESSION_MINUTES = 480;

    /** @description A link / session token: 64 hex. */
    public const TOKEN_PATTERN = '/^[0-9a-f]{64}$/';

    protected $table = 'helpdesk_sessions';

    protected $fillable = ['source', 'project_id', 'ticket_id', 'email', 'lang', 'reporter_name', 'place', 'version', 'link_hash', 'token_hash', 'expires_at'];

    protected $hidden = ['link_hash', 'token_hash'];

    protected $casts = ['expires_at' => 'datetime'];

    /**
     * @description Whether the entry is of a known person of the client (not only the code).
     * @return bool
     */
    public function isVerified(): bool
    {
        return $this->source === self::SOURCE_EMAIL || $this->source === self::SOURCE_BUTTON;
    }

    /**
     * @description The reports this entry may see: all of his projects and his general questions for a
     *   contact, the one of the link; none for the code.
     * @return Builder<HelpdeskTicket>
     */
    public function tickets(): Builder
    {
        $query = HelpdeskTicket::query();
        if ($this->source === self::SOURCE_TICKET) {
            return $query->where('id', $this->ticket_id);
        }
        if ($this->source === self::SOURCE_CODE) {
            return $query->whereRaw('1 = 0');
        }
        $projects = $this->projects()->modelKeys();
        if ($this->source === self::SOURCE_BUTTON) {
            return $query->whereIn('project_id', $projects);
        }

        return $query->where(fn (Builder $any) => $any->whereIn('project_id', $projects)
            ->orWhere(fn (Builder $own) => $own->whereNull('project_id')->where('reporter_email', $this->email)));
    }

    /**
     * @description Whether the entry still leads somewhere.
     * @return bool
     */
    public function isAlive(): bool
    {
        return $this->source === self::SOURCE_TICKET
            ? (bool) HelpdeskTicket::query()->find($this->ticket_id)?->reporterMaySee()
            : $this->projects()->isNotEmpty();
    }

    /**
     * @description The open projects this entry may report about; empty = the entry has ended.
     * @return Collection<int, HelpdeskProject>
     */
    public function projects(): Collection
    {
        $query = HelpdeskProject::query()->where('is_closed', false)->orderBy('name')->orderBy('id');
        if ($this->source === self::SOURCE_TICKET) {
            return $query->whereRaw('1 = 0')->get();
        }
        if ($this->source === self::SOURCE_CODE) {
            // entered with a code that has been replaced since = over
            return $query->where('id', $this->project_id)
                ->where('support_code_changed_at', '<=', $this->created_at)->get();
        }

        if ($this->source === self::SOURCE_BUTTON) {
            // clicked with a key that has been replaced or removed since = over
            return $query->where('id', $this->project_id)->where('secret_changed_at', '<=', $this->created_at)->get();
        }

        return $query->whereHas('contacts', fn ($contacts) => $contacts->where('email', $this->email))->get();
    }

    /**
     * @description A one-time link of a contact.
     * @param string $email Address of the contact.
     * @param string $lang Language of the page.
     * @return string The token for the link.
     */
    public static function newLink(string $email, string $lang): string
    {
        $token = bin2hex(random_bytes(32));
        self::create(['source' => self::SOURCE_EMAIL, 'email' => $email, 'lang' => $lang, 'link_hash' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(self::LINK_MINUTES)]);

        return $token;
    }

    /**
     * @description A one-time link of the button of a project.
     * @param HelpdeskProject $project Project of the key.
     * @param array{email: string, reporter_name: string, place: string|null, version: string|null, lang: string} $values
     * @return string The token for the link.
     */
    public static function newButtonLink(HelpdeskProject $project, array $values): string
    {
        $token = bin2hex(random_bytes(32));
        self::create($values + ['source' => self::SOURCE_BUTTON, 'project_id' => $project->id, 'link_hash' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(self::BUTTON_LINK_MINUTES)]);

        return $token;
    }

    /**
     * @description Opens a link: it stops working and the row becomes a session. Two openings at the
     *   same time - only one succeeds.
     * @param string $link Token of the link.
     * @return array{0: self, 1: string}|null [session, its token]
     */
    public static function openLink(string $link): ?array
    {
        if (preg_match(self::TOKEN_PATTERN, $link) !== 1) {
            return null;
        }
        $token = bin2hex(random_bytes(32));
        $opened = self::query()->where('link_hash', hash('sha256', $link))->where('expires_at', '>', now())
            ->update(['link_hash' => null, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes(self::SESSION_MINUTES)]);

        return $opened === 1 ? [self::ofToken($token), $token] : null;
    }

    /**
     * @description A session of the support code.
     * @param HelpdeskProject $project Project of the code.
     * @param string $email Address for the answer.
     * @param string $lang Language of the page.
     * @return array{0: self, 1: string} [session, its token]
     */
    public static function ofCode(HelpdeskProject $project, string $email, string $lang): array
    {
        $token = bin2hex(random_bytes(32));

        return [self::create(['source' => self::SOURCE_CODE, 'project_id' => $project->id, 'email' => $email, 'lang' => $lang,
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes(self::SESSION_MINUTES)]), $token];
    }

    /**
     * @description A session of the link of one report.
     * @param HelpdeskTicket $ticket The report.
     * @return array{0: self, 1: string} [session, its token]
     */
    public static function ofTicket(HelpdeskTicket $ticket): array
    {
        $token = bin2hex(random_bytes(32));

        return [self::create(['source' => self::SOURCE_TICKET, 'ticket_id' => $ticket->id, 'email' => $ticket->reporter_email, 'lang' => $ticket->lang,
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes(self::SESSION_MINUTES)]), $token];
    }

    /**
     * @description A session of the cookie, null when unknown or expired.
     * @param string $token Value of the cookie.
     * @return self|null
     */
    public static function ofToken(string $token): ?self
    {
        return preg_match(self::TOKEN_PATTERN, $token) !== 1 ? null
            : self::query()->where('token_hash', hash('sha256', $token))->where('expires_at', '>', now())->first();
    }
}
