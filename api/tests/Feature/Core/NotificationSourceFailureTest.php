<?php

/**
 * @file NotificationSourceFailureTest.php
 * @path api/tests/Feature/Core/NotificationSourceFailureTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A failing notification source (e.g. a table of a patch that is not migrated yet -
 *   the log of 29. 11. 2026 had 28 errors "document_versions doesn't exist", one per poll of the
 *   menu) no longer breaks the notifications of the admin: the other modules still answer and the
 *   failure is logged at most once in CoreNotificationController::FAILURE_LOG_SECONDS.
 * @dependencies Tests\TestCase.
 */

namespace Tests\Feature\Core;

use App\Services\Notifications\CoreNotificationSource;
use App\Services\Notifications\NotificationContext;
use App\Services\Notifications\NotificationSource;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/**
 * @description CoreNotificationController with a failing source.
 */
class NotificationSourceFailureTest extends TestCase
{
    /**
     * @description The core source throws: the poll still answers 200 with the kinds of the
     *   applications, none of the core; two polls log one error.
     * @input core source throwing RuntimeException('table missing'); sysadmin; GET
     *   core/notifications twice; then the core source works again.
     * @output 200 ×2, kinds without module core, at least one kind of an application;
     *   Log::error once; with a working source the core kinds are back.
     */
    public function test_a_failing_source_does_not_break_the_notifications(): void
    {
        $this->signIn($this->sysadmin());
        $healthy = $this->getJson('/api/core/notifications')->assertOk()->json('data.kinds');
        $this->assertContains('core', array_column($healthy, 'module'));

        $this->app->instance(CoreNotificationSource::class, new class implements NotificationSource {
            public function kinds(NotificationContext $context): array
            {
                throw new RuntimeException('table missing');
            }
        });
        Log::spy();

        foreach ([1, 2] as $poll) {
            $kinds = $this->getJson('/api/core/notifications')->assertOk()->json('data.kinds');
            $this->assertNotContains('core', array_column($kinds, 'module'), "poll {$poll}");
            $this->assertNotEmpty($kinds, "poll {$poll}");
        }
        Log::shouldHaveReceived('error')->once()->withArgs(fn ($message) => str_contains($message, 'Notification source of the module core failed'));
    }
}
