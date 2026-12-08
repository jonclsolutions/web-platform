<?php
/**
 * @file LogChangeEventsTest.php
 * @path api/tests/Unit/Core/LogChangeEventsTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The changes of data of every log (AuditLog::changeEvents() - the preset `changes`
 *   of a log list and the metric "Změny dat" of a dashboard): each log keeps the shared change
 *   types, adds only its own, never an error or a sign-in, and lists no type twice - a log with
 *   its own event types (a reservation created …) must not make its changes disappear or count
 *   an error as a change (audit D3 of the dashboards).
 * @dependencies AppRegistry, AppManifest::logModel(), AuditLog, CoreLog.
 */

namespace Tests\Unit\Core;

use App\Models\Core\AuditLog;
use App\Models\Core\CoreLog;
use App\Support\Apps\AppRegistry;
use Tests\TestCase;

class LogChangeEventsTest extends TestCase
{
    /**
     * @description The change types of the core log and of the log of every installed application.
     * @input CoreLog and AppRegistry::installed() → logModel().
     * @output Each list contains CHANGE_EVENTS, has no duplicates, no ERROR_EVENTS and no
     *   AUTH_EVENTS; the core log has exactly CHANGE_EVENTS.
     */
    public function test_every_log_keeps_the_shared_changes_and_no_errors(): void
    {
        $this->assertSame(AuditLog::CHANGE_EVENTS, CoreLog::changeEvents());

        $logs = [CoreLog::class];
        foreach (AppRegistry::installed() as $app) {
            $logs[] = $app->logModel();
        }
        foreach (array_unique($logs) as $log) {
            $events = $log::changeEvents();
            $this->assertSame([], array_values(array_diff(AuditLog::CHANGE_EVENTS, $events)), "{$log} lost a shared change type.");
            $this->assertSame(count($events), count(array_unique($events)), "{$log} lists a change type twice.");
            $this->assertSame([], array_values(array_intersect($events, [...AuditLog::ERROR_EVENTS, ...AuditLog::AUTH_EVENTS])), "{$log} counts an error or a sign-in as a change.");
        }
    }
}
