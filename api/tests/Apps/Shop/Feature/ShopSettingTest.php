<?php

/**
 * @file ShopSettingTest.php
 * @path api/tests/Apps/Shop/Feature/ShopSettingTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the e-shop maintenance mode (ShopSiteSettingController +
 *   CheckShopActive middleware + public status): admin read / switch with password
 *   confirmation, public status / message, storefront and checkout closed while off.
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/settings, /api/shop/public/{status,settings}, shop.active middleware.
 */
class ShopSettingTest extends TestCase
{
    use ShopFixtures;

    /**
     * @description Signs in an account that may switch the shop maintenance mode.
     * @return User
     */
    private function admin(): User
    {
        return $this->signIn($this->userWith(['shop-set-maintenance-mode']));
    }

    /**
     * @description The settings need shop-set-maintenance-mode; on first use the row is created active.
     * @input Account without permission: GET; admin: GET with an empty table, GET again.
     * @output 403; 200 {is_shop_active: true}; still one row.
     */
    public function test_show_creates_default_settings(): void
    {
        $this->signIn($this->user());
        $this->getJson('/api/shop/settings')->assertStatus(403);

        $this->admin();
        $this->getJson('/api/shop/settings')->assertOk()->assertJsonPath('data.is_shop_active', true);
        $this->getJson('/api/shop/settings')->assertOk();
        $this->assertSame(1, ShopSiteSetting::count());
    }

    /**
     * @description Switching needs the own password; a wrong one is refused and logged; the
     *   right one switches, drops the cached status and logs the change; a message-only change
     *   is not logged as a status change.
     * @input PUT wrong password; PUT {} ; PUT off + message; PUT on; PUT message only.
     * @output 403 + log; 422; 200 data.is_shop_active false, cache gone, log DISABLED; ENABLED;
     *   message saved, still 2 status logs.
     */
    public function test_update(): void
    {
        $this->admin();
        Cache::put('site_setting_active_shop', 'cached', 300);

        $this->putJson('/api/shop/settings', ['confirm_password' => 'wrong', 'is_shop_active' => false])
            ->assertStatus(403)->assertJson(['message' => 'Invalid confirmation password.']);
        $this->assertShopLog('unauthorized_maintenance_toggle_attempt');
        $this->putJson('/api/shop/settings', [])->assertStatus(422)->assertJsonValidationErrors(['confirm_password']);

        $this->putJson('/api/shop/settings', ['confirm_password' => $this->defaultPassword, 'is_shop_active' => false, 'maintenance_message' => 'Inventory'])
            ->assertOk()->assertJsonPath('data.is_shop_active', false)->assertJsonPath('data.maintenance_message', 'Inventory');
        $this->assertFalse(Cache::has('site_setting_active_shop'));
        $this->assertShopLog('maintenance_status_changed', 'DISABLED (Maintenance)');

        $this->putJson('/api/shop/settings', ['confirm_password' => $this->defaultPassword, 'is_shop_active' => true])->assertOk();
        $this->assertShopLog('maintenance_status_changed', 'ENABLED (Operational)');
        $this->putJson('/api/shop/settings', ['confirm_password' => $this->defaultPassword, 'maintenance_message' => 'Hi'])
            ->assertOk()->assertJsonPath('data.maintenance_message', 'Hi');
        $this->assertSame(2, ShopLog::where('event_type', 'maintenance_status_changed')->count());
        $this->assertSame(1, ShopSiteSetting::count());
    }

    /**
     * @description Public status and settings: active by default without a row, then the saved
     *   values; the status carries the maintenance text only while the shop is off (null = the
     *   page shows its translated text).
     * @input No row: GET status / settings; row inactive with message: GET both; active again.
     * @output {is_shop_active true, maintenance_message null} / {true, null}; {false, 'Inventory'}
     *   both; active: the status has no text.
     */
    public function test_public_status_and_settings(): void
    {
        $this->getJson('/api/shop/public/status')->assertExactJson(['data' => ['is_shop_active' => true, 'maintenance_message' => null, 'show_footer_copyright' => true, 'accessibility_statement' => false]]);
        $this->getJson('/api/shop/public/settings')->assertExactJson(['data' => ['is_shop_active' => true, 'maintenance_message' => null, 'currencies' => ['EUR'], 'max_per_item' => null, 'vat_payer' => true, 'coupons' => true, 'favorites' => false, 'cart_reminders' => false, 'invoices_by_email' => false]]);

        $settings = ShopSiteSetting::create(['is_shop_active' => false, 'maintenance_message' => 'Inventory']);

        $this->getJson('/api/shop/public/status')->assertExactJson(['data' => ['is_shop_active' => false, 'maintenance_message' => 'Inventory', 'show_footer_copyright' => true, 'accessibility_statement' => false]]);
        $this->getJson('/api/shop/public/settings')->assertExactJson(['data' => ['is_shop_active' => false, 'maintenance_message' => 'Inventory', 'currencies' => ['EUR'], 'max_per_item' => null, 'vat_payer' => true, 'coupons' => true, 'favorites' => false, 'cart_reminders' => false, 'invoices_by_email' => false]]);

        $settings->update(['is_shop_active' => true]);
        $this->getJson('/api/shop/public/status')->assertJsonPath('data.maintenance_message', null);
    }

