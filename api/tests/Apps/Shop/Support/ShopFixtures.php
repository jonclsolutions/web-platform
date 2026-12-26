<?php

/**
 * @file ShopFixtures.php
 * @path api/tests/Apps/Shop/Support/ShopFixtures.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Test helpers of the Shop section: creates the catalogue (categories,
 *   suppliers, products with prices / variants / images), coupons, customers, payment and
 *   shipping methods and orders with items, and asserts on the shop audit log.
 * @dependencies
 * - App\Apps\Shop\Models\*; Illuminate\Http\UploadedFile (fake images / import files).
 */

namespace Tests\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopCategory;
use App\Apps\Shop\Models\ShopCoupon;
use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductImage;
use App\Apps\Shop\Models\ShopProductVariant;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopSupplier;
use App\Apps\Shop\Support\OrderTotals;
use App\Support\I18n\LanguageCatalog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * @description Used by the tests in tests/Apps/Shop (and by integration tests).
 */
trait ShopFixtures
{
    /** @var array<string, float> Default price row: 100 EUR + 21 % VAT, purchase price 60. */
    protected array $defaultPrice = ['vat_rate' => 21, 'price_eur_without_vat' => 100, 'price_eur_with_vat' => 121, 'cost_price_eur' => 60];

    /**
     * @description The e-shop with English shown and German being prepared, in a storage of its own. A new installation has only Czech, so a test
     *   with texts in another language says which languages it needs - never by writing into the storage of the application.
     * @return void
     */
    protected function shopLanguages(): void
    {
        $storage = sys_get_temp_dir() . '/shop-languages-' . bin2hex(random_bytes(6));
        $this->app->useStoragePath($storage);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($storage));
        File::ensureDirectoryExists(dirname(LanguageCatalog::path()));
        File::put(LanguageCatalog::path(), json_encode([
            'languages' => [['code' => 'cz', 'name' => 'Čeština'], ['code' => 'en', 'name' => 'English'], ['code' => 'de', 'name' => 'Deutsch']],
            'modules'   => ['shop' => [['code' => 'cz', 'active' => true], ['code' => 'en', 'active' => true], ['code' => 'de', 'active' => false]]],
        ]));
    }

    /**
     * @description Creates a category.
     * @param array<string, mixed> $attributes Column overrides.
     * @return ShopCategory
     */
    protected function category(array $attributes = []): ShopCategory
    {
        $name = $attributes['name'] ?? 'Category ' . Str::random(5);

        return ShopCategory::create(array_merge(['name' => $name, 'slug' => ShopCategory::uniqueSlug($name), 'is_active' => true], $attributes));
    }

    /**
     * @description Creates a supplier.
     * @param array<string, mixed> $attributes Column overrides.
     * @return ShopSupplier
     */
    protected function supplier(array $attributes = []): ShopSupplier
    {
        return ShopSupplier::create(array_merge(['name' => 'Supplier s.r.o.', 'is_active' => true], $attributes));
    }

    /**
     * @description Creates an active product in a (new) primary category with a price row.
     * @param array<string, mixed> $attributes Column overrides ('category_id' => null = no category).
     * @param array<string, float>|null $price Price row; null = no price.
     * @return ShopProduct
     */
    protected function product(array $attributes = [], ?array $price = []): ShopProduct
    {
        $name = $attributes['name'] ?? 'Product ' . Str::random(6);
        if (!array_key_exists('category_id', $attributes)) {
            $attributes['category_id'] = $this->category()->id;
        }
        $product = ShopProduct::create(array_merge(['name' => $name, 'slug' => Str::slug($name), 'stock_quantity' => 10, 'is_active' => true], $attributes));
        if ($product->category_id) {
            $product->categories()->attach($product->category_id, ['is_primary' => 1, 'sort_order' => 0]);
        }
        if ($price !== null) {
            $product->prices()->create(array_merge($this->defaultPrice, $price));
        }

        return $product->fresh();
    }

    /**
     * @description Creates a variant of the product (re-sums the product stock), optionally priced.
     * @param ShopProduct $product Owner product.
     * @param array<string, mixed> $attributes Column overrides.
     * @param array<string, float>|null $price Variant price row; null = uses the product price.
     * @return ShopProductVariant
     */
    protected function variant(ShopProduct $product, array $attributes = [], ?array $price = null): ShopProductVariant
    {
        $variant = ShopProductVariant::create(array_merge(['product_id' => $product->id, 'variant_name' => 'Black M', 'stock_quantity' => 5], $attributes));
        if ($price !== null) {
            $variant->prices()->create(array_merge($this->defaultPrice, $price, ['product_id' => $product->id]));
        }

        return $variant;
    }

    /**
     * @description Adds a stored image (file on the faked public disk + row) to a product.
     * @param ShopProduct $product Owner product.
     * @param string $fileName File name in products/.
     * @param array<string, mixed> $attributes Column overrides (variant_id, is_primary, …).
     * @return ShopProductImage
     */
    protected function image(ShopProduct $product, string $fileName = 'a.jpg', array $attributes = []): ShopProductImage
    {
        Storage::disk('public')->put('products/' . $fileName, 'img');

        return ShopProductImage::create(array_merge(['product_id' => $product->id, 'image_path' => $fileName, 'alt_text' => 'Alt'], $attributes))->fresh();
    }

    /**
     * @description A fake image upload.
     * @param string $name File name.
     * @return UploadedFile
     */
    protected function imageUpload(string $name = 'photo.jpg'): UploadedFile
    {
        return $this->fakeImage($name);
    }

    /**
     * @description Creates a coupon (10 % off, active, unlimited).
     * @param array<string, mixed> $attributes Column overrides.
     * @return ShopCoupon
     */
    protected function coupon(array $attributes = []): ShopCoupon
    {
        return ShopCoupon::create(array_merge(['code' => 'SAVE10', 'discount_type' => 'percent', 'discount_value' => 10, 'applies_to' => 'all', 'is_active' => true], $attributes));
    }

    /**
     * @description Creates a customer.
     * @param array<string, mixed> $attributes Column overrides.
     * @return ShopCustomer
     */
    protected function customer(array $attributes = []): ShopCustomer
    {
        return ShopCustomer::create(array_merge([
            'email' => 'eva@example.com', 'first_name' => 'Eva', 'last_name' => 'Nova', 'phone' => '777123456', 'is_active' => true,
        ], $attributes));
    }

    /**
     * @description A shop of the tests has its terms and its privacy policy published - nothing can be ordered without them. Called by
     *   the test case for every test with this trait.
     * @return void
     */
    protected function prepareFixtures(): void
    {
        foreach (['tos', 'gdpr'] as $slug) {
            $type = \App\Models\Legal\DocumentType::firstOrCreate(['slug' => $slug], ['title' => $slug]);
            $sections = [['heading' => "Heading {$slug}", 'content' => "Wording of {$slug}"]];
            \App\Models\Legal\DocumentVersion::create(['document_type_id' => $type->id, 'lang' => 'cz', 'version' => 1, 'effective_from' => '2020-01-01', 'published_at' => '2020-01-01 00:00:00',
                'auto_numbering' => true, 'sections' => $sections, 'hash' => \App\Support\Legal\LegalDocuments::hash($sections), 'source_hash' => 'x']);
        }
    }

    /**
     * @description Creates a payment method.
     * @param array<string, mixed> $attributes Column overrides.
     * @return ShopPaymentMethod
     */
    protected function paymentMethod(array $attributes = []): ShopPaymentMethod
    {
        // The settings of the gateway are stored encrypted - a checkout of the tests has no .env.
        if (!config('app.key')) {
            config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        }

        // A bank transfer without an account is not offered to anybody.
        $account = in_array($attributes['code'] ?? '', ShopPaymentMethod::BANK_TRANSFER_CODES, true) ? ['bank_account_number' => '19-2000145399', 'bank_account_code' => '0800'] : [];

        // The card payment has the keys of the gateway - made up, nothing is ever sent there by the tests.
        $keys = ($attributes['code'] ?? '') === ShopPaymentMethod::STRIPE ? ['config' => ['secret_key' => 'sk_test_shop', 'webhook_secret' => 'whsec_shop']] : [];

        return ShopPaymentMethod::create(array_merge($account + $keys + ['code' => 'bank_transfer', 'name' => 'Bank transfer', 'price' => 0, 'provider' => 'manual', 'config' => ['merchant_key' => 'secret-key'], 'is_active' => true], $attributes));
    }

    /**
     * @description Creates a shipping method (5 EUR).
     * @param array<string, mixed> $attributes Column overrides.
     * @return ShopShippingMethod
     */
    protected function shippingMethod(array $attributes = []): ShopShippingMethod
    {
        return ShopShippingMethod::create(array_merge(['code' => 'ppl', 'name' => 'PPL', 'shipping_type' => 'address', 'base_price' => 5, 'is_active' => true], $attributes));
    }

    /**
     * @description Creates an order with items (no stock movement - a stored order as it is).
     * @param ShopCustomer|null $customer Customer (new one when null).
     * @param array<string, mixed> $attributes Column overrides.
     * @param array<int, array{0: ShopProduct, 1: int, 2?: ShopProductVariant|null}> $items [product, quantity, variant?] at 121 EUR.
     * @return ShopOrder
     */
    protected function order(?ShopCustomer $customer = null, array $attributes = [], array $items = []): ShopOrder
    {
        $customer ??= $this->customer(['email' => Str::random(8) . '@example.com']);
        $order = ShopOrder::create(array_merge([
            'customer_id' => $customer->id, 'order_number' => ShopOrder::generateOrderNumber(), 'status' => 'pending', 'payment_status' => 'pending',
            'total_amount' => 121, 'shipping_amount' => 0, 'final_amount' => 121, 'shipping_address' => 'Main 1', 'shipping_city' => 'Praha',
            'shipping_postal_code' => '11000', 'shipping_country' => 'CZ',
        ], $attributes));
        foreach ($items as $item) {
            [$product, $quantity] = $item;
            $variant = $item[2] ?? null;
            ShopOrderItem::create([
                'order_id' => $order->id, 'product_id' => $product->id, 'product_variant_id' => $variant?->id, 'product_name' => $product->name,
                'variant_name' => $variant?->variant_name, 'quantity' => $quantity, 'unit_price' => 121, 'total_price' => 121 * $quantity,
                // A canceled / returned order gave its pieces back.
                'restocked_quantity' => in_array($order->status, ShopOrder::STOCK_RELEASED_STATUSES, true) ? $quantity : 0,
            ]);
        }

        return $order;
    }

    /**
     * @description The total a buyer sees for a checkout body: catalogue prices, coupon and shipping
     *   (create-order compares it with the price of now). Unknown products count as 0.
     * @param array<string, mixed> $body Checkout body (items, shipping_method_id, coupon_code).
     * @return float EUR with VAT.
     */
    protected function shownTotal(array $body): float
    {
        $lines = collect($body['items'] ?? [])->filter(fn ($item) => is_array($item))->map(function (array $item) {
            $price = ShopProductVariant::find($item['product_variant_id'] ?? 0)?->prices ?? ShopProduct::find($item['product_id'] ?? 0)?->prices;

            return ['total' => (int) ($item['quantity'] ?? 0) * (float) ($price?->price_eur_with_vat ?? 0), 'vat_rate' => $price?->vat_rate];
        });
        // Read without model events - a test may simulate a parallel use of the coupon by them.
        $coupon = \Illuminate\Support\Facades\DB::table('shop_coupons')->where('code', $body['coupon_code'] ?? '')->first();
        $discount = OrderTotals::discount((float) $lines->sum('total'), $coupon?->discount_type, $coupon?->discount_value);

        return OrderTotals::of($lines, $discount, (float) (ShopShippingMethod::find($body['shipping_method_id'] ?? 0)?->base_price ?? 0))['final_amount'];
    }

    /**
     * @description Whether a shop_logs row with the given event type exists.
     * @param string $eventType Event type, e.g. 'create'.
     * @param string|null $descriptionContains Optional fragment of the description.
     * @return void
     */
    protected function assertShopLog(string $eventType, ?string $descriptionContains = null): void
    {
        $query = ShopLog::where('event_type', $eventType);
        if ($descriptionContains !== null) {
            $query->where('description', 'like', '%' . $descriptionContains . '%');
        }
        $this->assertTrue($query->exists(), "shop_logs entry '{$eventType}'" . ($descriptionContains ? " containing '{$descriptionContains}'" : '') . ' not found.');
    }

    /**
     * @description A request that cannot be taken back (delete for good, empty the trash, erase personal data) after the password of the
     *   signed-in account (GuardPermanentDeletion).
     * @param string $uri Address.
     * @param array<string, mixed> $data Body.
     * @param string $method Method.
     * @return \Illuminate\Testing\TestResponse
     */
    protected function permanently(string $uri, array $data = [], string $method = 'DELETE'): \Illuminate\Testing\TestResponse
    {
        $this->confirmPassword(\App\Apps\Shop\Http\Middleware\GuardPermanentDeletion::scope(strtok($uri, '?')));

        return $this->json($method, $uri, $data);
    }
}
