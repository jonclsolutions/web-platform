<?php
/**
 * @file apps.php
 * @path config/apps.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The applications of the platform - the ONLY place where the core learns which
 * applications exist. Every entry is the manifest class of one application
 * (App\Support\Apps\AppManifest): its base data seeders, retention sources, calendar (agenda)
 * sources, upload profiles and folders, audit log, morph aliases and translation hooks. The core
 * reads everything through App\Support\Apps\AppRegistry.
 * @note Removing an application = deleting its folders and its line here. A listed class that
 *   does not exist (folder already deleted) is skipped. Order = order of the applications in the
 *   admin calendar filter and of their base data.
 * @note `enabled` - applications switched on / off per installation by the .env (id => on); an
 *   application not listed is always on. A switched-off application does not exist for the
 *   installation (no routes, tab, scheduled jobs, notifications …), only its tables are created
 *   (AppRegistry::installed()). Switching on = the variable + a restart of the containers. For
 *   applications without a public part.
 */

return [
    'apps' => [
        App\Apps\Web\WebApp::class,
        App\Apps\Shop\ShopApp::class,
        App\Apps\ProjectPortal\ProjectPortalApp::class,
        App\Apps\JsCreator\JsCreatorApp::class,
        App\Apps\JsServers\JsServersApp::class,
        App\Apps\Booking\BookingApp::class,
        App\Apps\Surveys\SurveysApp::class,
        App\Apps\Helpdesk\HelpdeskApp::class,
    ],

    'enabled' => [
        // JS Servery - the overview of the servers of the clients: only on the central
        // installation (jonclsolutions.com); everywhere else off (docs/deploy/js_servers.md)
        'js-servers' => env('JS_SERVERS_ENABLED', false),
        // Helpdesk - the reports of the clients: only on the central installation
        // (docs/apps/helpdesk/README.md)
        'helpdesk' => env('HELPDESK_ENABLED', false),
    ],
];
