<?php

/**
 * @file DeliveryPaymentMethodTest.php
 * @path api/tests/Apps/Shop/Feature/DeliveryPaymentMethodTest.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Feature tests of the shipping methods (ShopShippingMethodController: CRUD,
 *   protected system methods, trash) and the payment methods (ShopPaymentMethodController:
 *   list / detail / edit only, code and provider never changed).
 * @dependencies
 * - Tests\TestCase, Tests\Apps\Shop\Support\ShopFixtures.
 */

namespace Tests\Apps\Shop\Feature;

use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Apps\Shop\Support\ShopFixtures;
use Tests\TestCase;

/**
 * @description /api/shop/shipping_methods and /api/shop/payment_methods.
 */
class DeliveryPaymentMethodTest extends TestCase
{
    use ShopFixtures;

    /** @var string[] All shipping method permissions. */
    private const SHIPPING = ['shop-shipping-methods-view', 'shop-shipping-methods-create', 'shop-shipping-methods-update', 'shop-shipping-methods-delete', 'shop-delete-permanently'];

    /**
     * @description A valid shipping method body.
     * @param array<string, mixed> $overrides Field overrides.
     * @return array<string, mixed>
     */
    private function shipping(array $overrides = []): array
    {
        return array_merge(['code' => 'dpd', 'name' => 'DPD', 'shipping_type' => 'address', 'base_price' => 4.5, 'countries' => ['CZ', 'SK']], $overrides);
    }

    /**
     * @description Shipping list: permission, sort order, search, flag filters, trash, export.
     * @input PPL (sort 2), Packeta pickup point with COD (sort 1), DPD trashed.
     * @output [Packeta, PPL]; search / filters; trash ['dpd']; total 2.
     */
    public function test_shipping_index(): void
    {
        $this->signIn($this->user());
        $this->getJson('/api/shop/shipping_methods')->assertStatus(403);

        $this->signIn($this->userWith(['shop-shipping-methods-view']));
        $ppl = $this->shippingMethod(['sort_order' => 2]);
        $packeta = $this->shippingMethod(['code' => 'packeta', 'name' => 'Packeta', 'shipping_type' => 'pickup_point', 'requires_pickup_point' => true, 'allows_cod' => true, 'sort_order' => 1]);
        $this->shippingMethod(['code' => 'dpd', 'name' => 'DPD'])->delete();

        $ids = fn (string $q) => array_column($this->getJson("/api/shop/shipping_methods?{$q}")->json('data'), 'id');
        $this->assertSame([$packeta->id, $ppl->id], $ids(''));
        $this->assertSame([$ppl->id], $ids('search=PPL'));
        $this->assertSame([$packeta->id], $ids('shipping_type=pickup_point'));
        $this->assertSame([$packeta->id], $ids('requires_pickup_point=1'));
        $this->assertSame([$packeta->id], $ids('allows_cod=1'));
        $this->assertSame([$ppl->id], $ids('is_active=1&allows_cod=0'));
        $this->assertSame(['dpd'], array_column($this->getJson('/api/shop/shipping_methods?only_trashed=1')->json('data'), 'code'));
        $this->getJson('/api/shop/shipping_methods?per_page=1')->assertJson(['meta' => ['total' => 2, 'last_page' => 2]]);
        $this->getJson('/api/shop/shipping_methods?no_pagination=1')->assertOk()->assertJsonCount(2, 'data');
    }

