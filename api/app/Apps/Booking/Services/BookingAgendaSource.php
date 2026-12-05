<?php
/**
 * @file BookingAgendaSource.php
 * @path app/Apps/Booking/Services/BookingAgendaSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Calendar of the administration (Core → Kalendář) for JS Rezervace: every reservation
 *   that takes place (confirmed, attended, no-show - not the cancelled ones) on its day of the
 *   person: "09:00 Konzultace · Jana Nováková"; a no-show is a warning. The entry opens the
 *   reservation (`?record=`). Reminder: confirmed reservations of the last 30 days that ended
 *   without a result (Dorazil / Nedorazil) - the view "K uzavření" of the reservations. Only for
 *   the accounts that may see the reservations.
 * @note The time is the time of the person (AgendaContext::local - the same day the calendar
 *   shows); an anonymised reservation has no name. At most MAX_EVENTS_PER_SOURCE in the range.
 * @dependencies AgendaContext, BookingReservation (event), BookingRecipients::PERMISSION
 */

namespace App\Apps\Booking\Services;

use App\Apps\Booking\Models\BookingReservation;
use App\Apps\Booking\Support\BookingRecipients;
use App\Services\Agenda\AgendaContext;
use App\Services\Agenda\AgendaSource;
use Illuminate\Support\Carbon;

final class BookingAgendaSource implements AgendaSource
{
    /** @description Kind of the calendar entries (texts `calendar.event_booking_reservation`). */
    public const TYPE = 'booking_reservation';

    /** @description See AgendaSource::permissions(). */
    public function permissions(): array
    {
        return [BookingRecipients::PERMISSION];
    }

    /** @description See AgendaSource::events(). */
    public function events(AgendaContext $agenda, Carbon $from, Carbon $to): array
    {
        if (!$agenda->can(BookingRecipients::PERMISSION)) {
            return [];
        }
        $events = [];
        $reservations = BookingReservation::query()->takingPlace()->with('event:id,name')
            ->whereBetween('starts_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->orderBy('starts_at')->orderBy('id')
            ->limit(AgendaContext::MAX_EVENTS_PER_SOURCE)
            ->get(['id', 'event_id', 'starts_at', 'name', 'status']);
        foreach ($reservations as $reservation) {
            $start = $agenda->local($reservation->starts_at);
            $subject = trim($start->format('H:i') . ' ' . ($reservation->event?->name ?? ''));
            if ((string) $reservation->name !== '') {
                $subject .= ' · ' . $reservation->name;
            }
            $severity = $reservation->status === BookingReservation::STATUS_NO_SHOW ? 'warning' : 'info';
            $events[] = $agenda->event(self::TYPE, (string) $reservation->id, $start, $subject, '/admin/booking/reservations',
                $severity, 'clock', $reservation->id);
        }

        return $events;
    }

    /**
     * @description See AgendaSource::reminders() - the reservations waiting for their result
     *   (BookingReservation::scopeUnresolved, the same as the list preset `unresolved`).
     */
    public function reminders(AgendaContext $agenda): array
    {
        if (!$agenda->can(BookingRecipients::PERMISSION)) {
            return [];
        }

        return array_values(array_filter([
            $agenda->reminder('booking_unresolved', '/admin/booking/reservations?preset=unresolved', BookingReservation::query()->unresolved(), 'ends_at'),
        ]));
    }
}
