<?php

/**
 * @file HelpdeskLogTest.php
 * @path api/tests/Apps/Helpdesk/Feature/HelpdeskLogTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the audit log of the application "Helpdesk"
 *   (HelpdeskLogController): permission, newest first, filters, detail; the browser cannot write.
 * @dependencies Tests\TestCase.
 */

namespace Tests\Apps\Helpdesk\Feature;

use App\Apps\Helpdesk\Models\HelpdeskLog;
use Tests\TestCase;

/**
 * @description /api/helpdesk/logs.
 */
class HelpdeskLogTest extends TestCase
{
    /**
     * @description Inserts a log row (created_at is not mass assignable).
     * @param array<string, mixed> $attributes Column overrides.
     * @return HelpdeskLog
     */
    private function log(array $attributes = []): HelpdeskLog
    {
        return HelpdeskLog::forceCreate(array_merge([
            'event_type' => 'update', 'module' => 'Helpdesk', 'description' => 'Changed', 'origin' => '127.0.0.1',
            'user_plain' => 'system', 'user_id_plain' => '0',
        ], $attributes));
    }

    /**
     * @description List and detail need helpdesk-view-logs; newest first; a filter narrows the
     *   list; the browser cannot write.
     * @input Account without / with the permission; rows A (yesterday, create) and B (today).
     * @output 403; B first; event_type=create returns A; detail of A; 404 for an unknown id;
     *   POST 405.
     */
    public function test_log(): void
    {
        $this->signIn($this->user());
        $this->getJson('/api/helpdesk/logs')->assertStatus(403);

        $this->signIn($this->userWith(['helpdesk-view-logs']));
        $a = $this->log(['created_at' => now()->subDay(), 'event_type' => 'create']);
        $b = $this->log(['created_at' => now()]);

        $this->getJson('/api/helpdesk/logs')->assertOk()->assertJsonPath('data.0.id', $b->id);
        $this->getJson('/api/helpdesk/logs?event_type=create')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $a->id);
        $this->getJson("/api/helpdesk/logs/{$a->id}")->assertOk()->assertJsonPath('data.event_type', 'create');
        $this->getJson('/api/helpdesk/logs/999')->assertNotFound();
        $this->postJson('/api/helpdesk/logs', [])->assertStatus(405);
    }
}
