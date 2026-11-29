<?php
/**
 * @file WebBaseDataSeeder.php
 * @path api/app/Apps/Web/Database/Seeders/WebBaseDataSeeder.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Base data of the web (WebApp::baseDataSeeders(), run by
 *   BaseDataSeeder): the web permission keys incl. the tab permission `view-web`
 *   (data/permissions.php), the browser tab titles of the web pages (data/page_titles.php), the
 *   default row of the web settings with the e-mail texts (data/web_site_settings.php). The flag
 *   of Czech belongs to the central languages (BaseDataSeeder::DEFAULT_FLAG_PATH).
 * @note Idempotent and never destructive - only missing keys / titles / the missing settings row
 *   are added.
 * @dependencies WebSiteSetting, ModuleBaseDataSeeder.
 */

namespace App\Apps\Web\Database\Seeders;

use App\Apps\Web\Models\WebSiteSetting;
use Database\Seeders\ModuleBaseDataSeeder;
use Illuminate\Support\Facades\DB;

class WebBaseDataSeeder extends ModuleBaseDataSeeder
{
    /** @description See ModuleBaseDataSeeder::moduleDir(). */
    protected static function moduleDir(): string
    {
        return __DIR__;
    }

    /** @description See ModuleBaseDataSeeder::run(). */
    public function run(): void
    {
        DB::transaction(function () {
            self::addPermissions(self::permissions());
            self::addPageTitles(self::data('page_titles'));
            if (!WebSiteSetting::query()->exists()) {
                WebSiteSetting::create(self::data('web_site_settings'));
            }
        });
    }
}
