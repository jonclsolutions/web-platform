<?php
/**
 * @file permissions.php
 * @path app/Apps/Helpdesk/Database/Seeders/data/permissions.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Permission keys of the application "Helpdesk" (core_permissions): key,
 *   description (English fallback of the admin i18n `permission-descriptions`), module (= the id
 *   of the application). HelpdeskBaseDataSeeder adds the missing ones; the sysadmin role gets all.
 */

return [
    ['permission_key' => 'view-helpdesk', 'description' => '[recommended: always on] Show the Helpdesk application in the admin - without it the application cannot be opened', 'module' => 'helpdesk'],
    ['permission_key' => 'helpdesk-tickets-view', 'description' => 'View the reports of the clients in the Helpdesk with their names, e-mails, messages and attachments', 'module' => 'helpdesk'],
    ['permission_key' => 'helpdesk-tickets-manage', 'description' => 'Handle the reports of the Helpdesk: answer the clients, write internal notes, change the state and the priority', 'module' => 'helpdesk'],
    ['permission_key' => 'helpdesk-tickets-delete', 'description' => 'Permanently delete the reports of the Helpdesk with their messages and attachments', 'module' => 'helpdesk'],
    ['permission_key' => 'helpdesk-projects-view', 'description' => 'View the projects of the clients in the Helpdesk with their contacts (without the support codes)', 'module' => 'helpdesk'],
    ['permission_key' => 'helpdesk-projects-manage', 'description' => 'Manage the projects of the Helpdesk: create, edit, close and delete them, see and change the support codes and the keys of the button', 'module' => 'helpdesk'],
    ['permission_key' => 'helpdesk-view-logs', 'description' => 'View the log history (audit trail) of Helpdesk', 'module' => 'helpdesk'],
];
