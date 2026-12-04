<?php
/**
 * @file RealtimeTypesTest.php
 * @path api/tests/Unit/Core/RealtimeTypesTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The signal types of the instant updates stay apart (audit R-18): every type of an
 *   application starts with its own prefix (AppManifest::realtimePrefix()), no application takes
 *   `core` / `auth` or the prefix of another one, and no type is registered twice - a new
 *   application cannot send (or make a page hear) the signals of another part.
 * @dependencies AppRegistry, AppManifest, Realtime, Signal
 */

namespace Tests\Unit\Core;

use App\Support\Apps\AppManifest;
use App\Support\Apps\AppRegistry;
use App\Support\Realtime\Realtime;
use App\Support\Realtime\Signal;
use Tests\TestCase;

class RealtimeTypesTest extends TestCase
{
    /**
     * @description Prefixes of the installed applications are unique, valid type segments and
     *   not the ones of the core; each type of an application starts with its prefix and matches
     *   Signal::TYPE_PATTERN; all known types are unique.
     * @input AppRegistry::installed() (every application of config/apps.php), Realtime::knownTypes().
     * @output For each application: prefix ≠ core / auth / another prefix, types "<prefix>.…";
     *   knownTypes() without duplicates.
     */
    public function test_types_of_applications_are_prefixed_and_unique(): void
    {
        $prefixes = [];
        foreach (AppRegistry::installed() as $id => $app) {
            $prefix = $app->realtimePrefix();
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $prefix, "Prefix of {$id}");
            $this->assertNotContains($prefix, ['core', 'auth'], "Application {$id} takes a prefix of the core.");
            $this->assertArrayNotHasKey($prefix, $prefixes, "Applications {$id} and " . ($prefixes[$prefix] ?? '') . ' share a prefix.');
            $prefixes[$prefix] = $id;
            foreach ($app->realtimeSignals() as $type) {
                $this->assertStringStartsWith($prefix . '.', $type, "Type {$type} of {$id}");
                $this->assertMatchesRegularExpression(Signal::TYPE_PATTERN, $type);
            }
        }
        $types = Realtime::knownTypes();
        $this->assertSame(array_values(array_unique($types)), $types);
    }

    /**
     * @description Default prefix of a manifest: its id with `_` for `-` (a type segment has no
     *   hyphen) - checked on a manifest of the test, so the core test knows no real application
     *   (module independence, audit A2-04).
     * @input Anonymous manifest with id "my-new-app".
     * @output "my_new_app".
     */
    public function test_default_prefix_is_the_id(): void
    {
        $app = new class extends AppManifest {
            public function id(): string
            {
                return 'my-new-app';
            }

            public function tabPermission(): string
            {
                return 'view-my-new-app';
            }

            public function logModel(): string
            {
                return \App\Models\Core\CoreLog::class;
            }
        };

        $this->assertSame('my_new_app', $app->realtimePrefix());
    }
}
