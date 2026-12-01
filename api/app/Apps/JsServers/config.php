<?php
/**
 * @file config.php
 * @path app/Apps/JsServers/config.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration of the application "JS Servery", available as `config('js-servers.…')`
 *   (merged by AppServiceProvider from AppManifest::configFile() - only where the application is
 *   switched on).
 */

return [
    // Most registered servers (a guard against a runaway script, not a business limit).
    'max_servers' => 500,

    // A server whose last report is older than this many minutes is silent (the scheduler of the
    // client sends one every 10 minutes; its backup by the queue worker within 35 minutes).
    'silent_after_minutes' => 30,

    // Path of the endpoint receiving the reports (below the API address, config app.url) - the
    // `.env` block shown when a server is added names it in STATUS_REPORT_URL.
    'report_path' => '/api/js-servers/report',
];
