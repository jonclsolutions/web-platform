<?php
/**
 * @file HelpdeskMessage.php
 * @path app/Apps/Helpdesk/Models/HelpdeskMessage.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A message of a report: a reply of the client or of the team, or an internal note.
 * @dependencies HelpdeskTicket, CoreAttachment.
 */

namespace App\Apps\Helpdesk\Models;

use App\Models\Core\CoreAttachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * @property int    $id
 * @property int    $ticket_id
 * @property string $author       client | team
 * @property bool   $is_internal
 * @property string $author_name
 * @property string $body
 * @property Carbon $created_at
 */
class HelpdeskMessage extends Model
{
    public const AUTHOR_CLIENT = 'client';
    public const AUTHOR_TEAM = 'team';

    /** @description What people wrote - masked in logs. */
    public const AUDIT_MASKED = ['body', 'author_name'];

    protected $table = 'helpdesk_messages';

    protected $fillable = ['ticket_id', 'author', 'is_internal', 'author_name', 'body'];

    protected $casts = ['is_internal' => 'boolean'];

    /** @return BelongsTo<HelpdeskTicket, self> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(HelpdeskTicket::class, 'ticket_id');
    }

    /** @return MorphMany<CoreAttachment> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(CoreAttachment::class, 'attachable');
    }
}
