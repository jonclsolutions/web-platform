<?php
/**
 * @file permissions.php
 * @path api/app/Apps/Booking/Database/Seeders/data/permissions.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Permission keys of JS Rezervace (core_permissions): key, description, module - incl.
 *   the tab permission `view-booking`. BookingBaseDataSeeder adds the missing ones; the sysadmin
 *   role gets all of them. The description is the English fallback (admin i18n
 *   `permission-descriptions`).
 */

return [
    ['permission_key' => 'view-booking', 'description' => '[recommended: always on] Show the Reservations application in the admin - without it the application cannot be opened', 'module' => 'booking'],
    ['permission_key' => 'booking-view-dashboard', 'description' => 'View the dashboard of the reservations (today and the next days)', 'module' => 'booking'],
    ['permission_key' => 'booking-set-maintenance-mode', 'description' => 'Switch the public reservation pages on / off (maintenance mode)', 'module' => 'booking'],
    ['permission_key' => 'booking-view-logs', 'description' => 'View the log history (audit trail) of the reservations', 'module' => 'booking'],
    ['permission_key' => 'booking-settings-view', 'description' => 'View the settings and texts of the reservations (pause, e-mails to the visitors, texts and titles of the public pages, languages)', 'module' => 'booking'],
    ['permission_key' => 'booking-settings-update', 'description' => 'Edit the settings and texts of the reservations (pause all reservations, e-mails to the visitors, texts and titles of the public pages, languages)', 'module' => 'booking'],
    ['permission_key' => 'booking-events-manage', 'description' => 'Create, edit and delete reservation events (times, capacity, form, rules)', 'module' => 'booking'],
    ['permission_key' => 'booking-reservations-view', 'description' => 'View the reservations with the contacts of the visitors', 'module' => 'booking'],
    ['permission_key' => 'booking-reservations-manage', 'description' => 'Create and cancel reservations, mark attendance and write internal notes', 'module' => 'booking'],
];