    /**
     * @description Shipping create (COD price / free threshold default 0, active by default,
     *   delivery countries required - only the known ones, U-02), detail, edit (the code of a
     *   system method stays), validation, 404s, database errors.
     * @input POST valid; POST same code; GET; PUT; the pickup in a store without countries; system 'local_pickup' PUT {code 'x'}; /999; failures.
     * @output 201 cod_price 0, active; 422; 200; 200; 201, 200, 422 when it becomes a delivery; code still local_pickup; 404; 500 / 500.
     */
    public function test_shipping_store_show_update(): void
    {
        $this->signIn($this->userWith(self::SHIPPING));

        $id = $this->postJson('/api/shop/shipping_methods', $this->shipping())->assertCreated()
            ->assertJsonPath('data.cod_price', '0.00')->assertJsonPath('data.free_shipping_threshold', '0.00')->assertJsonPath('data.is_active', true)->json('data.id');
        $this->assertShopLog('create', 'Created shipping method: DPD');
        $this->postJson('/api/shop/shipping_methods', $this->shipping())->assertStatus(422)->assertJsonValidationErrors(['code']);
        $this->postJson('/api/shop/shipping_methods', [])->assertStatus(422)->assertJsonValidationErrors(['code', 'name', 'shipping_type', 'base_price', 'countries']);
        $this->postJson('/api/shop/shipping_methods', $this->shipping(['code' => 'xx', 'countries' => ['CZ', 'US']]))->assertStatus(422)->assertJsonValidationErrors(['countries.1']);
        $this->getJson("/api/shop/shipping_methods/{$id}")->assertJsonPath('data.countries', ['CZ', 'SK']);

        $this->getJson("/api/shop/shipping_methods/{$id}")->assertOk()->assertJsonPath('data.code', 'dpd');
        $this->getJson('/api/shop/shipping_methods/999')->assertStatus(404);
        $this->putJson("/api/shop/shipping_methods/{$id}", $this->shipping(['base_price' => 6, 'is_active' => false]))->assertOk()->assertJsonPath('data.base_price', '6.00')->assertJsonPath('data.is_active', false);
        $this->assertShopLog('update', 'Updated shipping method: DPD');

        // The pickup in a store goes to no country: it is saved without them, and kept ones are dropped.
        $store = $this->shipping(['code' => 'store', 'name' => 'Pickup in the store', 'shipping_type' => 'store']);
        $storeId = $this->postJson('/api/shop/shipping_methods', $store)->assertCreated()->assertJsonPath('data.countries', [])->json('data.id');
        $this->putJson("/api/shop/shipping_methods/{$storeId}", ['countries' => [], 'is_active' => false] + $store)->assertOk()->assertJsonPath('data.is_active', false);
        $this->putJson("/api/shop/shipping_methods/{$storeId}", ['countries' => [], 'shipping_type' => 'address'] + $store)->assertStatus(422)->assertJsonValidationErrors(['countries']);

        $system = $this->shippingMethod(['code' => 'local_pickup', 'name' => 'Pickup']);
        $this->putJson("/api/shop/shipping_methods/{$system->id}", $this->shipping(['code' => 'renamed', 'name' => 'Own pickup']))
            ->assertOk()->assertJsonPath('data.code', 'local_pickup')->assertJsonPath('data.name', 'Own pickup');
        $this->putJson('/api/shop/shipping_methods/999', $this->shipping(['code' => 'x1']))->assertStatus(404);

        $this->failOn('shop_shipping_methods', 'UPDATE');
        $this->putJson("/api/shop/shipping_methods/{$id}", $this->shipping())->assertStatus(500)->assertJson(['message' => 'Update failed.']);
        $this->failOn('shop_shipping_methods', 'INSERT');
        $this->postJson('/api/shop/shipping_methods', $this->shipping(['code' => 'new']))->assertStatus(500)->assertJson(['message' => 'Error creating shipping method.']);
    }

    /**
     * @description System methods (local pickup / nearest carrier) cannot be deleted; others
     *   soft / permanently; restore; empty trash; 404s.
     * @input closest_carrier, A, B, C; the actions in sequence.
     * @output 403; 204s; restored; trash emptied (log Count: 1); 404; failing DELETE 500.
     */
    public function test_shipping_delete_restore_and_trash(): void
    {
        $this->signIn($this->userWith(self::SHIPPING));
        $system = $this->shippingMethod(['code' => 'closest_carrier', 'name' => 'Nearest']);
        [$a, $b, $c] = [$this->shippingMethod(['code' => 'a']), $this->shippingMethod(['code' => 'b']), $this->shippingMethod(['code' => 'c'])];

        $this->deleteJson("/api/shop/shipping_methods/{$system->id}")->assertStatus(403)->assertJsonPath('message', fn ($m) => str_contains($m, 'cannot be deleted'));
        $this->deleteJson("/api/shop/shipping_methods/{$a->id}")->assertNoContent();
        $this->assertSoftDeleted($a);
        $this->permanently("/api/shop/shipping_methods/{$b->id}?force_delete=1")->assertNoContent();
        $this->assertNull(ShopShippingMethod::withTrashed()->find($b->id));
        $this->deleteJson('/api/shop/shipping_methods/999')->assertStatus(404);
        $this->postJson("/api/shop/shipping_methods/{$a->id}/restore")->assertOk()->assertJsonPath('data.deleted_at', null);
        $this->assertShopLog('restore', "Restored shipping method ID: {$a->id}");
        $this->postJson('/api/shop/shipping_methods/999/restore')->assertStatus(404);

        $c->delete();
        $this->permanently('/api/shop/shipping_methods/force-delete-all')->assertNoContent();
        $this->assertSame(0, ShopShippingMethod::onlyTrashed()->count());
        $this->assertShopLog('force_delete_all', 'Count: 1');

        $a->delete();
        $this->failOn('shop_shipping_methods', 'DELETE');
        $this->permanently('/api/shop/shipping_methods/force-delete-all')->assertStatus(500)->assertJson(['message' => 'Emptying trash failed.']);
    }

