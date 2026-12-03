<?php

/**
 * @file AlertSettingsApiTest.php
 * @path api/tests/Apps/JsServers/Feature/AlertSettingsApiTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The page Nastavení of JS Servery (AlertSettingsController): sysadmin only; the own
 *   choice of the e-mails (switched for the signed-in account only, a change logged once); the
 *   state of the delivery (recipients, e-mails waiting, the last run, the rules); validation.
 * @dependencies Tests\TestCase.
 */

namespace Tests\Apps\JsServers\Feature;

use App\Apps\JsServers\Models\JsServersAlert;
use App\Apps\JsServers\Models\JsServersLog;
use App\Apps\JsServers\Models\JsServersRecipient;
use App\Apps\JsServers\Support\ServerAlerts;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * @description /api/js-servers/settings.
 */
class AlertSettingsApiTest extends TestCase
{
    /**
     * @description The endpoints are the sysadmin's only.
     * @input An account with every permission; GET and PUT.
     * @output 403 ×2, nothing stored.
     */
    public function test_only_the_sysadmin(): void
    {
        $this->signIn($this->userWith(['view-core', 'sysadmin', 'view-js-servers', 'js-servers-view-logs']));

        $this->getJson('/api/js-servers/settings')->assertForbidden();
        $this->putJson('/api/js-servers/settings', ['email' => true])->assertForbidden();
        $this->assertSame(0, JsServersRecipient::query()->count());
    }

    /**
     * @description The answer: the own choice (off at first), the recipients, the e-mails waiting,
     *   the last run and the rules.
     * @input A sysadmin; another one with the e-mails on and an open problem nobody was told
     *   about; the last run stored.
     * @output email false, recipients 1, pending 1, last_run_at, 30 / 5 / 60.
     */
    public function test_the_answer(): void
    {
        // a fixed clock - the stored run and the expected answer must not fall into two seconds
        $this->travelTo(now()->startOfSecond());
        $this->signIn($this->sysadmin());
        $other = $this->sysadmin(['user_email' => 'other@example.com']);
        JsServersRecipient::query()->create(['user_id' => $other->id]);
        JsServersAlert::query()->create(['server_id' => 9, 'name' => 'A', 'domain' => 'a.cz', 'open' => ['disk_space' => []], 'resolved' => []]);
        Cache::put(ServerAlerts::LAST_RUN_KEY, now()->subMinutes(3)->getTimestamp());

        $data = $this->getJson('/api/js-servers/settings')->assertOk()->json('data');

        $this->assertSame([
            'email' => false, 'recipients' => 1, 'pending' => 1, 'last_run_at' => \App\Support\Time\AppTime::api(now()->subMinutes(3)->startOfSecond()),
            'silent_after_minutes' => 30, 'interval_minutes' => 5, 'cooldown_minutes' => 60,
        ], $data);
    }

    /**
     * @description Switching the e-mails on and off: only the own account, one log row per change,
     *   the same choice again changes nothing; the answer follows.
     * @input PUT true; PUT true; PUT false; PUT false.
     * @output on (recipient, 1 log alerts_on); same; off (no recipient, log alerts_off); same; 2 logs.
     */
    public function test_switching_the_emails(): void
    {
        $me = $this->signIn($this->sysadmin());

        $this->putJson('/api/js-servers/settings', ['email' => true])->assertOk()->assertJsonPath('data.email', true)->assertJsonPath('data.recipients', 1);
        $this->putJson('/api/js-servers/settings', ['email' => true])->assertOk()->assertJsonPath('data.email', true);
        $this->assertSame([$me->id], JsServersRecipient::query()->pluck('user_id')->all());

        $this->putJson('/api/js-servers/settings', ['email' => false])->assertOk()->assertJsonPath('data.email', false)->assertJsonPath('data.recipients', 0);
        $this->putJson('/api/js-servers/settings', ['email' => false])->assertOk();
        $this->assertSame(0, JsServersRecipient::query()->count());

        $logs = JsServersLog::query()->orderBy('id')->get();
        $this->assertSame(['alerts_on', 'alerts_off'], $logs->pluck('event_type')->all());
        $this->assertSame(['JsServersAlerts', 'JsServersAlerts'], $logs->pluck('module')->all());
        $this->assertSame('E-mails of JS Servery switched on', $logs[0]->description);
    }

    /**
     * @description The choice must be a boolean.
     * @input PUT {}; PUT {email: 'yes'}.
     * @output 422 ×2 on `email`.
     */
    public function test_validation(): void
    {
        $this->signIn($this->sysadmin());

        $this->putJson('/api/js-servers/settings', [])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->putJson('/api/js-servers/settings', ['email' => 'yes'])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    /**
     * @description Deleting an account removes its choice (foreign key, cascade).
     * @input A sysadmin with the e-mails on, deleted for good.
     * @output No recipient row.
     */
    public function test_the_choice_goes_with_the_account(): void
    {
        $user = $this->sysadmin();
        JsServersRecipient::query()->create(['user_id' => $user->id]);

        $user->forceDelete();

        $this->assertSame(0, JsServersRecipient::query()->count());
    }
}
