<?php
/**
 * @file HelpdeskBaseDataSeeder.php
 * @path app/Apps/Helpdesk/Database/Seeders/HelpdeskBaseDataSeeder.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Base data of the application "Helpdesk" (HelpdeskApp::baseDataSeeders(), run by
 *   BaseDataSeeder): its permission keys incl. the tab permission `view-helpdesk`
 *   (data/permissions.php).
 * @note Idempotent and never destructive - only missing keys are added.
 * @dependencies ModuleBaseDataSeeder.
 */

namespace App\Apps\Helpdesk\Database\Seeders;

use Database\Seeders\ModuleBaseDataSeeder;

class HelpdeskBaseDataSeeder extends ModuleBaseDataSeeder
{
    /** @description See ModuleBaseDataSeeder::moduleDir(). */
    protected static function moduleDir(): string
    {
        return __DIR__;
    }

    /** @description See ModuleBaseDataSeeder::run(). */
    public function run(): void
    {
        self::addPermissions(self::permissions());
        self::addPageTitles(self::data('page_titles'));
    }
}
