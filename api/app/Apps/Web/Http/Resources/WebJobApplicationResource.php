<?php
/**
 * @file WebJobApplicationResource.php
 * @path app/Apps/Web/Http/Resources/WebJobApplicationResource.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Resource transformation for job application submissions.
 * @note The author of the record for the admin (issue #82): WithAuthorship.
 */

namespace App\Apps\Web\Http\Resources;

use App\Http\Resources\Core\CoreAttachmentResource;
use App\Support\Legal\LegalDocuments;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\Concerns\WithAuthorship;

/**
 * @description Transforms WebJobApplication model data, including the current CV attachment (if any).
 */
class WebJobApplicationResource extends JsonResource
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
'id'            => $this->id,
'first_name'    => $this->first_name,
'last_name'     => $this->last_name,
'full_name'     => "{$this->first_name} {$this->last_name}",
'email'         => $this->email,
'phone'         => $this->phone,
'position_name' => $this->position_name,
'message'       => $this->message,
'attachments'   => CoreAttachmentResource::collection($this->whenLoaded('attachments')),
'state'         => $this->state,
'internal_note' => $this->internal_note,
// Proof of the consent of the public form (VP-13): when + the privacy policy version (null = not recorded).
'privacy_consent_at' => $this->privacy_consent_at?->format('Y-m-d H:i:s'),
'privacy_policy'     => LegalDocuments::versionSummary($this->privacy_policy_version_id),
'created_at'    => $this->created_at?->format('Y-m-d H:i:s'),
'updated_at'    => $this->updated_at?->format('Y-m-d H:i:s'),
'deleted_at'    => $this->deleted_at?->format('Y-m-d H:i:s'),
        ] + $this->authorshipFields($request);
    }
}