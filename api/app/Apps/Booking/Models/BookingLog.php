<?php
/**
 * @file BookingLog.php
 * @path app/Apps/Booking/Models/BookingLog.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The audit log of JS Rezervace (booking_logs) - the shared columns and behaviour of
 *   every log of the platform (AuditLog).
 * @dependencies AuditLog.
 */

namespace App\Apps\Booking\Models;

use App\Models\Core\AuditLog;

final class BookingLog extends AuditLog
{
    protected $table = 'booking_logs';
}
