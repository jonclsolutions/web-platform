<?php
/**
 * @file BookingLogController.php
 * @path app/Apps/Booking/Http/Controllers/BookingLogController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The audit log of the reservations (booking/logs) - list, filters and detail of the
 *   shared log controller (AuditLogController).
 * @dependencies AuditLogController, BookingLog.
 */

namespace App\Apps\Booking\Http\Controllers;

use App\Apps\Booking\Models\BookingLog;
use App\Http\Controllers\Api\AuditLogController;

class BookingLogController extends AuditLogController
{
    /** @description See AuditLogController::model(). */
    protected function model(): string
    {
        return BookingLog::class;
    }
}
