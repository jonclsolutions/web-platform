<?php
/**
 * @file BookingLog.php
 * @path app/Apps/Booking/Models/BookingLog.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The audit log of JS Rezervace (booking_logs) - the shared columns and behaviour of
 *   every log of the platform (AuditLog); its rows have their own event types of the changes of
 *   data (changeEvents).
 * @dependencies AuditLog.
 */

namespace App\Apps\Booking\Models;

use App\Models\Core\AuditLog;

final class BookingLog extends AuditLog
{
    protected $table = 'booking_logs';

    /**
     * @description Changes of data of the reservations: the reservations, the events and the
     *   settings of the administration (not the maintenance, the notifications of a person, the
     *   limits or the errors).
     */
    public const BOOKING_CHANGE_EVENTS = [
        'reservation_created', 'reservation_updated', 'reservation_cancelled', 'reservations_bulk_cancelled',
        'event_created', 'event_updated', 'event_deleted', 'event_link_regenerated',
        'reservations_paused', 'reservations_resumed', 'mail_texts_updated', 'footer_updated',
    ];

    /**
     * @description The shared changes and those of the reservations.
     * @return array<int, string>
     */
    public static function changeEvents(): array
    {
        return [...parent::CHANGE_EVENTS, ...self::BOOKING_CHANGE_EVENTS];
    }
}
