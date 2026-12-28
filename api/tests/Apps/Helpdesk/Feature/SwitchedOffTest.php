<?php

/**
 * @file SwitchedOffTest.php
 * @path api/tests/Apps/Helpdesk/Feature/SwitchedOffTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Helpdesk switched off (`HELPDESK_ENABLED=false`, every installation except the
 *   central one): none of its endpoints exists (an unknown address of the API), the registry
 *   leaves it out, its configuration is not merged - while its manifest stays installed (its tables).
 * @note The switch is read when the application boots (routes, configuration), so the test boots a
 *   fresh application with the variable off and restores it afterwards.
 * @dependencies Tests\TestCase.
 */

namespace Tests\Apps\Helpdesk\Feature;

use App\Support\Apps\AppRegistry;
use Tests\Support\TestSchema;
use Tests\TestCase;

/**
 * @description The application switched off.
 */
class SwitchedOffTest extends TestCase
{
    /**
     * @description Sets the variable for the next boot of the application.
     * @param string|null $value Value, null = unset (only when the run had none).
     * @return void
     */
    private static function setSwitch(?string $value): void
    {
        foreach ([&$_ENV, &$_SERVER] as &$bag) {
            if ($value === null) {
                unset($bag['HELPDESK_ENABLED']);
            } else {
                $bag['HELPDESK_ENABLED'] = $value;
            }
        }
        putenv($value === null ? 'HELPDESK_ENABLED' : "HELPDESK_ENABLED={$value}");
    }

    /**
     * @description Switched off: its endpoints do not exist (404 / 405 like any unknown address
     *   of the API - not 401 or 403), the registry has it installed but not on, its configuration
     *   is missing; switched on again after. Unset = off is the default of config/apps.php
     *   (checked there - an unset variable would let api/.env decide, which differs per checkout).
     * @input HELPDESK_ENABLED=false, then 0; a fresh application each time; config/apps.php.
     * @output 404 (projects), 405 (POST projects - the GET fallback of the API), 404 (logs);
     *   apps() without helpdesk, installed() with it; config
     *   helpdesk.max_projects null; on again after; the default false in config/apps.php.
     */
    public function test_switched_off_it_does_not_exist(): void
    {
        // the value of the test run (phpunit.xml, force) - read where PHPUnit put it
        $previous = $_ENV['HELPDESK_ENABLED'] ?? $_SERVER['HELPDESK_ENABLED'] ?? getenv('HELPDESK_ENABLED');
        try {
            foreach (['false', '0'] as $value) {
                self::setSwitch($value);
                $this->refreshApplication();

                TestSchema::create();

                $this->getJson('/api/helpdesk/projects')->assertNotFound();
                // only the GET fallback of the API matches the address - as for any unknown one
                $this->postJson('/api/helpdesk/projects', ['name' => 'A'])->assertStatus(405);
                $this->getJson('/api/helpdesk/logs')->assertNotFound();
                $this->assertArrayNotHasKey('helpdesk', AppRegistry::apps());
                $this->assertArrayHasKey('helpdesk', AppRegistry::installed());
                $this->assertNull(config('helpdesk.max_projects'));
            }
        } finally {
            self::setSwitch($previous === false ? null : (string) $previous);
            $this->refreshApplication();
            TestSchema::create();
        }
        $this->assertArrayHasKey('helpdesk', AppRegistry::apps());
        $this->assertStringContainsString("'helpdesk' => env('HELPDESK_ENABLED', false)", (string) file_get_contents(config_path('apps.php')));
    }
}
