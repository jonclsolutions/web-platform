<?php
/**
 * @file SalesOrderResource.php
 * @path app/Apps/ProjectPortal/Http/Resources/SalesOrderResource.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Resource transformation for sales orders linked to leads.
 * @note The author of the record for the admin (issue #82): WithAuthorship.
 */

namespace App\Apps\ProjectPortal\Http\Resources;

use App\Http\Resources\Core\CoreAttachmentResource;
use App\Support\Legal\LegalDocuments;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\Concerns\WithAuthorship;

/**
 * @description Transforms SalesOrder model data, resolving attachment collection and optional lead relationship.
 */
class SalesOrderResource extends JsonResource
{
    use WithAuthorship;

    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                         => $this->id,
            'lead_id'                    => $this->lead_id,
            'salesman_name'              => $this->salesman_name,
            'ico'                        => $this->ico,
            'client_name'                => $this->client_name,
            'client_address'             => $this->client_address,
            'client_phone'               => $this->client_phone,
            'client_email'               => $this->client_email,
            'lang'                       => $this->lang,
            'order_description'          => $this->order_description,
            'data_processing_agreement'  => (bool) $this->data_processing_agreement,
            'tos_agreement'              => (bool) $this->tos_agreement,
            // Proof of the consents (VP-13): when + the versions of the privacy policy and the terms
            // the client agreed to (null = not recorded - an order sent before the audit).
            'consent_at'                 => AppTime::api($this->consent_at),
            'privacy_policy'             => LegalDocuments::versionSummary($this->privacy_policy_version_id),
            'terms'                      => LegalDocuments::versionSummary($this->terms_version_id),
            'internal_note'              => $this->internal_note,
            // Project created from the order (null = none yet) - list column and filter of the admin.
            'project_id'                 => $this->whenLoaded('project', fn () => $this->project?->id),
            'attachments'                => CoreAttachmentResource::collection($this->whenLoaded('attachments')),
            'created_at'                 => AppTime::api($this->created_at),
            'updated_at'                 => AppTime::api($this->updated_at),
            'lead'                       => new SalesLeadResource($this->whenLoaded('lead')),
        ] + $this->authorshipFields($request);
    }
}
