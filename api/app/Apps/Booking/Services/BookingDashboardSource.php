<?php
/**
 * @file BookingDashboardSource.php
 * @path app/Apps/Booking/Services/BookingDashboardSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Dashboard of JS Rezervace (admin: booking/dashboard, shared endpoints
 *   core/dashboard/trends|attention with module=booking).
 *   Metrics over time (the nodes and the chart) in three sections:
 *   - reservations: new reservations (by the moment they were made, with the filter of their
 *     origin - the public pages / the administration), the appointments that take or took place
 *     and their persons (both by their start - what the calendar of the period held),
 *     cancellations (by the moment of the cancellation) and no-shows (by the start);
 *   - operation: the rows and the errors of the reservation log (AppLogMetrics - without the
 *     changes of data: the log has its own event types, reservation_created …).
 *   Attention: confirmed reservations that ended and wait for their result (the list preset
 *   `unresolved` - the same records as the reminder of the calendar), the global pause of the
 *   reservations (a state, no count) and errors of the log of the last day.
 *   The list of today's reservations is not a metric - the admin loads it from the list of the
 *   reservations (preset `today`).
 * @dependencies DashboardContext, AppLogMetrics, BookingReservation, BookingSetting, BookingLog.
 */

namespace App\Apps\Booking\Services;

use App\Apps\Booking\Models\BookingLog;
use App\Apps\Booking\Models\BookingReservation;
use App\Apps\Booking\Models\BookingSetting;
use App\Services\Dashboard\AppLogMetrics;
use App\Services\Dashboard\DashboardContext;
use App\Services\Dashboard\DashboardSource;

final class BookingDashboardSource implements DashboardSource
{
    /** @description View permission of the reservations. */
    public const RESERVATIONS_PERMISSION = 'booking-reservations-view';

    /** @description View permission of the reservation log. */
    public const LOGS_PERMISSION = 'booking-view-logs';

    /** @description Admin page of the reservation log. */
    public const LOGS_PAGE = '/admin/booking/logs';

    /** @description Filter of the new reservations by their origin (public pages / administration). */
    public const SOURCE_FILTER = 'source';

    /** @description See DashboardSource::trends(). */
    public function trends(DashboardContext $dashboard): array
    {
        $metrics = [];
        if ($dashboard->can(self::RESERVATIONS_PERMISSION)) {
            $metrics[] = $dashboard->trend('reservations', BookingReservation::query(), tone: 'up_good', group: 'reservations',
                filterBy: ['key' => self::SOURCE_FILTER, 'column' => 'source']);
            $metrics[] = $dashboard->trend('visits', BookingReservation::query()->takingPlace(), 'starts_at', 'up_good', group: 'reservations');
            $metrics[] = $dashboard->trend('persons', BookingReservation::query()->takingPlace(), 'starts_at', 'up_good', group: 'reservations', sum: 'persons');
            $metrics[] = $dashboard->trend('cancellations', BookingReservation::query()->whereIn('status', BookingReservation::CANCELLED)->whereNotNull('cancelled_at'),
                'cancelled_at', 'up_bad', group: 'reservations');
            $metrics[] = $dashboard->trend('no_shows', BookingReservation::query()->where('status', BookingReservation::STATUS_NO_SHOW), 'starts_at', 'up_bad', group: 'reservations');
        }

        return [...$metrics, ...AppLogMetrics::trends($dashboard, BookingLog::class, self::LOGS_PERMISSION, ['log_entries', 'errors'])];
    }

    /** @description See DashboardSource::attention(). */
    public function attention(DashboardContext $dashboard): array
    {
        $items = [];
        if ($dashboard->can(self::RESERVATIONS_PERMISSION)) {
            $items[] = $dashboard->attention('unresolved', BookingReservation::query()->unresolved()->count(), '/admin/booking/reservations?preset=unresolved');
        }
        if ($dashboard->can('booking-settings-view')) {
            $items[] = $dashboard->attention('paused', BookingSetting::stored()->is_accepting === false ? 1 : 0, '/admin/booking/settings', 'warning', countable: false);
        }
        $items[] = AppLogMetrics::recentErrors($dashboard, BookingLog::class, self::LOGS_PERMISSION, self::LOGS_PAGE);

        return $items;
    }
}
