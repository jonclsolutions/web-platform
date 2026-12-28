<?php
/**
 * @file page_titles.php
 * @path app/Apps/Helpdesk/Database/Seeders/data/page_titles.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Browser tab titles of the public page of the Helpdesk (legal_page_titles, area
 *   `helpdesk`): one row per page key of the Angular routes. Added by HelpdeskBaseDataSeeder.
 */

return [
    ['area' => 'helpdesk', 'page_key' => 'helpdesk', 'route_path' => '/helpdesk',
        'title_i18n' => ['cz' => 'Helpdesk | Company name', 'en' => 'Helpdesk | Company name'], 'sort_order' => 5],
    ['area' => 'helpdesk', 'page_key' => 'privacy-policy', 'route_path' => '/helpdesk/privacy-policy',
        'title_i18n' => ['cz' => 'Ochrana osobních údajů | Company name', 'en' => 'Privacy policy | Company name'], 'sort_order' => 10],
    ['area' => 'helpdesk', 'page_key' => 'not-found', 'route_path' => '/helpdesk/…',
        'title_i18n' => ['cz' => 'Stránka nenalezena | Company name', 'en' => 'Page not found | Company name'], 'sort_order' => 20],
];
