<?php

/**
 * @file OrderNotBindingMigrationTest.php
 * @path api/tests/Apps/ProjectPortal/Feature/OrderNotBindingMigrationTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The migration that makes the confirmation e-mail of the order form non-binding changes only the shipped texts.
 * @dependencies TestCase, SalesOrderEmailTemplate, ProjectPortalSetting.
 */

namespace Tests\Apps\ProjectPortal\Feature;

use App\Apps\ProjectPortal\Models\ProjectPortalSetting;
use App\Apps\ProjectPortal\Support\SalesOrderEmailTemplate;
use Tests\TestCase;

/**
 * @description 2026_12_30_000000_project_portal_order_is_not_binding.
 */
class OrderNotBindingMigrationTest extends TestCase
{
    /**
     * @description A shipped text is replaced by the new default, an edited one stays; a second run changes nothing.
     * @input subject cz shipped, en edited; intro cz shipped; title empty.
     * @output subject cz = the default of the template, en kept; intro cz = the default; title empty.
     */
    public function test_only_shipped_texts_change(): void
    {
        ProjectPortalSetting::query()->delete();
        $row = new ProjectPortalSetting();
        $row->forceFill([
            'sales_order_email_subject_i18n' => ['cz' => 'Vaše objednávka byla přijata', 'en' => 'My own subject'],
            'sales_order_email_title_i18n' => null,
            'sales_order_email_intro_i18n' => ['cz' => 'děkujeme za Vaši objednávku. Byla úspěšně přijata a náš tým se jí bude v nejbližší době věnovat.'],
        ])->save();

        $migration = require app_path('Apps/ProjectPortal/Database/Migrations/2026_12_30_000000_project_portal_order_is_not_binding.php');
        $migration->up();
        $migration->up();

        $row = ProjectPortalSetting::query()->firstOrFail();
        $this->assertSame(['cz' => SalesOrderEmailTemplate::DEFAULTS['subject'], 'en' => 'My own subject'], $row->sales_order_email_subject_i18n);
        $this->assertSame(['cz' => SalesOrderEmailTemplate::DEFAULTS['intro']], $row->sales_order_email_intro_i18n);
        $this->assertNull($row->sales_order_email_title_i18n);
    }
}
