<?php
/**
 * @file BookingReservationResource.php
 * @path app/Apps/Booking/Http/Resources/BookingReservationResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A reservation for the administration: the event, the time, the persons, the
 *   contact of the visitor, the state with the cancellation, where it came from, the internal
 *   note, the proof of the privacy notice (time and version; none for one made by the
 *   administration) and whether its time is still one the event offers (`outside_schedule` - set
 *   by the controller for an upcoming reservation after the rules changed), and when the
 *   retention anonymised it (`anonymized_at`).
 * @dependencies BookingReservation, LegalDocuments, AppTime, WithAuthorship.
 */

namespace App\Apps\Booking\Http\Resources;

use App\Apps\Booking\Models\BookingReservation;
use App\Http\Resources\Concerns\WithAuthorship;
use App\Support\Legal\LegalDocuments;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BookingReservation
 */
class BookingReservationResource extends JsonResource
{
    use WithAuthorship;

    /**
     * @description The reservation.
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'event_id'         => $this->event_id,
            'event'            => $this->whenLoaded('event', fn () => ['id' => $this->event->id, 'name' => $this->event->name, 'capacity_unit' => $this->event->capacity_unit]),
            'starts_at'        => AppTime::api($this->starts_at),
            'ends_at'          => AppTime::api($this->ends_at),
            'persons'          => $this->persons,
            'name'             => $this->name,
            'email'            => $this->email,
            'phone'            => $this->phone,
            'note'             => $this->note,
            'status'           => $this->status,
            'source'           => $this->source,
            'lang'             => $this->lang ?: 'cz',
            'cancelled_at'     => AppTime::api($this->cancelled_at),
            'cancel_reason'    => $this->cancel_reason,
            'admin_note'       => $this->admin_note,
            'consent_at'       => AppTime::api($this->consent_at),
            'privacy_policy'   => LegalDocuments::versionSummary($this->privacy_policy_version_id),
            'outside_schedule' => (bool) ($this->resource->getAttribute('outside_schedule') ?? false),
            // the retention erased the personal data (BookingRetentionSource)
            'anonymized_at'    => AppTime::api($this->anonymized_at),
            'created_at'       => AppTime::api($this->created_at),
            'updated_at'       => AppTime::api($this->updated_at),
        ] + $this->authorshipFields($request);
    }
}
