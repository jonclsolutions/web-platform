<?php
/**
 * @file SurveysBaseDataSeeder.php
 * @path app/Apps/Surveys/Database/Seeders/SurveysBaseDataSeeder.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Base data of JS Dotazníky (SurveysApp::baseDataSeeders()): its permission keys, the
 *   browser titles of its public pages and the settings row - only what is missing is added, the
 *   texts edited in the administration stay.
 * @dependencies ModuleBaseDataSeeder, SurveySetting.
 */

namespace App\Apps\Surveys\Database\Seeders;

use App\Apps\Surveys\Models\SurveySetting;
use Database\Seeders\ModuleBaseDataSeeder;
use Illuminate\Support\Facades\DB;

class SurveysBaseDataSeeder extends ModuleBaseDataSeeder
{
    /** @description See ModuleBaseDataSeeder::moduleDir(). */
    protected static function moduleDir(): string
    {
        return __DIR__;
    }

    /**
     * @description Adds the missing permissions, page titles and the settings row.
     * @return void
     */
    public function run(): void
    {
        DB::transaction(function () {
            self::addPermissions(self::permissions());
            self::addPageTitles(self::data('page_titles'));
            if (!SurveySetting::query()->exists()) {
                SurveySetting::create(['is_surveys_active' => true, 'show_footer_copyright' => true]);
            }
        });
    }
}
