<?php

/**
 * @file SupportTest.php
 * @path api/tests/Feature/Core/SupportTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of "Nahlásit chybu" of the administration (core/support): access, storing
 *   and removing the key (never given out nor logged), the address for a click and its fallbacks, the
 *   signed request, the test of the key.
 * @dependencies Tests\TestCase.
 */

namespace Tests\Feature\Core;

use App\Models\Core\CoreLog;
use App\Models\Core\CoreSupportSetting;
use App\Support\SystemStatus\StatusReporter;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * @description /api/core/support.
 */
class SupportTest extends TestCase
{
    private const ID = 'abc_0123456789abcdef01234567';
    private const PAGE = 'https://support.example/help';

    /** @var string A key of the support. */
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'app.version' => '2026.12.9', 'support.page_url' => self::PAGE, 'support.link_url' => 'https://support.example/api/link']);
        $this->app->forgetInstance('encrypter');
        $this->key = self::ID . '_' . bin2hex(random_bytes(32));
        Http::preventStrayRequests();
    }

    /** @description Stores the key. */
    private function connect(): void
    {
        CoreSupportSetting::create(['secret' => $this->key, 'secret_changed_at' => now()]);
    }

    /**
     * @description Signed out 401; without a permission 403; the button and the settings have their own
     *   permissions; the sysadmin has both.
     * @input The 5 endpoints as a guest, without a permission, with core-support-use, -manage, as the sysadmin.
     * @output 401 ×5; 403 ×5; 200 ×2 + 403 ×3; 403 ×2 + 200 ×3; 200 ×5.
     */
    public function test_access(): void
    {
        $use = [['GET', ''], ['POST', '/link']];
        $manage = [['GET', '/settings'], ['PUT', '/settings'], ['POST', '/test']];
        $check = function (array $endpoints, int $status): void {
            foreach ($endpoints as [$method, $path]) {
                $this->json($method, "/api/core/support{$path}", ['key' => null])->assertStatus($status);
            }
        };
        $check([...$use, ...$manage], 401);
        $this->signIn($this->userWith(['view-core']));
        $check([...$use, ...$manage], 403);
        $this->signIn($this->userWith(['core-support-use']));
        $check($use, 200);
        $check($manage, 403);
        $this->signIn($this->userWith(['core-support-manage']));
        $check($use, 403);
        $check($manage, 200);
        $this->signIn($this->sysadmin());
        $check([...$use, ...$manage], 200);
    }

    /**
     * @description The key is stored encrypted, given out by no answer nor log; a wrong form is refused;
     *   removing it hides the button.
     * @input GET; PUT of wrong keys; PUT of the key (with spaces around); PUT null.
     * @output has_key false; 422 ×3; has_key true and available; false again; 2 log rows without the key.
     */
    public function test_the_key(): void
    {
        $this->signIn($this->sysadmin());
        $this->getJson('/api/core/support/settings')->assertExactJson(['data' => ['has_key' => false, 'key_changed_at' => null]]);
        foreach (['x', self::ID, $this->key . '0'] as $wrong) {
            $this->putJson('/api/core/support/settings', ['key' => $wrong])->assertStatus(422)->assertJsonValidationErrors('key');
        }
        $this->putJson('/api/core/support/settings', [])->assertStatus(422);

        $saved = $this->putJson('/api/core/support/settings', ['key' => "  {$this->key} "])->assertOk()->assertJsonPath('data.has_key', true);
        $this->assertSame($this->key, CoreSupportSetting::current()->secret);
        $this->getJson('/api/core/support')->assertExactJson(['data' => ['available' => true]]);
        $secret = substr($this->key, -64);
        $everything = $saved->getContent() . $this->getJson('/api/core/support/settings')->getContent() . json_encode(DB::table('core_support_settings')->get()) . json_encode(CoreLog::all());
        $this->assertStringNotContainsString($secret, $everything);

        $this->putJson('/api/core/support/settings', ['key' => null])->assertOk()->assertJsonPath('data.has_key', false);
        $this->getJson('/api/core/support')->assertExactJson(['data' => ['available' => false]]);
        $this->assertSame(['support_key_changed', 'support_key_removed'], CoreLog::where('event_type', 'like', 'support%')->orderBy('id')->pluck('event_type')->all());
        $this->assertSame(1, CoreSupportSetting::count());
    }

    /**
     * @description A click sends a signed request with the account and the page, without the key; the
     *   answer is given on.
     * @input POST link { page, lang } with the key stored.
     * @output url of the support, is_direct; a valid signature over the exact body; email, name, page, version, lang; no key.
     */
    public function test_a_click_asks_for_a_link(): void
    {
        $this->connect();
        $user = $this->signIn($this->userWith(['core-support-use'], ['full_name' => 'Eva Malá']));
        Http::fake(['support.example/*' => Http::response(['data' => ['url' => self::PAGE . '#tok']])]);

        $this->postJson('/api/core/support/link', ['page' => '/admin/shop/orders', 'lang' => 'cz'])->assertOk()->assertExactJson(['data' => ['url' => self::PAGE . '#tok', 'is_direct' => true]]);
        Http::assertSent(function (ClientRequest $request) use ($user) {
            $body = $request->body();
            $signature = 'sha256=' . StatusReporter::sign(substr($this->key, -64), $request->header('X-Support-Timestamp')[0], $request->header('X-Support-Nonce')[0], $body);

            return $request->header('X-Support-Id')[0] === self::ID && $request->header('X-Support-Signature')[0] === $signature && !str_contains($body, substr($this->key, -64))
                && json_decode($body, true) === ['format' => 1, 'version' => '2026.12.9', 'email' => $user->user_email, 'name' => 'Eva Malá', 'page' => '/admin/shop/orders', 'lang' => 'cz'];
        });
        $this->postJson('/api/core/support/link', ['page' => 'https://jinde.cz'])->assertStatus(422);
    }

    /**
     * @description Whatever goes wrong, the plain page opens; an address of another site is never given on.
     * @input No key; 401; 500; no connection; an answer with another host, http, user info, nothing; an address set to http.
     * @output url = the plain page, is_direct false every time.
     */
    public function test_a_failure_opens_the_plain_page(): void
    {
        $this->signIn($this->userWith(['core-support-use']));
        $plain = fn () => $this->postJson('/api/core/support/link', [])->assertOk()->assertExactJson(['data' => ['url' => self::PAGE, 'is_direct' => false]]);
        $plain();
        $this->connect();
        $answers = [Http::response([], 401), Http::response([], 500), fn () => throw new \Illuminate\Http\Client\ConnectionException('x')];
        foreach (['https://evil.example/help#t', 'http://support.example/help#t', 'https://a@support.example/help', 'https://support.example.evil.cz/', 'javascript:alert(1)', '', null] as $url) {
            $answers[] = Http::response(['data' => ['url' => $url]]);
        }
        foreach ($answers as $answer) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(['*' => $answer]);
            $plain();
        }
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake();
        config(['support.link_url' => 'http://support.example/api/link']);
        $plain();
        Http::assertNothingSent();
    }

    /**
     * @description The test of the key says what is wrong.
     * @input No key; accepted; 401; 500.
     * @output no_key; ok with the project; refused; unreachable.
     */
    public function test_the_connection(): void
    {
        $this->signIn($this->userWith(['core-support-manage']));
        $this->postJson('/api/core/support/test')->assertExactJson(['data' => ['result' => 'no_key', 'project' => '']]);
        $this->connect();
        Http::fake(['*' => Http::sequence()->push(['data' => ['project' => 'E-shop']])->push([], 401)->push([], 500)]);
        $this->postJson('/api/core/support/test')->assertExactJson(['data' => ['result' => 'ok', 'project' => 'E-shop']]);
        $this->postJson('/api/core/support/test')->assertJsonPath('data.result', 'refused');
        $this->postJson('/api/core/support/test')->assertJsonPath('data.result', 'unreachable');
    }
}