    /**
     * @description The migration clears the default maintenance texts saved so far (seed, first
     *   read, the switch of the admin) so the page shows its translated text; a text of the admin
     *   stays; down() changes nothing.
     * @input rows with the seed text, the admin default and 'Back at 6'; up(); down().
     * @output null, null, 'Back at 6'; the same after down().
     */
    public function test_default_maintenance_texts_are_cleared(): void
    {
        $texts = ['Omlouváme se, na systému momentálně probíhá údržba. Zkuste to prosím později.', 'Omlouváme se, probíhá údržba. Zkuste to prosím později.', 'Back at 6'];
        foreach ($texts as $text) {
            ShopSiteSetting::create(['is_shop_active' => false, 'maintenance_message' => $text]);
        }
        $migration = require app_path('Apps/Shop/Database/Migrations/2026_11_30_000003_shop_maintenance_default_text.php');
        $migration->up();
        $this->assertSame([null, null, 'Back at 6'], ShopSiteSetting::query()->orderBy('id')->pluck('maintenance_message')->all());
        $migration->down();
        $this->assertSame([null, null, 'Back at 6'], ShopSiteSetting::query()->orderBy('id')->pluck('maintenance_message')->all());
    }

    /**
     * @description While the shop is off, the storefront and checkout answer 503 with the
     *   maintenance message (default text without one); status stays reachable.
     * @input No row (created active by the middleware); row switched off with / without message.
     * @output 200 products; 503 'Inventory' on products and checkout; 503 default text; status 200.
     */
    public function test_storefront_closed_during_maintenance(): void
    {
        $this->getJson('/api/shop/public/products')->assertOk();
        $this->assertTrue(ShopSiteSetting::findOrFail(1)->is_shop_active);

        ShopSiteSetting::whereKey(1)->update(['is_shop_active' => false, 'maintenance_message' => 'Inventory']);
        Cache::forget('site_setting_active_shop');

        $this->getJson('/api/shop/public/products')->assertStatus(503)->assertExactJson(['message' => 'Inventory']);
        $this->postJson('/api/shop/checkout/create-order', [])->assertStatus(503);
        $this->getJson('/api/shop/public/status')->assertOk();

        ShopSiteSetting::whereKey(1)->update(['maintenance_message' => null]);
        Cache::forget('site_setting_active_shop');
        $this->getJson('/api/shop/public/categories')->assertStatus(503)
            ->assertJsonPath('message', 'We apologize, but order acceptance and e-shop operations are currently suspended..');
    }

    /**
     * @description The copyright line of the e-shop footer is switched on the texts page: read
     *   with shop-edit-eshop-view, switched with shop-edit-eshop-update (no password); the public
     *   status follows; a non-boolean is refused.
     * @input viewer: GET / PUT; editor: PUT false; GET status; PUT 'x'.
     * @output viewer 200 true / 403; editor 200 false, status show_footer_copyright false; 422.
     */
    public function test_footer_copyright_option(): void
    {
        $this->signIn($this->userWith(['shop-edit-eshop-view']));
        $this->getJson('/api/shop/settings/footer')->assertOk()->assertExactJson(['data' => ['show_footer_copyright' => true]]);
        $this->putJson('/api/shop/settings/footer', ['show_footer_copyright' => false])->assertStatus(403);

        $this->signIn($this->userWith(['shop-edit-eshop-view', 'shop-edit-eshop-update']));
        $this->putJson('/api/shop/settings/footer', ['show_footer_copyright' => false])->assertOk()->assertJsonPath('data.show_footer_copyright', false);
        $this->getJson('/api/shop/public/status')->assertJsonPath('data.show_footer_copyright', false);
        $this->putJson('/api/shop/settings/footer', ['show_footer_copyright' => 'x'])->assertStatus(422);
    }

    /**
     * @description Wrong passwords share the lock of every own-password check (PasswordGuard,
     *   audit 2026-11-30 A-01): after 5 of them even the right password is refused for 15 minutes
     *   and the e-shop keeps its state.
     * @input 5× PUT with a wrong password; PUT with the right one switching off.
     * @output 403 ×5; 429 PASSWORD_ATTEMPTS_EXCEEDED; state unchanged.
     */
    public function test_wrong_passwords_lock_the_switch(): void
    {
        $this->admin();
        foreach (range(1, 5) as $i) {
            $this->putJson('/api/shop/settings', ['confirm_password' => "wrong{$i}", 'is_shop_active' => false])->assertStatus(403);
        }
        $this->putJson('/api/shop/settings', ['confirm_password' => $this->defaultPassword, 'is_shop_active' => false])
            ->assertStatus(429)->assertJsonPath('error_code', 'PASSWORD_ATTEMPTS_EXCEEDED');
        $this->assertNotSame(false, ShopSiteSetting::first()?->is_shop_active);
    }
}
