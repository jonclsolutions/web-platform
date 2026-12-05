<?php
/**
 * @file page_titles.php
 * @path api/app/Apps/Booking/Database/Seeders/data/page_titles.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Browser tab titles of the public pages of the reservations (legal_page_titles, area
 *   `booking`): one row per page key of the Angular routes (`title: 'booking.page_key'`). Rows are
 *   never created from the admin - only here (BookingBaseDataSeeder - a missing row is added on the
 *   next deploy, existing texts stay); the admin edits their texts (booking/settings).
 */

return [
    [
        'area' => 'booking',
        'page_key' => 'list',
        'route_path' => '/booking',
        'title_i18n' => ['cz' => 'Rezervace | Company name', 'en' => 'Bookings | Company name'],
        'sort_order' => 10,
    ],
    [
        'area' => 'booking',
        'page_key' => 'event',
        'route_path' => '/booking/:slug',
        'title_i18n' => ['cz' => 'Rezervace termínu | Company name', 'en' => 'Book a time | Company name'],
        'sort_order' => 20,
    ],
    [
        'area' => 'booking',
        'page_key' => 'cancel',
        'route_path' => '/booking/cancel/:token',
        'title_i18n' => ['cz' => 'Zrušení rezervace | Company name', 'en' => 'Cancel a booking | Company name'],
        'sort_order' => 30,
    ],
    [
        'area' => 'booking',
        'page_key' => 'maintenance',
        'route_path' => '/booking/maintenance',
        'title_i18n' => ['cz' => 'Rezervace jsou v údržbě | Company name', 'en' => 'Bookings under maintenance | Company name'],
        'sort_order' => 40,
    ],
    [
        // the privacy policy in the layout of the reservations (the link of the form)
        'area' => 'booking',
        'page_key' => 'privacy-policy',
        'route_path' => '/booking/privacy-policy',
        'title_i18n' => ['cz' => 'Ochrana osobních údajů | Company name', 'en' => 'Privacy policy | Company name'],
        'sort_order' => 50,
    ],
    [
        'area' => 'booking',
        'page_key' => 'not-found',
        'route_path' => '/booking/…',
        'title_i18n' => ['cz' => 'Stránka nenalezena | Company name', 'en' => 'Page not found | Company name'],
        'sort_order' => 60,
    ],
];