    /**
     * @description Payment methods: list (sort order, search, filters, trash, export), detail,
     *   edit without changing code / provider, validation, 404s, database error; no create /
     *   delete routes.
     * @input bank_transfer (sort 1), card via 'stripe' external (sort 0), cod trashed.
     * @output [card, bank]; filters; PUT keeps code / provider; 422; 404; 500; POST / DELETE 405.
     */
    public function test_payment_methods(): void
    {
        $this->signIn($this->user());
        $this->getJson('/api/shop/payment_methods')->assertStatus(403);

        $this->signIn($this->userWith(['shop-payment-methods-view', 'shop-payment-methods-update']));
        $bank = $this->paymentMethod(['sort_order' => 1]);
        $card = $this->paymentMethod(['code' => 'card', 'name' => 'Card', 'provider' => 'stripe', 'is_external' => true, 'sort_order' => 0]);
        $this->paymentMethod(['code' => 'cod', 'name' => 'COD'])->delete();

        $ids = fn (string $q) => array_column($this->getJson("/api/shop/payment_methods?{$q}")->json('data'), 'id');
        $this->assertSame([$card->id, $bank->id], $ids(''));
        $this->assertSame([$card->id], $ids('search=strip'));
        $this->assertSame([$card->id], $ids('provider=stripe'));
        $this->assertSame([$bank->id], $ids('is_external=0&is_active=1'));
        $this->assertSame(['cod'], array_column($this->getJson('/api/shop/payment_methods?only_trashed=1')->json('data'), 'code'));
        $this->getJson('/api/shop/payment_methods?no_pagination=1')->assertOk()->assertJsonCount(2, 'data');

        $this->getJson("/api/shop/payment_methods/{$bank->id}")->assertOk()->assertJsonPath('data.config_set', true)->assertJsonMissingPath('data.config');
        $this->getJson('/api/shop/payment_methods/999')->assertStatus(404);
        $this->putJson("/api/shop/payment_methods/{$bank->id}", [
            'name' => 'Transfer', 'price' => 0, 'variable_symbol_type' => 'none', 'code' => 'hacked', 'provider' => 'evil', 'config' => ['iban' => 'CZ1'], 'stripe_secret_key' => 'sk_test_other',
        ])->assertOk()->assertJsonPath('data.name', 'Transfer')->assertJsonPath('data.code', 'bank_transfer')->assertJsonPath('data.provider', 'manual')->assertJsonMissingPath('data.config');
        // The settings of a gateway are written only as its keys, and only for the card payment.
        $this->assertSame(['merchant_key' => 'secret-key'], $bank->fresh()->config);
        $this->assertShopLog('update', 'Updated payment method: Transfer');
        $this->putJson("/api/shop/payment_methods/{$bank->id}", ['name' => 'X'])->assertStatus(422)->assertJsonValidationErrors(['price', 'variable_symbol_type']);
        $this->putJson('/api/shop/payment_methods/999', ['name' => 'X', 'price' => 0, 'variable_symbol_type' => 'none'])->assertStatus(404);
        $this->postJson('/api/shop/payment_methods', ['name' => 'New'])->assertStatus(405);
        $this->deleteJson("/api/shop/payment_methods/{$bank->id}")->assertStatus(405);

        $this->failOn('shop_payment_methods', 'UPDATE');
        $this->putJson("/api/shop/payment_methods/{$bank->id}", ['name' => 'Y', 'price' => 0, 'variable_symbol_type' => 'none'])->assertStatus(500)->assertJson(['message' => 'Update failed.']);
    }

