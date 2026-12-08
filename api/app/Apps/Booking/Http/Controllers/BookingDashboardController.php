<?php

/**
 * @file BookingDashboardController.php
 * @path app/Apps/Booking/Http/Controllers/BookingDashboardController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Today's reservations of the dashboard of the reservations (GET booking/dashboard/today):
 *   the reservations that take place today in the zone of the person (the list preset `today`),
 *   from the earliest - only the columns the dashboard shows (time, name of the visitor, persons,
 *   state, event), never the contact, the note or the answers of the form (GDPR: data
 *   minimisation - the whole reservation is on the page Reservations).
 * @dependencies BookingReservation (takingPlace), AppTime (the day of the person).
 */

namespace App\Apps\Booking\Http\Controllers;

use App\Apps\Booking\Models\BookingReservation;
use App\Http\Controllers\Controller;
use App\Support\Time\AppTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BookingDashboardController extends Controller
{
    /** @description Most reservations listed (the rest through the link to the list). */
    public const LIMIT = 12;

    /**
     * @description Today's reservations that take place, from the earliest.
     * @param Request $request X-Timezone of the person (the day).
     * @return JsonResponse `data`: { items: [{ id, starts_at, ends_at, name, persons, status,
     *   event: { id, name, capacity_unit } | null }] (at most LIMIT), total: all of today }.
     */
    public function today(Request $request): JsonResponse
    {
        $query = BookingReservation::query()->takingPlace();
        AppTime::whereDay($query, 'starts_at', AppTime::today(AppTime::zone($request)));
        $total = (clone $query)->count();
        $rows = $query->with('event:id,name,capacity_unit')->orderBy('starts_at')->orderBy('id')->limit(self::LIMIT)
            ->get(['id', 'event_id', 'starts_at', 'ends_at', 'name', 'persons', 'status'])
            ->map(fn (BookingReservation $row) => [
                'id'        => $row->id,
                'starts_at' => AppTime::api($row->starts_at),
                'ends_at'   => AppTime::api($row->ends_at),
                'name'      => $row->name,
                'persons'   => $row->persons,
                'status'    => $row->status,
                'event'     => $row->event ? ['id' => $row->event->id, 'name' => $row->event->name, 'capacity_unit' => $row->event->capacity_unit] : null,
            ]);

        return $this->respond(['items' => $rows->values()->all(), 'total' => $total]);
    }
}
