<?php
/**
 * @file CoreRecordHistory.php
 * @path app/Models/Core/CoreRecordHistory.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One entry of the history of a record (issue #82, RecordHistory): who changed what
 *   and when - the record (`record_type` / `record_id`, a part also its record `parent_type` /
 *   `parent_id` and its name `record_label`), the event, the changed fields `old → new`, the actor
 *   and the id of the request / job (`request_id`, the same as on its audit log rows).
 * @note Written only by RecordHistory; changed only when a part that is a person is deleted for
 *   good (RecordHistory::scrubPart() - its name and personal values go). Lives as long as its
 *   record (RecordHistory::forget(), PruneRecordHistoryCommand).
 * @property int $id
 * @property string $record_type History type (RecordHistory::types()).
 * @property int $record_id
 * @property string|null $record_label Name of a part in the history of its record.
 * @property string|null $parent_type History type of the record a part belongs to.
 * @property int|null $parent_id
 * @property string $event created | updated | deleted | restored | anonymized.
 * @property array|null $changes `[{field, old?, new?, hidden?, truncated?}]`.
 * @property string $actor_type user | system | public | unknown (Actor).
 * @property string $actor_label E-mail of the admin or the type.
 * @property int|null $actor_id Id of the admin.
 * @property string|null $request_id Id of the request / job.
 * @property \Illuminate\Support\Carbon $created_at
 * @dependencies RecordHistory, Actor.
 */

namespace App\Models\Core;

use Illuminate\Database\Eloquent\Model;

final class CoreRecordHistory extends Model
{
    /** @var string */
    protected $table = 'core_record_history';

    /** @var bool Only `created_at` - set by the application (booted()); no `updated_at` (an entry is changed only by scrubPart() / hideFields()). */
    public $timestamps = false;

    /** @var array<int, string> */
    protected $fillable = [
        'record_type', 'record_id', 'record_label', 'parent_type', 'parent_id', 'event', 'changes',
        'actor_type', 'actor_label', 'actor_id', 'request_id', 'created_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'record_id'  => 'integer',
        'parent_id'  => 'integer',
        'actor_id'   => 'integer',
        'changes'    => 'array',
        'created_at' => 'datetime',
    ];

    /**
     * @description A new entry gets the time of the application.
     * @return void
     */
    protected static function booted(): void
    {
        static::creating(function (CoreRecordHistory $entry): void {
            $entry->created_at ??= now();
        });
    }
}
