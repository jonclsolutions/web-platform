<?php

/**
 * @file ShopLogTest.php
 * @path api/tests/Apps/Shop/Feature/ShopLogTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the shop audit log (ShopLogController): list with filters
 *   and search, detail, own entries written by the admin frontend.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopLog;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/logs.
 */
class ShopLogTest extends TestCase
{
    use ShopFixtures;

    /**
     * @description Inserts a shop log row (created_at is not mass assignable).
     * @param array<string, mixed> $attributes Column overrides.
     * @return ShopLog
     */
    private function log(array $attributes = []): ShopLog
    {
        return ShopLog::forceCreate(array_merge([
            'event_type' => 'update', 'module' => 'ShopProduct', 'description' => 'Changed', 'origin' => '127.0.0.1',
            'user_plain' => 'system', 'user_id_plain' => '0',
        ], $attributes));
    }

    /**
     * @description List: permission, newest first, column filters, global search, export.
     * @input Row A (yesterday, create / ShopOrder / eve@x.cz / 10.1.1.1 / 'Order added') and row B (today).
     * @output 403 without shop-view-logs; B first; each filter and the search return only A;
     *   no_pagination returns both.
     */
    public function test_index(): void
    {
        $this->signIn($this->user());
        $this->getJson('/api/shop/logs')->assertStatus(403);

        $this->signIn($this->userWith(['shop-view-logs']));
        $a = $this->log(['created_at' => now()->subDay(), 'event_type' => 'create', 'module' => 'ShopOrder', 'user_plain' => 'eve@x.cz', 'origin' => '10.1.1.1', 'description' => 'Order added']);
        $b = $this->log(['created_at' => now()]);

        $this->getJson('/api/shop/logs?per_page=1')->assertOk()->assertJson(['meta' => ['total' => 2, 'last_page' => 2]])->assertJsonPath('data.0.id', $b->id);
        foreach (["id={$a->id}", 'event_type=create', 'module=ShopOrder', 'user_plain=eve@', 'origin=10.1', 'search=Order%20add'] as $filter) {
            $this->getJson("/api/shop/logs?{$filter}")->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $a->id);
        }
        $this->getJson('/api/shop/logs?no_pagination=true&sort_by=id&sort_direction=asc')->assertJsonPath('data.*.id', [$a->id, $b->id]);
    }

    /**
     * @description The detail is the shared shape of every audit log (AuditLogResource): the
     *   account id and the stored e-mail of the actor, the decoded context; 404 for an unknown row.
     * @input Row of an existing account with context, row without account; GET /999.
     * @output user_id = id of the account / null, user_plain as stored, context_data decoded; 404.
     */
    public function test_show(): void
    {
        $actor = $this->signIn($this->userWith(['shop-view-logs']));
        $own = $this->log(['user_id' => $actor->id, 'user_plain' => $actor->user_email, 'context_data' => ['k' => 'v']]);
        $anonymous = $this->log();

        $this->getJson("/api/shop/logs/{$own->id}")->assertOk()->assertJsonPath('data.user_id', $actor->id)->assertJsonPath('data.user_plain', $actor->user_email)->assertJsonPath('data.context_data.k', 'v');
        $this->getJson("/api/shop/logs/{$anonymous->id}")->assertJsonPath('data.user_id', null);
        $this->getJson('/api/shop/logs/999')->assertStatus(404);
    }

    /**
     * @description The browser cannot write the e-shop log; an export of e-shop data is logged by
     *   the server into the e-shop log.
     * @input POST shop/logs; GET shop/logs?export=csv with shop-view-logs.
     * @output 405; shop log row export_csv "Exported 0 records (CSV) from api/shop/logs".
     */
    public function test_browser_cannot_write_and_exports_are_logged_by_the_server(): void
    {
        $this->signIn($this->userWith(['shop-view-logs']));

        $this->postJson('/api/shop/logs', ['event_type' => 'export_csv', 'module' => 'shop/orders', 'description' => 'Exported'])->assertStatus(405);
        $this->getJson('/api/shop/logs?export=csv&no_pagination=true')->assertOk();

        $this->assertSame(['export_csv'], ShopLog::pluck('event_type')->all());
        $this->assertSame('Exported 0 records (CSV) from api/shop/logs', ShopLog::sole()->description);
    }

    /**
     * @description Every module and event the code of the shop writes to the log can be filtered and has its text in both languages.
     * @input The code of app/Apps/Shop, shop-logs.config.ts, i18n of the administration.
     * @output No module or event missing in the filter, no text missing.
     */
    public function test_the_filter_knows_every_module_and_event(): void
    {
        $admin = base_path('../erp/src/app/apps/shop/admin');
        $config = file_get_contents("{$admin}/shop-logs/shop-logs.config.ts");
        [$modules, $events] = [[], ['error', 'payment', 'payment_problem', 'payment_refund', 'payment_dispute', 'payment_reminder', 'auto_cancel']];
        foreach (\Illuminate\Support\Facades\File::allFiles(app_path('Apps/Shop')) as $file) {
            $code = $file->getExtension() === 'php' ? $file->getContents() : '';
            preg_match_all("/ShopLog::class,\s*'([a-z_]+)'/", $code, $event);
            preg_match_all("/ShopLog::class,\s*[^;]*?'(Shop[A-Za-z]*(?: \([A-Za-z]+\))?)'/", $code, $module);
            preg_match_all("/LOG_MODULE = '([^']+)'/", $code, $constant);
            $events = [...$events, ...$event[1]];
            $modules = [...$modules, ...$module[1], ...$constant[1]];
        }
        $this->assertContains('ShopStocktake', $modules);
        foreach (['cz', 'en'] as $lang) {
            $texts = json_decode(file_get_contents("{$admin}/i18n/{$lang}.json"), true)['shop-logs'];
            foreach (array_unique($modules) as $module) {
                $this->assertStringContainsString("'{$module}'", $config);
                $this->assertArrayHasKey('module_' . trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $module))), '_'), $texts, $module);
            }
            foreach (array_unique($events) as $event) {
                $this->assertStringContainsString("'{$event}'", $config);
                $this->assertArrayHasKey("event_{$event}", $texts);
            }
        }
    }
}
