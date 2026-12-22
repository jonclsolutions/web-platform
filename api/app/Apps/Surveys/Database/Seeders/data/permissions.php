<?php
/**
 * @file permissions.php
 * @path app/Apps/Surveys/Database/Seeders/data/permissions.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Permission keys of JS Dotazníky (core_permissions): key, description, module - incl.
 *   the tab permission `view-surveys`. SurveysBaseDataSeeder adds the missing ones; the sysadmin
 *   role gets all of them. The description is the English fallback (admin i18n
 *   `permission-descriptions`).
 */

return [
    ['permission_key' => 'view-surveys', 'description' => '[recommended: always on] Show the Surveys application in the admin - without it the application cannot be opened', 'module' => 'surveys'],
    ['permission_key' => 'surveys-set-maintenance-mode', 'description' => 'Switch the public survey pages on / off (maintenance mode)', 'module' => 'surveys'],
    ['permission_key' => 'surveys-view-logs', 'description' => 'View the log history (audit trail) of the surveys', 'module' => 'surveys'],
    ['permission_key' => 'surveys-settings-view', 'description' => 'View the texts, titles and languages of the public survey pages', 'module' => 'surveys'],
    ['permission_key' => 'surveys-settings-update', 'description' => 'Edit the texts, titles and languages of the public survey pages', 'module' => 'surveys'],
    ['permission_key' => 'surveys-manage', 'description' => 'Create, edit, publish, close, duplicate and delete surveys (questions, sections, jumps, texts of the languages)', 'module' => 'surveys'],
    ['permission_key' => 'surveys-results-view', 'description' => 'View the responses and the results of the surveys (table, charts, CSV export)', 'module' => 'surveys'],
    ['permission_key' => 'surveys-results-delete', 'description' => 'Delete responses of the surveys', 'module' => 'surveys'],
];
