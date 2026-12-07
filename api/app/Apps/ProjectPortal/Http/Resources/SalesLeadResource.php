<?php
/**
 * @file SalesLeadResource.php
 * @path app/Apps/ProjectPortal/Http/Resources/SalesLeadResource.php
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Resource transformation for sales leads.
 * @note The author of the record for the admin (issue #82): WithAuthorship.
 */

namespace App\Apps\ProjectPortal\Http\Resources;

use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\Concerns\WithAuthorship;

/**
 * @description Transforms SalesLead model data into a structured format for sales tracking and CRM integration.
 */
class SalesLeadResource extends JsonResource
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
            'id'                 => $this->id,
            'user_id'            => $this->user_id,
            'salesman_name'      => $this->salesman_name,
            'salesman'           => [
                'id'   => $this->user_id,
                'name' => $this->salesman_name,
            ],
            'subject_name'       => $this->subject_name,
            'first_contact_date' => $this->first_contact_date?->format('Y-m-d'),
            'contact_person'     => $this->contact_person,
            'contact_email'      => $this->contact_email,
            'contact_phone'      => $this->contact_phone,
            'contact_other'      => $this->contact_other,
            'location'           => $this->location,
            'source_channel'     => $this->source_channel,
            'source_url'         => $this->source_url,
            'description'        => $this->description,
            'priority'           => $this->priority ?? 'neutral',  // slug vocabulary (finding #52)
            'status'             => $this->status ?? 'new',
            'last_contact_date'  => $this->last_contact_date?->format('Y-m-d'),
            'next_step'          => $this->next_step,
            'rejection_reason'   => $this->rejection_reason,
            'created_at'         => AppTime::api($this->created_at),
            'updated_at'         => AppTime::api($this->updated_at),
            'deleted_at'         => AppTime::api($this->deleted_at),
        ] + $this->authorshipFields($request);
    }
}