    /**
     * @description SECURITY (shop audit 2026-12-24, S-01, S-02): the secret keys of a gateway are
     *   nowhere readable - encrypted in the table, not in the answers, not in the shop log and not
     *   in the history of the record; both only note that the settings changed. A save without the
     *   settings keeps them.
     * @input Keys sk_live_123 and whsec_abc of the card payment; PUT without them; PUT with empty ones.
     * @output The model has both keys all the time; raw column, answers, shop_logs and core_record_history without them; the log row masks them;
     *   the history has config hidden; the answer says that they are set, the mode and the address for the messages.
     */
    public function test_gateway_keys_are_never_readable(): void
    {
        Http::fake(['api.stripe.com/*' => Http::response(['data' => []])]);
        $this->signIn($this->userWith(['shop-payment-methods-view', 'shop-payment-methods-update']));
        $method = $this->paymentMethod(['code' => 'stripe_card', 'config' => ['secret_key' => null], 'is_active' => false]);
        $this->getJson("/api/shop/payment_methods/{$method->id}")->assertJsonPath('data.config_set', false)->assertJsonPath('data.gateway.mode', null);
        $put = fn (array $data) => $this->putJson("/api/shop/payment_methods/{$method->id}", ['name' => 'Card', 'price' => 0, 'variable_symbol_type' => 'none'] + $data)->assertOk();

        $answers = $put(['stripe_secret_key' => ' sk_live_123 ', 'stripe_webhook_secret' => 'whsec_abc', 'is_active' => true])
            ->assertJsonPath('data.config_set', true)->assertJsonPath('data.is_active', true)->assertJsonPath('data.gateway.mode', 'live')
            ->assertJsonPath('data.gateway.secret_key_set', true)->assertJsonPath('data.gateway.webhook_secret_set', true)
            ->assertJsonPath('data.gateway.webhook_url', url('/api/shop/webhooks/stripe'))->getContent();
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer sk_live_123') && !str_contains($request->url(), 'sk_live'));
        $changes = collect(ShopLog::latest('id')->first()->context_data);
        $this->assertSame(['[masked]', '[masked]'], $changes['changes'][0]['changes']['config']);

        $answers .= $put([])->getContent() . $put(['stripe_secret_key' => '', 'stripe_webhook_secret' => null])->getContent() . $this->getJson('/api/shop/payment_methods')->getContent();
        $this->assertSame(['secret_key' => 'sk_live_123', 'webhook_secret' => 'whsec_abc'], $method->fresh()->config);

        $stored = json_encode([DB::table('shop_payment_methods')->get(), DB::table('shop_logs')->get(), DB::table('core_record_history')->get()]);
        foreach (['sk_live_123', 'whsec_abc'] as $secret) {
            $this->assertStringNotContainsString($secret, $answers);
            $this->assertStringNotContainsString($secret, $stored);
        }
        $this->assertStringContainsString('config', json_encode(DB::table('core_record_history')->get()));
        $this->assertStringNotContainsString('gateway', $this->getJson('/api/shop/public/payment-methods')->assertOk()->getContent());
    }

    /**
     * @description Wrong keys are refused before they are saved; a payment nobody could use is not switched on.
     * @input A publishable key, a webhook secret of another shape; a key the gateway refuses, a gateway that does not answer; the card
     *   without the keys and with one of them; Apple Pay and PayPal switched on.
     * @output 422 with the code of each; nothing saved.
     */
    public function test_wrong_gateway_keys(): void
    {
        $this->signIn($this->userWith(['shop-payment-methods-update']));
        $method = $this->paymentMethod(['code' => 'stripe_card', 'config' => null, 'is_active' => false]);
        $put = fn (array $data, $id = null) => $this->putJson('/api/shop/payment_methods/' . ($id ?? $method->id), ['name' => 'Card', 'price' => 0, 'variable_symbol_type' => 'none'] + $data)->assertStatus(422);

        Http::fake(['api.stripe.com/*' => Http::sequence()->push(['error' => ['type' => 'invalid_request_error']], 401)->push('down', 503)->push('down', 503)->whenEmpty(Http::response(['data' => []]))]);
        $put(['stripe_secret_key' => 'pk_test_1'])->assertJsonPath('error_code', 'SHOP_STRIPE_KEY_FORM');
        $put(['stripe_webhook_secret' => 'we_1'])->assertJsonPath('error_code', 'SHOP_STRIPE_KEY_FORM');
        $put(['stripe_secret_key' => 'sk_test_1'])->assertJsonPath('error_code', 'SHOP_STRIPE_KEY_REFUSED');
        $put(['stripe_secret_key' => 'sk_test_1'])->assertJsonPath('error_code', 'SHOP_STRIPE_UNREACHABLE');
        $put(['is_active' => true])->assertJsonPath('error_code', 'SHOP_STRIPE_KEYS_MISSING');
        $put(['is_active' => true, 'stripe_secret_key' => 'rk_test_1'])->assertJsonPath('error_code', 'SHOP_STRIPE_KEYS_MISSING');
        $this->assertNull($method->fresh()->config);
        foreach (['apple_pay', 'paypal'] as $code) {
            $put(['is_active' => true], $this->paymentMethod(['code' => $code, 'is_active' => false])->id)->assertJsonPath('error_code', 'SHOP_PAYMENT_UNSUPPORTED');
        }
    }

