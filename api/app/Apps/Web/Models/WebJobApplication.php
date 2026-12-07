<?php
/**
 * @file WebJobApplication.php
 * @path app/Apps/Web/Models/WebJobApplication.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Model representing a job application submission.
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
 * @description Manages applicant data, contact details, and resume storage for career opportunities.
 * * @property int $id Unique identifier.
 * @property string $email Candidate email address.
 * @property string|null $cv_path Legacy path to a CV uploaded before the attachments refactor.
 * @property \Illuminate\Support\Carbon|null $privacy_consent_at When the applicant gave the consent (public form).
 * @property int|null $privacy_policy_version_id Published privacy policy the consent was given to (document_versions.id).
 */
class WebJobApplication extends Model
{
use SoftDeletes, HasAuthorship, HasHistory;

    /** @description Column of the legacy single file (public disk) - deleted with the attachments. */
    public const LEGACY_FILE_COLUMN = 'cv_path';

    /**
     * @description Personal data: the audit log notes that these attributes changed, never their
     *   values (App\Support\Audit\ModelChanges) - an erased / purged record leaves no copy in the logs.
     */
    public const AUDIT_MASKED = ['first_name', 'last_name', 'email', 'phone', 'message', 'cv_path', 'internal_note'];

/**
     * @var array<int, string> The attributes that are mass assignable.
     */
protected $fillable = [
'first_name',
'last_name',
'email',
'phone',
'position_name',
'message',
'cv_path',
'state',
'internal_note',
// Proof of the consent - set by the server for the public form only (VP-13).
'privacy_consent_at',
'privacy_policy_version_id',
    ];

    /** @var array<string, string> Casts of the attributes. */
    protected $casts = [
        'privacy_consent_at'        => 'datetime',
        'privacy_policy_version_id' => 'integer',
    ];

    /**
     * @description Polymorphic relation to the current CV attachment(s).
     *              storeSingleAttachment() guarantees at most one row here.
     * @return MorphMany
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(CoreAttachment::class, 'attachable');
    }
}
