<?php
/**
 * @file CoreSecurityEventResource.php
 * @path app/Http/Resources/Core/CoreSecurityEventResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description JSON representation of a security event for the admin - with its account (`user`),
 *   who evaluated it last (`reviewed_by` / `reviewed_at`) and whether it may be deleted (2026-11-29).
 * @dependencies CoreSecurityEvent (DELETABLE_STATUSES; relations user / reviewer when loaded).
 */

namespace App\Http\Resources\Core;

use App\Models\Core\CoreSecurityEvent;
use Illuminate\Http\Resources\Json\JsonResource;

class CoreSecurityEventResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id'            => $this->id,
            'event_type'    => $this->event_type,
            'severity'      => $this->severity,
            'ip_address'    => $this->ip_address,
            'user_agent'    => $this->user_agent,
            'route'         => $this->route,
            'method'        => $this->method,
            'user_id'       => $this->user_id,
            'occurrences'   => $this->occurrences,
            'status'        => $this->status,
            'notes'         => $this->notes,
            // the account of the event (when it was signed in or named) - the admin links to it
            'user'          => $this->whenLoaded('user', fn () => $this->user ? [
                'id' => $this->user->id, 'full_name' => $this->user->full_name, 'user_email' => $this->user->user_email,
            ] : null),
            // who evaluated the event last and when (SE-06)
            'reviewed_by'   => $this->whenLoaded('reviewer', fn () => $this->reviewer ? ['id' => $this->reviewer->id, 'full_name' => $this->reviewer->full_name] : null),
            'reviewed_at'   => $this->reviewed_at,
            // may be deleted one by one (reviewed / false positive)
            'deletable'     => in_array($this->status, CoreSecurityEvent::DELETABLE_STATUSES, true),
            'context_data'  => $this->context_data,
            'first_seen_at' => $this->first_seen_at,
            'last_seen_at'  => $this->last_seen_at,
        ];
    }
}