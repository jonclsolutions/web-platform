<?php
/**
 * @file HelpdeskContact.php
 * @path app/Apps/Helpdesk/Models/HelpdeskContact.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A person of the client who may report without the support code: a link sent to this
 *   address opens the Helpdesk with the projects the address belongs to.
 * @dependencies HelpdeskProject.
 */

namespace App\Apps\Helpdesk\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int    $id
 * @property int    $project_id
 * @property string $name
 * @property string $email       Lower case
 */
class HelpdeskContact extends Model
{
    /** @description Personal values - masked in logs. */
    public const AUDIT_MASKED = ['name', 'email'];

    protected $table = 'helpdesk_contacts';

    protected $fillable = ['project_id', 'name', 'email'];

    /** @return BelongsTo<HelpdeskProject, self> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(HelpdeskProject::class, 'project_id');
    }
}
