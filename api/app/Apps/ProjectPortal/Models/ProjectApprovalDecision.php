<?php
/**
 * @file ProjectApprovalDecision.php
 * @path app/Apps/ProjectPortal/Models/ProjectApprovalDecision.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One decision of the client on an approval request (approved / changes requested)
 *   with its comment, the account and the time - kept even when the account is removed (the
 *   stored name stays). Never changed after it was written.
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - a part, its changes go into the history of
 *   its record (historyParent()).
 * @dependencies ProjectApproval, ProjectAccount
 */

namespace App\Apps\ProjectPortal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;

class ProjectApprovalDecision extends Model
{
    use HasAuthorship, HasHistory;

    /** @description Database table of the model. */
    protected $table = 'project_portal_project_approval_decisions';

    public const UPDATED_AT = null;

    /** @description The comment and the name are the client's text - masked in the audit log. */
    public const AUDIT_MASKED = ['comment', 'author_label'];

    protected $fillable = ['approval_id', 'decision', 'comment', 'account_id', 'author_label'];

    public function approval(): BelongsTo
    {
        return $this->belongsTo(ProjectApproval::class, 'approval_id');
    }

    /**
     * @description The project of the approval this decision belongs to (HasHistory, issue #82).
     * @return array{0: class-string, 1: int|null}
     */
    public function historyParent(): ?array
    {
        return [Project::class, ProjectApproval::whereKey($this->approval_id)->value('project_id')];
    }
}
