<?php
/**
 * @file WebRawRequestCommission.php
 * @path app/Apps/Web/Models/WebRawRequestCommission.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Model representing raw commission requests submitted from the web.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - its own history (RecordHistory).
 */

namespace App\Apps\Web\Models;

use App\Models\Core\CoreAttachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;

/**
 * @description Handles raw commission inquiry submissions, preserving contact info and order details.
 * @property int $id Unique identifier.
 * @property string $thema Subject of the commission.
 * @property string $lang Language the form was sent in (language of the confirmation e-mail).
 * @property \Illuminate\Support\Carbon|null $privacy_consent_at When the visitor gave the consent (public form).
 * @property int|null $privacy_policy_version_id Published privacy policy the consent was given to (document_versions.id).
 */
class WebRawRequestCommission extends Model
{
use SoftDeletes, HasAuthorship, HasHistory;

public $timestamps = true;

    /**
     * @description Personal data: the audit log notes that these attributes changed, never their
     *   values (App\Support\Audit\ModelChanges) - an erased / purged record leaves no copy in the logs.
     */
    public const AUDIT_MASKED = ['contact_email', 'contact_phone', 'order_description', 'note'];

protected $fillable = [
'thema',
'contact_email',
'contact_phone',
'order_description',
'status',
'priority',
'note',
'lang',
// Proof of the consent - set by the server for the public form only (VP-13).
'privacy_consent_at',
'privacy_policy_version_id',
    ];

protected $casts = [
'privacy_consent_at' => 'datetime',
'privacy_policy_version_id' => 'integer',
'created_at' => 'datetime',
'updated_at' => 'datetime',
'deleted_at' => 'datetime',
    ];

public function attachments(): MorphMany
    {
return $this->morphMany(CoreAttachment::class, 'attachable');
    }
}
