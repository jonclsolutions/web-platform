<?php
/**
 * @file SalesOrder.php
 * @path app/Apps/ProjectPortal/Models/SalesOrder.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Order of the project portal (table project_portal_sales_orders) - sent by the
 *   client on the public order form, usually from the link of a sales lead; a project is created
 *   from it (Project::order_id).
 * @note Author of the record (issue #82): HasAuthorship - created_by_* / updated_by_*.
 * @note History of the record (issue #82): HasHistory - its own history (RecordHistory).
 */

namespace App\Apps\ProjectPortal\Models;

use App\Models\Core\CoreAttachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use App\Models\Concerns\HasAuthorship;
use App\Models\Concerns\HasHistory;


/**
 * @description Manages commercial sales order data linked to a specific sales lead.
 * @property int $id Unique identifier.
 * @property int $lead_id Foreign key to the originating lead.
 * @property string $client_email Contact email for the order.
 * @property bool $data_processing_agreement Whether the client accepted the GDPR data
 * processing consent at submission time.
 * @property bool $tos_agreement Whether the client accepted the terms of service at
 * submission time.
 * @property string|null $salesman_name Salesman of the lead (null = order without a lead).
 * @property string|null $internal_note Note of the team, never shown to the client.
 * @property \Illuminate\Support\Carbon|null $consent_at When the client gave both consents (the form was sent).
 * @property int|null $privacy_policy_version_id Privacy policy version agreed to (document_versions.id).
 * @property int|null $terms_version_id Terms version agreed to (document_versions.id).
 */
class SalesOrder extends Model
{
    use SoftDeletes, HasAuthorship, HasHistory;

    /** @var string The table of the model. */
    protected $table = 'project_portal_sales_orders';

    /**
     * @description Personal data: the audit log notes that these attributes changed, never their
     *   values (App\Support\Audit\ModelChanges) - an erased / purged record leaves no copy in the logs.
     */
    public const AUDIT_MASKED = ['client_name', 'client_address', 'client_phone', 'client_email', 'order_description', 'internal_note'];

    protected $fillable = [
        'lead_id',
        'client_name',
        'ico',
        'client_address',
        'client_phone',
        'client_email',
        'lang',
        'order_description',
        'salesman_name',
        'internal_note',
        'data_processing_agreement',
        'tos_agreement',
        // Proof of the consents (VP-13) - set by the server when the client sends the form.
        'consent_at',
        'privacy_policy_version_id',
        'terms_version_id',
    ];

    protected $casts = [
        'data_processing_agreement' => 'boolean',
        'tos_agreement'              => 'boolean',
        'consent_at'                 => 'datetime',
        'privacy_policy_version_id'  => 'integer',
        'terms_version_id'           => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(SalesLead::class, 'lead_id');
    }

    /**
     * @description Project created from the order (also one in the trash - an order has at most one).
     * @return HasOne
     */
    public function project(): HasOne
    {
        return $this->hasOne(Project::class, 'order_id')->withTrashed();
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(CoreAttachment::class, 'attachable');
    }

    /**
     * @description Orders no project was created from yet (the usual next step after an order).
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWithoutProject($query)
    {
        return $query->whereNotIn('id', Project::withTrashed()->whereNotNull('order_id')->select('order_id'));
    }
}
