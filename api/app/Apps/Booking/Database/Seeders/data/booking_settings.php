<?php
/**
 * @file booking_settings.php
 * @path api/app/Apps/Booking/Database/Seeders/data/booking_settings.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The settings row of a new installation (booking_settings): public part on,
 *   reservations taken, no own texts (the public pages show their default texts).
 */

return [
    'is_booking_active'   => true,
    'maintenance_message' => null,
    'is_accepting'        => true,
    'pause_message'       => null,
];