    /**
     * @description The migration encrypts the settings stored so far and gives them back on rollback.
     * @input Raw settings {"key":"abc"}, '{}' and a value already encrypted; up() twice, down().
     * @output Readable by the model, not in the raw column; null; unchanged; JSON again.
     */
    public function test_migration_encrypts_stored_settings(): void
    {
        [$a, $b, $c] = [$this->paymentMethod(['code' => 'a']), $this->paymentMethod(['code' => 'b']), $this->paymentMethod(['code' => 'c', 'config' => ['x' => 1]])];
        $raw = fn ($method) => DB::table('shop_payment_methods')->where('id', $method->id)->value('config');
        DB::table('shop_payment_methods')->where('id', $a->id)->update(['config' => '{"key":"abc"}']);
        DB::table('shop_payment_methods')->where('id', $b->id)->update(['config' => '{}']);
        $encrypted = $raw($c);

        $migration = require base_path('app/Apps/Shop/Database/Migrations/2026_12_24_000001_encrypt_shop_payment_config.php');
        $migration->up();
        $migration->up();
        $this->assertStringNotContainsString('abc', $raw($a));
        $this->assertSame([['key' => 'abc'], null, ['x' => 1]], [$a->fresh()->config, $b->fresh()->config, $c->fresh()->config]);
        $this->assertSame($encrypted, $raw($c));

        $migration->down();
        $this->assertSame(['{"key":"abc"}', '{}', '{"x":1}'], [$raw($a), $raw($b), $raw($c)]);
    }

    /**
     * @description IBAN and SWIFT / BIC of a bank transfer (customers send money there): saved without
     *   spaces in upper case, a wrong check digit or code is refused; empty values clear them.
     * @input PUT "cz65 0800 0000 1920 0014 5399" / "gibaczpx"; IBAN with the last digit changed; "CZ65"; SWIFT "GIBA"; empty.
     * @output CZ6508000000192000145399 / GIBACZPX; 422 ×3; null / null.
     */
    public function test_iban_and_swift(): void
    {
        $this->signIn($this->userWith(['shop-payment-methods-update']));
        $method = $this->paymentMethod();
        $put = fn (array $data) => $this->putJson("/api/shop/payment_methods/{$method->id}", ['name' => 'SEPA', 'price' => 0, 'variable_symbol_type' => 'none'] + $data);

        $put(['bank_iban' => 'cz65 0800 0000 1920 0014 5399', 'bank_swift_bic' => 'gibaczpx'])->assertOk()
            ->assertJsonPath('data.bank_iban', 'CZ6508000000192000145399')->assertJsonPath('data.bank_swift_bic', 'GIBACZPX');
        foreach (['CZ6508000000192000145398', 'CZ65', '<b>'] as $wrong) {
            $put(['bank_iban' => $wrong])->assertStatus(422)->assertJsonValidationErrors(['bank_iban']);
        }
        $put(['bank_swift_bic' => 'GIBA'])->assertStatus(422)->assertJsonValidationErrors(['bank_swift_bic']);
        $put(['bank_iban' => ' ', 'bank_swift_bic' => ''])->assertOk()->assertJsonPath('data.bank_iban', null)->assertJsonPath('data.bank_swift_bic', null);
    }

    /**
     * @description A shipping method takes only what makes sense: a known type, a https address of the tracking, days from - to.
     * @input An unknown type; http and javascript addresses; 9-1 days; days without the first one; a right one.
     * @output 422 with the field; 201 ×2.
     */
    public function test_shipping_method_refuses_nonsense(): void
    {
        $this->signIn($this->userWith(['shop-shipping-methods-create']));
        foreach (['shipping_type' => ['shipping_type' => 'balloon'], 'tracking_url' => ['tracking_url' => 'javascript:alert(1)'], 'delivery_days_max' => ['delivery_days_min' => 9, 'delivery_days_max' => 1]] as $field => $data) {
            $this->postJson('/api/shop/shipping_methods', $this->shipping($data))->assertStatus(422)->assertJsonValidationErrors([$field]);
        }
        $this->postJson('/api/shop/shipping_methods', $this->shipping(['tracking_url' => 'http://dpd.cz/{T}']))->assertStatus(422)->assertJsonValidationErrors(['tracking_url']);
        $this->postJson('/api/shop/shipping_methods', $this->shipping(['code' => 'a1', 'delivery_days_max' => 3]))->assertCreated();
        $this->postJson('/api/shop/shipping_methods', $this->shipping(['code' => 'a2', 'delivery_days_min' => 1, 'delivery_days_max' => 1, 'tracking_url' => 'https://dpd.cz/{T}']))->assertCreated();
    }
}
