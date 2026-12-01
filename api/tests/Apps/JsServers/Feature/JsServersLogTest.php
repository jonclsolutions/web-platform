<?php

/**
 * @file JsServersLogTest.php
 * @path api/tests/Apps/JsServers/Feature/JsServersLogTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the audit log of the application "JS Servery"
 *   (JsServersLogController): sysadmin only, newest first, filters, detail; the browser cannot write.
 * @dependencies Tests\TestCase.
 */

namespace Tests\Apps\JsServers\Feature;

use App\Apps\JsServers\Models\JsServersLog;
use Tests\TestCase;

/**
 * @description /api/js-servers/logs.
 */
class JsServersLogTest extends TestCase
{
    /**
     * @description Inserts a log row (created_at is not mass assignable).
     * @param array<string, mixed> $attributes Column overrides.
     * @return JsServersLog
     */
    private function log(array $attributes = []): JsServersLog
    {
        return JsServersLog::forceCreate(array_merge([
            'event_type' => 'update', 'module' => 'JsServers', 'description' => 'Changed', 'origin' => '127.0.0.1',
            'user_plain' => 'system', 'user_id_plain' => '0',
        ], $attributes));
    }

    /**
     * @description List and detail are the sysadmin's only (no permission opens them); newest
     *   first; a filter narrows the list; the browser cannot write.
     * @input Account with js-servers-view-logs; the sysadmin; rows A (yesterday, create) and B (today).
     * @output 403; B first; event_type=create returns A; detail of A; 404 for an unknown id;
     *   POST 405.
     */
    public function test_log(): void
    {
        $this->signIn($this->userWith(['js-servers-view-logs']));
        $this->getJson('/api/js-servers/logs')->assertStatus(403);

        $this->signIn($this->sysadmin());
        $a = $this->log(['created_at' => now()->subDay(), 'event_type' => 'create']);
        $b = $this->log(['created_at' => now()]);

        $this->getJson('/api/js-servers/logs')->assertOk()->assertJsonPath('data.0.id', $b->id);
        $this->getJson('/api/js-servers/logs?event_type=create')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $a->id);
        $this->getJson("/api/js-servers/logs/{$a->id}")->assertOk()->assertJsonPath('data.event_type', 'create');
        $this->getJson('/api/js-servers/logs/999')->assertNotFound();
        $this->postJson('/api/js-servers/logs', [])->assertStatus(405);
    }
}
