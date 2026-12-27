<?php
/**
 * @file NewAppTemplateTest.php
 * @path api/tests/Unit/Other/NewAppTemplateTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The template of a new application (templates/app/new-app.sh) still fits the
 *   registries it writes into. Runs in a temporary copy of the few files it needs, the
 *   repository itself is never changed.
 * @dependencies templates/app/new-app.sh, bash, python3.
 */

namespace Tests\Unit\Other;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * @description Creating an application from the template.
 */
class NewAppTemplateTest extends TestCase
{
    /** Files of the repository the script changes or copies. */
    private const FILES = [
        'api/config/apps.php', 'api/phpunit.xml', 'erp/src/app/apps/apps.registry.ts', 'erp/src/app/apps/app-manifest.ts',
        'tests/unit_tests/erp/run_project_portal_admin.sh', 'tests/unit_tests/api/run_project_portal.sh',
    ];

    /** @description Temporary copy of the repository (only FILES and the template). */
    private string $copy;

    protected function setUp(): void
    {
        parent::setUp();
        if ((new Process(['python3', '--version']))->run() !== 0) {
            $this->markTestSkipped('python3 is not installed.');
        }
        $this->copy = sys_get_temp_dir() . '/new-app-' . bin2hex(random_bytes(6));
        File::copyDirectory(base_path('../templates/app'), $this->copy . '/templates/app');
        foreach (self::FILES as $file) {
            File::ensureDirectoryExists(dirname("{$this->copy}/{$file}"));
            File::copy(base_path("../{$file}"), "{$this->copy}/{$file}");
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->copy)) {
            File::deleteDirectory($this->copy);
        }
        parent::tearDown();
    }

    /** @description Runs the script for the application `my-crm`. */
    private function create(): Process
    {
        $process = new Process(['bash', $this->copy . '/templates/app/new-app.sh', 'my-crm', 'Moje CRM']);
        $process->run();

        return $process;
    }

    /**
     * @description The new application is registered in every registry, as the last one of each list.
     * @input new-app.sh my-crm "Moje CRM".
     * @output Exit code 0; its manifest in both lists, its id, its test suite and its runners.
     */
    public function test_a_new_application_is_registered(): void
    {
        $process = $this->create();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        $read = fn (string $file) => File::get("{$this->copy}/{$file}");
        $this->assertStringContainsString("        App\\Apps\\MyCrm\\MyCrmApp::class,\n    ],\n\n    'enabled'", $read('api/config/apps.php'));
        $this->assertStringContainsString('<directory>tests/Apps/MyCrm</directory>', $read('api/phpunit.xml'));
        $this->assertStringContainsString("import { MY_CRM_APP } from './my-crm/my-crm.app';", $read('erp/src/app/apps/apps.registry.ts'));
        $this->assertMatchesRegularExpression('/APPS\b[^\]]*\[\][^\]]*\n  MY_CRM_APP,\n\];/', $read('erp/src/app/apps/apps.registry.ts'));
        $this->assertStringContainsString("| 'my-crm';", $read('erp/src/app/apps/app-manifest.ts'));
        $this->assertFileExists("{$this->copy}/api/app/Apps/MyCrm/MyCrmApp.php");
        $this->assertFileExists("{$this->copy}/tests/unit_tests/api/run_my_crm.sh");
    }

    /**
     * @description A registry the script does not understand stops it before anything is written.
     * @input apps.registry.ts without the list of the applications.
     * @output Exit code 1; no folder of the application, config/apps.php unchanged.
     */
    public function test_a_changed_registry_leaves_nothing_half_created(): void
    {
        File::put("{$this->copy}/erp/src/app/apps/apps.registry.ts", "export {};\n");

        $this->assertSame(1, $this->create()->getExitCode());
        $this->assertDirectoryDoesNotExist("{$this->copy}/api/app/Apps/MyCrm");
        $this->assertFileEquals(base_path('config/apps.php'), "{$this->copy}/api/config/apps.php");
    }
}
