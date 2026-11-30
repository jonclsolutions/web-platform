<?php

/**
 * @file UserPreferenceTest.php
 * @path api/tests/Feature/Core/UserPreferenceTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the colour mode of the administration (My account → Preferences,
 *   PUT /api/user/preferences): every signed-in account sets its OWN mode without any permission,
 *   only light / dark are accepted, the session answer (/user) and the account record bring it,
 *   a new account is light, nothing is written to the audit log.
 * @dependencies Tests\TestCase (InteractsWithAccounts), App\Support\Ui\UiTheme.
 */

namespace Tests\Feature\Core;

use App\Models\Core\CoreLog;
use App\Support\Ui\UiTheme;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * @description Colour mode of the administration per account.
 */
class UserPreferenceTest extends TestCase
{
    /**
     * @description An account without any permission switches its own mode to dark and back; the
     *   session answer and its own record bring the stored value; another account stays light.
     * @input Account without permissions: PUT dark; GET /user; GET own record; PUT light.
     * @output 200 {data: {ui_theme: dark}}; /user data.user.ui_theme dark; record dark; another account light;
     *   then light again.
     */
    public function test_an_account_sets_its_own_mode(): void
    {
        $other = $this->user();
        $me = $this->signIn($this->userWith([]));

        $this->putJson('/api/user/preferences', ['ui_theme' => 'dark'])->assertOk()->assertExactJson(['data' => ['ui_theme' => 'dark']]);
        $this->getJson('/api/user')->assertOk()->assertJsonPath('data.user.ui_theme', 'dark');
        $this->getJson("/api/core/users/{$me->id}")->assertOk()->assertJsonPath('data.ui_theme', 'dark');
        $this->assertSame('dark', $me->fresh()->ui_theme);
        $this->assertSame('light', $other->fresh()->ui_theme);

        $this->putJson('/api/user/preferences', ['ui_theme' => 'light'])->assertOk()->assertExactJson(['data' => ['ui_theme' => 'light']]);
        $this->assertSame('light', $me->fresh()->ui_theme);
    }

    /**
     * @description Only the two modes; the value is required; a guest gets 401; no audit log line.
     * @input PUT 'blue', [], {}, a list; a guest PUT dark; count of core_logs before / after.
     * @output 422 ui_theme ×4; 401; the audit log unchanged.
     */
    public function test_only_light_or_dark_and_no_log(): void
    {
        $this->putJson('/api/user/preferences', ['ui_theme' => 'dark'])->assertUnauthorized();

        $this->signIn($this->userWith([]));
        $logs = CoreLog::query()->count();
        foreach ([['ui_theme' => 'blue'], [], ['ui_theme' => ''], ['ui_theme' => ['dark']]] as $body) {
            $this->putJson('/api/user/preferences', $body)->assertStatus(422)->assertJsonValidationErrors('ui_theme');
        }
        $this->putJson('/api/user/preferences', ['ui_theme' => 'dark'])->assertOk();
        $this->assertSame($logs, CoreLog::query()->count());
    }

    /**
     * @description A new account is light; an unknown stored value is sent as light.
     * @input New account; stored value 'neon'.
     * @output ui_theme light both times (UiTheme::of).
     */
    public function test_light_by_default(): void
    {
        $me = $this->signIn($this->userWith([]));
        $this->getJson('/api/user')->assertJsonPath('data.user.ui_theme', UiTheme::LIGHT);

        DB::table('users')->where('id', $me->id)->update(['ui_theme' => 'neon']);
        $this->getJson('/api/user')->assertJsonPath('data.user.ui_theme', UiTheme::LIGHT);
    }
}
