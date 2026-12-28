<?php

/**
 * @file HelpdeskSchema.php
 * @path api/tests/Apps/Helpdesk/Support/HelpdeskSchema.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Test tables of the application "Helpdesk" (from its own migrations).
 * @dependencies Tests\Support\TestSchema (audit log shape); run by TestSchema::create() while
 *   the application is in config/apps.php.
 */

namespace Tests\Apps\Helpdesk\Support;

use Tests\Support\TestSchema;

/**
 * @description Creates the tables of the application in the test database.
 */
final class HelpdeskSchema
{
    /**
     * @description Creates every table of the application.
     * @return void
     */
    public static function create(): void
    {
        TestSchema::auditLog('helpdesk_logs');
        // the tables of the application straight from its migrations - no second copy
        foreach (glob(app_path('Apps/Helpdesk/Database/Migrations/*.php')) ?: [] as $file) {
            if (!str_contains($file, 'create_helpdesk_logs')) {
                (require $file)->up();
            }
        }
    }
}
