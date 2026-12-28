<?php
/**
 * @file support.php
 * @path config/support.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Where "Nahlásit chybu" of the administration leads (SupportLink): the page of the
 *   support and the address that gives a one-time link to it. The key of the project is not here - it
 *   is stored in the administration (Core → Hlášení chyb). Another address only for a local check.
 */

return [
    'page_url' => env('SUPPORT_PAGE_URL', 'https://jonclsolutions.com/helpdesk'),
    'link_url' => env('SUPPORT_LINK_URL', 'https://jonclsolutions.com/api/helpdesk/button'),

    /** Longest wait for the link (seconds) - then the page opens without it. */
    'timeout_seconds' => 5,
];
