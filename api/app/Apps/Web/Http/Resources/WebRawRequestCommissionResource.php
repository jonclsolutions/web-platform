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
            'privacy_consent_at' => $this->privacy_consent_at?->format('Y-m-d H:i:s'),
            'privacy_policy'     => LegalDocuments::versionSummary($this->privacy_policy_version_id),
            'attachments'       => CoreAttachmentResource::collection($this->whenLoaded('attachments')),
            'created_at'        => $this->created_at?->format('Y-m-d H:i:s'),
            'updated_at'        => $this->updated_at?->format('Y-m-d H:i:s'),
            'deleted_at'        => $this->deleted_at?->format('Y-m-d H:i:s'),
        ] + $this->authorshipFields($request);
    }
}