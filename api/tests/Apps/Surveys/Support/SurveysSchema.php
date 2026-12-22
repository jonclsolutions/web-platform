<?php
/**
 * @file SurveysSchema.php
 * @path api/tests/Apps/Surveys/Support/SurveysSchema.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Test tables of JS Dotazníky (SQLite in-memory, TestSchema::create()). The migrations
 *   of the application are plain schema builder code, so they run here as they are - the test
 *   tables can never drift from the production ones.
 * @dependencies The migrations of app/Apps/Surveys/Database/Migrations.
 */

namespace Tests\Apps\Surveys\Support;

/**
 * @description Creates the tables of the surveys by their migrations (in their order).
 */
final class SurveysSchema
{
    /**
     * @description Runs up() of every migration of the application.
     * @return void
     */
    public static function create(): void
    {
        $files = glob(base_path('app/Apps/Surveys/Database/Migrations/*.php')) ?: [];
        sort($files);
        foreach ($files as $file) {
            (require $file)->up();
        }
    }
}
