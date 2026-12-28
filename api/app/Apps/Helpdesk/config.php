<?php
/**
 * @file config.php
 * @path app/Apps/Helpdesk/config.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration of the Helpdesk, available as `config('helpdesk.…')` (merged by
 *   AppServiceProvider from AppManifest::configFile()). Guards against a mistake in the
 *   administration - not business limits.
 */

return [
    // Most projects and contacts of one project.
    'max_projects' => 1000,
    'max_contacts' => 20,
];
