<?php
/**
 * @file BookingEventResource.php
 * @path app/Apps/Booking/Http/Resources/BookingEventResource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A reservation event for the administration: every setting, its public addresses
 *   (the address of a public event and the link of every event), the number of its upcoming
 *   reservations (when counted) and - in the detail - its weekly rules and exceptions.
 * @note The link token is part of the answer only here (the administration copies the link),
 *   and only for those who manage the events (booking-events-manage / sysadmin) - a reader of
 *   the reservations gets the events without the secret link (audit 2026-12-04 B23); the model
 *   hides it from every other serialization.
 * @dependencies BookingEvent, AppTime, WithAuthorship, AccountAuthority.
 */

namespace App\Apps\Booking\Http\Resources;

use App\Apps\Booking\Models\BookingEvent;
use App\Http\Resources\Concerns\WithAuthorship;
use App\Models\User;
use App\Support\Auth\AccountAuthority;
use App\Support\Time\AppTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BookingEvent
 */
class BookingEventResource extends JsonResource
{
    use WithAuthorship;

    /** @description Permission that sees the secret link. */
    private const MANAGE_PERMISSION = 'booking-events-manage';

    /** @description Request attribute caching mayManage(). */
    private const MANAGE_KEY = 'booking.events_manage';

    /**
     * @description The event.
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $base = rtrim((string) config('app.frontend_url', ''), '/');

        return [
            'id'                    => $this->id,
            'name'                  => $this->name,
            'description'           => $this->description,
            'location'              => $this->location,
            'slug'                  => $this->slug,
            'visibility'            => $this->visibility,
            'status'                => $this->status,
            'pause_message'         => $this->pause_message,
            'mode'                  => $this->mode,
            'capacity'              => $this->capacity,
            'capacity_unit'         => $this->capacity_unit,
            'max_persons'           => $this->max_persons,
            'slot_step_minutes'     => $this->slot_step_minutes,
            'durations'             => $this->durationOptions(),
            'min_notice_minutes'    => $this->min_notice_minutes,
            'max_days_ahead'        => $this->max_days_ahead,
            'allow_client_cancel'   => $this->allow_client_cancel,
            'cancel_notice_minutes' => $this->cancel_notice_minutes,
            'max_active_per_email'  => $this->max_active_per_email,
            'max_active_per_ip'     => $this->max_active_per_ip,
            'field_phone'           => $this->field_phone,
            'field_note'            => $this->field_note,
            'note_health_warning'   => $this->note_health_warning,
            'confirmation_note'     => $this->confirmation_note,
            // the texts per language (the editor of the event; the fields above are Czech)
            'name_i18n'              => (object) ($this->name_i18n ?? []),
            'description_i18n'       => (object) ($this->description_i18n ?? []),
            'location_i18n'          => (object) ($this->location_i18n ?? []),
            'pause_message_i18n'     => (object) ($this->pause_message_i18n ?? []),
            'confirmation_note_i18n' => (object) ($this->confirmation_note_i18n ?? []),
            'public_url'            => $this->isPublic() ? "{$base}/booking/{$this->slug}" : null,
            'link_url'              => $this->when(self::mayManage($request), fn () => "{$base}/booking/link/{$this->link_token}"),
            'upcoming_count'        => $this->when(isset($this->upcoming_count), fn () => (int) $this->upcoming_count),
            'rules'                 => $this->whenLoaded('rules', fn () => $this->rules->map(fn ($rule) => [
                'weekday'          => $rule->weekday,
                'start_time'       => $rule->start_time,
                'end_time'         => $rule->end_time,
                'duration_minutes' => $rule->duration_minutes,
            ])->values()),
            'exceptions'            => $this->whenLoaded('exceptions', fn () => $this->exceptions->map(fn ($exception) => [
                'date'   => $exception->date->format('Y-m-d'),
                'closed' => $exception->closed,
                'rules'  => array_values((array) ($exception->rules ?? [])),
                'note'   => $exception->note,
            ])->values()),
            'created_at'            => AppTime::api($this->created_at),
            'updated_at'            => AppTime::api($this->updated_at),
        ] + $this->authorshipFields($request);
    }

    /**
     * @description Whether the user manages the events (gets the secret link) - computed once per
     *   request (a list has many events).
     * @param Request $request
     * @return bool
     */
    private static function mayManage(Request $request): bool
    {
        if (!$request->attributes->has(self::MANAGE_KEY)) {
            $user = $request->user();
            $request->attributes->set(self::MANAGE_KEY, $user instanceof User
                && (AccountAuthority::isSysadmin($user) || in_array(self::MANAGE_PERMISSION, $user->permissions, true)));
        }

        return (bool) $request->attributes->get(self::MANAGE_KEY);
    }
}
