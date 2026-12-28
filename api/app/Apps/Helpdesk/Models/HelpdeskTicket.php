<?php
/**
 * @file HelpdeskTicket.php
 * @path app/Apps/Helpdesk/Models/HelpdeskTicket.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A report of a client: an error, a question, something that does not match, or an idea.
 * @dependencies HelpdeskProject, CoreAttachment.
 */

namespace App\Apps\Helpdesk\Models;

use App\Models\Core\CoreAttachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * @property int         $id
 * @property string      $number          HD-2026-0001
 * @property int|null    $project_id      null = a general question of a contact
 * @property string      $source
 * @property bool        $is_verified
 * @property string      $type            TYPES
 * @property string|null $impact          IMPACTS, only for TYPES_WITH_IMPACT
 * @property string      $status
 * @property string      $description
 * @property string      $reporter_name
 * @property string      $reporter_email
 * @property string|null $place
 * @property string|null $happened
 * @property string|null $version
 * @property string|null $browser
 * @property string      $lang
 * @property int|null    $privacy_policy_version_id
 * @property string      $priority        PRIORITIES, set by the team
 * @property Carbon|null $resolved_at
 * @property Carbon      $created_at
 */
class HelpdeskTicket extends Model
{
    public const TYPES = ['bug', 'question', 'mismatch', 'idea'];

    /** @description Kinds that ask how much it hinders the work. */
    public const TYPES_WITH_IMPACT = ['bug', 'mismatch'];

    public const IMPACTS = ['blocked', 'limited', 'minor'];

    public const STATUS_NEW = 'new';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_WAITING = 'waiting';
    public const STATUS_RESOLVED = 'resolved';

    /** @description States: new, being solved, waiting for the client, resolved. */
    public const STATUSES = [self::STATUS_NEW, self::STATUS_IN_PROGRESS, self::STATUS_WAITING, self::STATUS_RESOLVED];

    public const PRIORITIES = ['low', 'normal', 'high'];

    /** @description The token of the link of a report: number.64 hex. */
    public const LINK_PATTERN = '/^(HD-\d{4}-\d{4,8})\.([0-9a-f]{64})$/';

    /** @description Folder of the attachments on the private disk. */
    public const ATTACHMENT_FOLDER = 'helpdesk/tickets';

    /** @description Personal values and what the client wrote - masked in logs. */
    public const AUDIT_MASKED = ['reporter_name', 'reporter_email', 'description', 'place'];

    protected $table = 'helpdesk_tickets';

    protected $fillable = ['number', 'project_id', 'source', 'is_verified', 'type', 'impact', 'status', 'description', 'reporter_name', 'reporter_email',
        'place', 'happened', 'version', 'browser', 'lang', 'privacy_policy_version_id',
        'priority', 'resolved_at'];

    protected $casts = ['is_verified' => 'boolean', 'resolved_at' => 'datetime'];

    /** @return BelongsTo<HelpdeskProject, self> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(HelpdeskProject::class, 'project_id');
    }

    /** @return MorphMany<CoreAttachment> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(CoreAttachment::class, 'attachable');
    }

    /** @return HasMany<HelpdeskMessage> */
    public function messages(): HasMany
    {
        return $this->hasMany(HelpdeskMessage::class, 'ticket_id')->orderBy('id');
    }

    /**
     * @description Sets the state with the day of the solution; not saved.
     * @param string $status One of STATUSES.
     * @return void
     */
    public function moveTo(string $status): void
    {
        if ($status !== $this->status) {
            $this->resolved_at = $status === self::STATUS_RESOLVED ? now() : null;
        }
        $this->status = $status;
    }

    /**
     * @description The token of the link to this report (e-mails to the reporter). Worked out from
     *   the application key, so nothing is stored.
     * @return string number.64 hex
     */
    public function linkToken(): string
    {
        return $this->number . '.' . hash_hmac('sha256', "helpdesk-ticket:{$this->id}:{$this->number}", (string) config('app.key'));
    }

    /**
     * @description The report of a link. The link of a report of a contact works only while he is a
     *   contact of its project.
     * @param string $token Token of the address.
     * @return self|null
     */
    public static function ofLink(string $token): ?self
    {
        if (preg_match(self::LINK_PATTERN, $token, $parts) !== 1) {
            return null;
        }
        $ticket = self::query()->where('number', $parts[1])->first();

        return $ticket !== null && hash_equals($ticket->linkToken(), $token) && $ticket->reporterMaySee() ? $ticket : null;
    }

    /**
     * @description Whether the reporter may still see the report by its link.
     * @return bool
     */
    public function reporterMaySee(): bool
    {
        // only the link of a contact depends on the list of the contacts (the button has its own accounts)
        return $this->source !== HelpdeskSession::SOURCE_EMAIL || $this->project_id === null
            || HelpdeskContact::query()->where('project_id', $this->project_id)->where('email', $this->reporter_email)->exists();
    }

    /**
     * @description Whether the client may still answer: a closed project takes nothing new.
     * @return bool
     */
    public function takesAnswers(): bool
    {
        return !$this->project?->is_closed;
    }

    /**
     * @description The next free number of the year (HD-2026-0001). Two reports at the same time may
     *   get the same one - the unique index refuses the second, the caller tries again.
     * @return string
     */
    public static function nextNumber(): string
    {
        $prefix = 'HD-' . now()->year . '-';
        // by the length first: HD-2026-10000 comes after HD-2026-9999
        $last = self::query()->where('number', 'like', $prefix . '%')->orderByRaw('LENGTH(number) DESC')->orderByDesc('number')->value('number');

        return $prefix . str_pad((string) ((int) substr((string) $last, strlen($prefix)) + 1), 4, '0', STR_PAD_LEFT);
    }
}
