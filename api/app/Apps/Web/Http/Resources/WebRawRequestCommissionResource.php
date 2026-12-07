<?php
/**
 * @file WebRawRequestCommissionResource.php
 * @path app/Apps/Web/Http/Resources/WebRawRequestCommissionResource.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Resource transformation for raw commission requests.
 * @note The author of the record for the admin (issue #82): WithAuthorship.
 */

namespace App\Apps\Web\Http\Resources;

use App\Http\Resources\Core\CoreAttachmentResource;
use App\Support\Legal\LegalDocuments;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\Concerns\WithAuthorship;

/**
 * @description Transforms raw request commission data, including the attachment collection.
 */
class WebRawRequestCommissionResource extends JsonResource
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
            'id'                => $this->id,
            'thema'             => $this->thema,
            'contact_email'     => $this->contact_email,
            'contact_phone'     => $this->contact_phone,
            'order_description' => $this->order_description,
            'status'            => $this->status,
            'priority'          => $this->priority,
            'note'              => $this->note,
            // Proof of the consent of the public form (VP-13): when + the privacy policy version (null = not recorded).
            'privacy_consent_at' => AppTime::api($this->privacy_consent_at),
            'privacy_policy'     => LegalDocuments::versionSummary($this->privacy_policy_version_id),
            'attachments'       => CoreAttachmentResource::collection($this->whenLoaded('attachments')),
            'created_at'        => AppTime::api($this->created_at),
            'updated_at'        => AppTime::api($this->updated_at),
            'deleted_at'        => AppTime::api($this->deleted_at),
        ] + $this->authorshipFields($request);
    }
}
