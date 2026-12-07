<?php

/**
 * @file ChangelogTest.php
 * @path api/tests/Unit/Core/ChangelogTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the changelog (App\Support\Changelog\Changelog and the commands
 *   changelog:check / changelog:release / changelog:notes) on a temporary file, plus the check of
 *   the real file of the repository.
 * @dependencies
 * - Tests\TestCase (AppRegistry with the installed applications) + the test application
 *   ChangelogSiteApp (area `site` - the core tests never need an installed application).
 */

namespace Tests\Unit\Core;

use App\Models\Core\CoreLog;
use App\Support\Apps\AppManifest;
use App\Support\Changelog\Changelog;
use Tests\TestCase;

/**
 * @description App\Support\Changelog\Changelog.
 */
class ChangelogTest extends TestCase
{
    /** @var string Temporary changelog file. */
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = (string) tempnam(sys_get_temp_dir(), 'changelog');
        config(['apps.apps' => [...(array) config('apps.apps', []), ChangelogSiteApp::class]]);
        $this->app->instance(Changelog::class, new Changelog($this->file));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    /**
     * @description Writes the temporary changelog.
     * @param array<string, mixed> $data
     * @return Changelog
     */
    private function write(array $data): Changelog
    {
        file_put_contents($this->file, json_encode($data));

        return new Changelog($this->file);
    }

    /**
     * @description One change.
     * @param string $area
     * @param string $part
     * @param string $type
     * @return array<string, string>
     */
    private function change(string $area = 'core', string $part = 'admin', string $type = 'fixed'): array
    {
        return ['type' => $type, 'area' => $area, 'part' => $part, 'text' => "{$type} {$area} {$part}"];
    }

    /**
     * @description The changelog of the repository is valid (every release ships it).
     * @input api/resources/changelog/changelog.json.
     * @output No problem.
     */
    public function test_repository_changelog_is_valid(): void
    {
        $this->assertSame([], (new Changelog())->problems());
    }

