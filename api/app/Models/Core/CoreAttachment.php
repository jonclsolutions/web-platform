<?php
/**
 * @file CoreAttachment.php
 * @path app/Models/Core/CoreAttachment.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Universal (polymorphic) attachment of the platform, reusable by every application
 * (e.g. inquiries, orders, job applications, project portal messages). `attachable_type` holds
 * the morph alias of the owning model (AppManifest::morphMap()), so the owning class may move.
 * @note Only `created_at` (no `updated_at`) - an attachment is never edited after the upload,
 * only added / deleted.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - a part of the record it is attached to (an
 *   added / removed attachment is in its history, historyParent()).
 */

namespace App\Models\Core;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;

class CoreAttachment extends Model
{
    use HasAuthorship, HasHistory;

    const UPDATED_AT = null;

    /** @var string The table keeps its original name. */
    protected $table = 'core_attachments';

    /**
     * @description Personal data: the audit log notes that these attributes changed, never their
     *   values (App\Support\Audit\ModelChanges) - an erased / purged record leaves no copy in the logs.
     */
    public const AUDIT_MASKED = ['original_filename'];

    /** @description Technical attributes left out of the history of its record (where it is stored, whose it is - the record shows it). */
    public const HISTORY_SKIPPED = ['disk', 'path', 'attachable_type', 'attachable_id'];

    protected $fillable = [
        'disk',
        'path',
        'original_filename',
        'mime_type',
        'size_bytes',
    ];

    protected $casts = [
        'size_bytes' => 'integer',
        'created_at' => 'datetime',
    ];

    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @description The record the attachment belongs to (HasHistory, issue #82) - its morph alias
     *   resolved to the model class; an owner without a history writes nothing.
     * @return array{0: string, 1: int|null}|null
     */
    public function historyParent(): ?array
    {
        $type = (string) $this->attachable_type;
        if ($type === '') {
            return null;
        }

        return [Relation::getMorphedModel($type) ?? $type, $this->attachable_id];
    }
}
