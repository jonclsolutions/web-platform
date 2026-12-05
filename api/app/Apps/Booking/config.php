<?php
/**
 * @file config.php
 * @path app/Apps/Booking/config.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration of JS Rezervace, available as `config('booking.…')` (merged by
 *   AppServiceProvider from AppManifest::configFile()). Guards against a runaway script or a
 *   mistake in the admin - not business limits.
 */

return [
    // Most reservation events of one installation.
    'max_events' => 200,

    // Most weekly rules (slots / opening intervals) of one event, and exceptions on dates.
    'max_rules' => 300,
    'max_exceptions' => 400,

    // Places of one time (capacity) and persons of one reservation.
    'max_capacity' => 1000,
    'max_persons' => 100,

    // Lengths: a slot / a stay (minutes), the offered lengths of a stay.
    'max_duration_minutes' => 1440,
    'max_durations' => 10,

    // Window of booking: the furthest day ahead and the longest notice (minutes, 30 days).
    'max_days_ahead' => 730,
    'max_notice_minutes' => 43200,

    // Most days of one availability request (the public page asks a month at most).
    'availability_max_days' => 31,

    // Most reservations cancelled at once by the administration.
    'bulk_max' => 500,
];