    /**
     * @description Problems of a broken file are listed: unknown type / area / part, empty text,
     *   bad ref, bad version, duplicate version, bad date, wrong order, release without changes;
     *   a missing file and invalid JSON.
     * @input A file with each mistake; a missing file; '{'.
     * @output The matching messages.
     */
    public function test_problems(): void
    {
        $problems = $this->write([
            'unreleased' => [['type' => 'new', 'area' => 'blog', 'part' => 'x', 'text' => '', 'ref' => '57']],
            'releases' => [
                ['version' => '2026.1', 'date' => '2026-01-01', 'changes' => [$this->change()]],
                ['version' => 'v2', 'date' => '2026-02-01', 'changes' => [$this->change()]],
                ['version' => 'v2', 'date' => 'x', 'changes' => []],
            ],
        ])->problems();
        $text = implode("\n", $problems);
        foreach (['type must be', 'area must be', 'part must be', 'text must be', 'ref must look', 'version must look', 'newest first', 'listed twice', 'date must be', 'no changes'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }

        unlink($this->file);
        $this->assertStringContainsString('does not exist', (new Changelog($this->file))->problems()[0]);
        file_put_contents($this->file, '{');
        $this->assertStringContainsString('not valid JSON', (new Changelog($this->file))->problems()[0]);
    }

    /**
     * @description A release moves `unreleased` under the version at the top; the same version,
     *   an empty `unreleased` or a bad version is refused. changelog:check --release requires
     *   the section and an empty `unreleased`.
     * @input unreleased with 2 changes, released v2026.01.1; changelog:release v2026.02.1
     *   --date=2026-02-01; the same again; v2026.02.2 with nothing; "bad"; a note.
     * @output check fails before, passes after; releases [v2026.02.1, v2026.01.1], unreleased [];
     *   exit 1 for the refusals; check v2026.09.9 fails; v2026.02.2 with --note contains just the note.
     */
    public function test_release(): void
    {
        $this->write(['unreleased' => [$this->change(), $this->change('site', 'public')], 'releases' => [
            ['version' => 'v2026.01.1', 'date' => '2026-01-01', 'changes' => [$this->change()]],
        ]]);

        $this->artisan('changelog:check', ['--release' => 'v2026.02.1'])->assertExitCode(1);
        $this->artisan('changelog:release', ['version' => 'v2026.02.1', '--date' => '2026-02-01'])->expectsOutputToContain('2 change(s) released as v2026.02.1')->assertExitCode(0);
        $data = json_decode((string) file_get_contents($this->file), true);
        $this->assertSame(['v2026.02.1', 'v2026.01.1'], array_column($data['releases'], 'version'));
        $this->assertSame('2026-02-01', $data['releases'][0]['date']);
        $this->assertSame([], $data['unreleased']);

        $this->artisan('changelog:release', ['version' => 'v2026.02.1', '--date' => '2026-02-03'])->expectsOutputToContain('released already')->assertExitCode(1);
        $this->artisan('changelog:release', ['version' => 'v2026.02.2', '--date' => '2026-02-03'])->expectsOutputToContain('Nothing to release')->assertExitCode(1);
        $this->artisan('changelog:release', ['version' => 'bad'])->assertExitCode(1);
        $this->artisan('changelog:check', ['--release' => 'v2026.02.1'])->assertExitCode(0);
        $this->artisan('changelog:check', ['--release' => 'v2026.09.9'])->expectsOutputToContain('has no section')->assertExitCode(1);

        // A note makes a release possible without unreleased changes (first release of an installation).
        $this->artisan('changelog:release', ['version' => 'v2026.02.2', '--date' => '2026-02-03', '--note' => 'First release of acme.cz'])->assertExitCode(0);
        $data = json_decode((string) file_get_contents($this->file), true);
        $this->assertSame([['type' => 'added', 'area' => 'core', 'part' => 'admin', 'text' => 'First release of acme.cz']], $data['releases'][0]['changes']);
    }

    /**
     * @description The version of a release must be the next one of the month of its date: N from
     *   1 in a new month, last N + 1 in the same month; a skipped / repeated N, another month than
     *   the date or a date older than the newest release is refused and nothing is written.
     * @input releases v2026.11.6 (2026-11-21), v2026.11.5; release attempts with 1 unreleased change.
     * @output nextVersion 2026-11-29 = v2026.11.7, 2026-12-01 = v2026.12.1; v2026.11.8, v2026.12.1
     *   dated 2026-11-29, v2026.11.7 dated 2026-11-20 and a bad date refused (file unchanged);
     *   changelog:next prints v2026.11.7 (a bad date exits 1); v2026.11.7 released, then next
     *   v2026.11.8.
     */
    public function test_release_version_is_the_next_of_the_month(): void
    {
        $log = $this->write(['unreleased' => [$this->change()], 'releases' => [
            ['version' => 'v2026.11.6', 'date' => '2026-11-21', 'changes' => [$this->change()]],
            ['version' => 'v2026.11.5', 'date' => '2026-11-21', 'changes' => [$this->change()]],
        ]]);
        $this->assertSame('v2026.11.7', $log->nextVersion('2026-11-29'));
        $this->assertSame('v2026.12.1', $log->nextVersion('2026-12-01'));
        $before = (string) file_get_contents($this->file);

        foreach ([['v2026.11.8', '2026-11-29', 'is v2026.11.7'], ['v2026.12.1', '2026-11-29', 'is v2026.11.7'],
                  ['v2026.11.7', '2026-11-20', 'older than the newest'], ['v2026.11.7', '29.11.2026', 'must be YYYY-MM-DD']] as [$version, $date, $message]) {
            try {
                $log->release($version, $date);
                $this->fail("{$version} {$date} was released");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
        $this->assertSame($before, (string) file_get_contents($this->file));
        $this->artisan('changelog:next', ['--date' => '2026-11-29'])->expectsOutput('v2026.11.7')->assertExitCode(0);
        $this->artisan('changelog:next', ['--date' => 'today'])->assertExitCode(1);
        $this->assertSame(1, $log->release('v2026.11.7', '2026-11-29'));
        $this->artisan('changelog:next', ['--date' => '2026-11-30'])->expectsOutput('v2026.11.8')->assertExitCode(0);
    }

    /**
     * @description Texts must be English: a Czech sentence is a problem (in `unreleased` and in a
     *   release); an English text quoting a Czech label passes; versions out of order or in another
     *   format are problems.
     * @input unreleased: a Czech sentence, an English one quoting "Nástěnka"; releases v2026.11.1
     *   above v2026.11.2, then "v2026.13.1".
     * @output "unreleased[0]: text must be in English" only; "versions must be newest first";
     *   "version must look like".
     */
    public function test_texts_are_english_and_versions_ordered(): void
    {
        $problems = $this->write([
            'unreleased' => [
                ['type' => 'fixed', 'area' => 'core', 'part' => 'admin', 'text' => 'Kalendář: události odkazují přímo na záznam a připomínky na seznam.'],
                ['type' => 'changed', 'area' => 'core', 'part' => 'admin', 'text' => 'Czech labels: Dashboard is now "Nástěnka" and Edit is "Upravit".'],
            ],
            'releases' => [
                ['version' => 'v2026.11.1', 'date' => '2026-11-21', 'changes' => [$this->change()]],
                ['version' => 'v2026.11.2', 'date' => '2026-11-20', 'changes' => [$this->change()]],
                ['version' => 'v2026.13.1', 'date' => '2026-11-19', 'changes' => [$this->change()]],
            ],
        ])->problems();

        $this->assertContains('unreleased[0]: text must be in English', $problems);
        $this->assertEmpty(array_filter($problems, fn ($p) => str_starts_with($p, 'unreleased[1]')));
        $this->assertNotEmpty(array_filter($problems, fn ($p) => str_contains($p, 'v2026.11.2: versions must be newest first')));
        $this->assertNotEmpty(array_filter($problems, fn ($p) => str_contains($p, 'v2026.13.1: version must look like')));
    }

    /**
     * @description Releases for a reader: up to the running version, only the given areas / part,
     *   releases without such a change left out, security first; an unknown running version
     *   (development) shows all. Notes of one release in Markdown.
     * @input v3 (site public), v2 (core admin fixed + core admin security #5), v1 (shop admin).
     * @output core up to v2: [v2], security first; site public: [v3]; dev: all three; notes v2:
     *   "### Security" before "### Fixed"; notes v9: null, the command exits 1.
     */
    public function test_releases_for_and_notes(): void
    {
        $log = $this->write(['unreleased' => [], 'releases' => [
            ['version' => 'v3', 'date' => '2026-03-01', 'changes' => [$this->change('site', 'public')]],
            ['version' => 'v2', 'date' => '2026-02-01', 'changes' => [$this->change(), $this->change('core', 'admin', 'security') + ['ref' => '#5']]],
            ['version' => 'v1', 'date' => '2026-01-01', 'changes' => [$this->change('shop')]],
        ]]);

        $core = $log->releasesFor(['core'], null, 'v2');
        $this->assertSame(['v2'], array_column($core, 'version'));
        $this->assertSame(['security', 'fixed'], array_column($core[0]['changes'], 'type'));
        $this->assertSame('#5', $core[0]['changes'][0]['ref']);
        $this->assertSame(['v3'], array_column($log->releasesFor(['site'], 'public', 'v3'), 'version'));
        $this->assertSame([], $log->releasesFor(['site'], 'admin', 'v3'));
        $this->assertSame(['v3', 'v2', 'v1'], array_column($log->releasesFor(['core', 'site', 'shop'], null, 'dev'), 'version'));

        $notes = (string) $log->notes('v2');
        $this->assertLessThan(strpos($notes, '### Fixed'), strpos($notes, '### Security'));
        $this->assertStringContainsString('- **core / admin**: security core admin (#5)', $notes);
        $this->assertNull($log->notes('v9'));
        $this->artisan('changelog:notes', ['version' => 'v9'])->assertExitCode(1);
    }

    /**
     * @description A change of a sysadmin-only feature (`audience: sysadmin`): valid only with
     *   that value and never for the public part; kept only for a sysadmin reader; a release
     *   carries the field over.
     * @input audience sysadmin (admin); audience 'everyone'; audience null; audience sysadmin on a
     *   public change; a v1 with one change for everybody and one for the sysadmin.
     * @output No problem for the first; 3 problems; non-sysadmin 1 change, sysadmin 2 (without the
     *   field in the answer); release keeps the field.
     */
    public function test_changes_for_the_sysadmin_only(): void
    {
        $only = $this->change() + ['audience' => 'sysadmin'];
        $this->assertSame([], $this->write(['unreleased' => [$only], 'releases' => []])->problems());
        $this->assertSame([
            'unreleased[0]: audience must be one of sysadmin',
            'unreleased[1]: audience must be one of sysadmin',
            'unreleased[2]: a public change cannot be for the sysadmin only',
        ], $this->write(['unreleased' => [
            $this->change() + ['audience' => 'everyone'],
            $this->change() + ['audience' => null],
            $this->change('site', 'public') + ['audience' => 'sysadmin'],
        ], 'releases' => []])->problems());

        $log = $this->write(['unreleased' => [$only], 'releases' => [
            ['version' => 'v1', 'date' => '2026-01-01', 'changes' => [$this->change('core', 'admin', 'added'), $only]],
        ]]);
        $this->assertCount(1, $log->releasesFor(['core'], null, 'v1')[0]['changes']);
        $both = $log->releasesFor(['core'], null, 'v1', true)[0]['changes'];
        $this->assertCount(2, $both);
        $this->assertArrayNotHasKey('audience', $both[1]);
        $this->assertSame([], $this->write(['unreleased' => [], 'releases' => [
            ['version' => 'v1', 'date' => '2026-01-01', 'changes' => [$only]],
        ]])->releasesFor(['core'], null, 'v1'));

        $this->write(['unreleased' => [$only], 'releases' => []])->release('v2026.02.1', '2026-02-01');
        $this->assertSame('sysadmin', json_decode((string) file_get_contents($this->file), true)['releases'][0]['changes'][0]['audience']);
    }
}

/**
 * @description Test application: the area `site` of the changelog.
 */
final class ChangelogSiteApp extends AppManifest
{
    /** @description Test id. */
    public function id(): string
    {
        return 'site';
    }

    /** @description Test tab permission. */
    public function tabPermission(): string
    {
        return 'view-site';
    }

    /** @description The core log (any log model). */
    public function logModel(): string
    {
        return CoreLog::class;
    }
}
