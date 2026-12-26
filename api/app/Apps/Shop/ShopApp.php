<?php
/**
 * @file ShopApp.php
 * @path app/Apps/Shop/ShopApp.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manifest of the e-shop application (catalogue, cart, checkout, orders, customers)
 * - everything the core needs to know about it. Registered in config/apps.php.
 * @dependencies AppManifest; ShopBaseDataSeeder, ShopRetentionSource, ShopAgendaSource, ShopLog,
 *   ShopOrderEmailTemplate, ShopProduct (sitemap).
 */

namespace App\Apps\Shop;

use App\Apps\Shop\Console\CartRemindersCommand;
use App\Apps\Shop\Console\DemoShopDataCommand;
use App\Apps\Shop\Models\ShopWarehouse;
use App\Apps\Shop\Services\ShopDashboardSource;
use App\Apps\Shop\Services\ShopAgendaSource;
use App\Apps\Shop\Services\ShopNotificationSource;
use App\Apps\Shop\Services\ShopRetentionSource;
use App\Apps\Shop\Http\Middleware\CheckShopActive;
use App\Apps\Shop\Http\Middleware\GuardPermanentDeletion;
use App\Apps\Shop\Models\ShopAttribute;
use App\Apps\Shop\Models\ShopAttributeValue;
use App\Apps\Shop\Models\ShopLog;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Support\Apps\AppAvailability;
use App\Support\Apps\AppManifest;
use App\Apps\Shop\Support\PurchasePrices;
use App\Apps\Shop\Support\ShopFeatures;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use App\Apps\Shop\Database\Seeders\ShopBaseDataSeeder;
use App\Apps\Shop\Console\ConvertImagesCommand;
use App\Apps\Shop\Console\InvoicesCommand;
use App\Apps\Shop\Console\LowStockCommand;
use App\Apps\Shop\Console\SyncPaymentsCommand;
use App\Apps\Shop\Console\UnpaidOrdersCommand;
use Illuminate\Console\Scheduling\Schedule;
use App\Support\History\HistoryType;
use App\Support\Legal\LegalDocuments;
use App\Apps\Shop\Models\ShopCategory;
use App\Apps\Shop\Models\ShopCoupon;
use App\Apps\Shop\Models\ShopCustomer;
use App\Apps\Shop\Models\ShopManufacturer;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopOrderItem;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopProductFile;
use App\Apps\Shop\Models\ShopProductImage;
use App\Apps\Shop\Models\ShopProductParameter;
use App\Apps\Shop\Models\ShopProductPrice;
use App\Apps\Shop\Models\ShopProductVariant;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopSupplier;
use App\Apps\Shop\Models\ShopWithdrawal;

final class ShopApp extends AppManifest
{
    /** @description See AppManifest::id(). */
    public function id(): string
    {
        return 'shop';
    }

    /** @description See AppManifest::tabPermission(). */
    public function tabPermission(): string
    {
        return 'view-eshop';
    }

    /** @description See AppManifest::logModel(). */
    public function logModel(): string
    {
        return ShopLog::class;
    }

    /**
     * @description See AppManifest::middlewareAliases(). `shop.active` = the public catalogue and
     *   the checkout answer 503 while the e-shop is in maintenance mode; `shop.permanent` = deleting for good needs its own permission and the password.
     */
    public function middlewareAliases(): array
    {
        return ['shop.active' => CheckShopActive::class, 'shop.permanent' => GuardPermanentDeletion::class];
    }

    /** @description See AppManifest::switchedOffPages() - the parts this e-shop does not use (E-shop → Kind of the e-shop). */
    public function switchedOffPages(): array
    {
        return ShopFeatures::offPages();
    }

    /** @description See AppManifest::commands(). */
    public function commands(): array
    {
        return [UnpaidOrdersCommand::class, SyncPaymentsCommand::class, InvoicesCommand::class, LowStockCommand::class, CartRemindersCommand::class, ConvertImagesCommand::class, DemoShopDataCommand::class];
    }

    /**
     * @description See AppManifest::schedule() - unpaid bank-transfer orders every hour (reminder
     *   and cancellation on time, audit B-04).
     */
    public function schedule(Schedule $schedule): void
    {
        $schedule->command(UnpaidOrdersCommand::class)
            ->hourlyAt(20)
            ->withoutOverlapping()
            ->runInBackground();
        // Online payments the gateway has not reported (a lost message).
        $schedule->command(SyncPaymentsCommand::class)
            ->everyTenMinutes()
            ->withoutOverlapping()
            ->runInBackground();
        // Documents that did not go with an e-mail about the order, or could not be issued at once.
        $schedule->command(InvoicesCommand::class)
            ->everyFiveMinutes()
            ->withoutOverlapping()
            ->runInBackground();
        // Goods that are running out, for the morning; nothing is sent until the shop fills in an address.
        $schedule->command(LowStockCommand::class)
            ->dailyAt('7:00')
            ->withoutOverlapping()
            ->runInBackground();
        // Reminders of unfinished purchases the customers asked for.
        $schedule->command(CartRemindersCommand::class)
            ->everyThirtyMinutes()
            ->withoutOverlapping()
            ->runInBackground();
        // Photos stored before the conversion existed; nothing to do once all are converted.
        $schedule->command(ConvertImagesCommand::class)
            ->dailyAt('3:40')
            ->withoutOverlapping()
            ->runInBackground();
    }

    /** @description See AppManifest::baseDataSeeders(). */
    public function baseDataSeeders(): array
    {
        return [ShopBaseDataSeeder::class];
    }

    /**
     * @description See AppManifest::historyModels() - products (with their variants, prices,
     *   images, parameters and files), orders (with their items), customers, categories, attributes, manufacturers, warehouses, suppliers, coupons, shipping and
     *   payment methods (issue #82).
     * @return array<string, HistoryType>
     */
    public function historyModels(): array
    {
        return [
            'shop_product'         => HistoryType::record(ShopProduct::class, 'shop-products-view'),
            'shop_product_variant' => HistoryType::part(ShopProductVariant::class),
            'shop_product_price'   => HistoryType::part(ShopProductPrice::class, ['cost_price_eur' => PurchasePrices::PERMISSION]),
            'shop_product_image'   => HistoryType::part(ShopProductImage::class),
            'shop_product_parameter' => HistoryType::part(ShopProductParameter::class),
            'shop_product_file'    => HistoryType::part(ShopProductFile::class),
            'shop_order'           => HistoryType::record(ShopOrder::class, 'shop-orders-view'),
            'shop_order_item'      => HistoryType::part(ShopOrderItem::class),
            'shop_customer'        => HistoryType::record(ShopCustomer::class, 'shop-customers-view'),
            'shop_category'        => HistoryType::record(ShopCategory::class, 'shop-categories-view'),
            'shop_attribute'       => HistoryType::record(ShopAttribute::class, 'shop-products-view'),
            'shop_attribute_value' => HistoryType::part(ShopAttributeValue::class),
            'shop_manufacturer'    => HistoryType::record(ShopManufacturer::class, 'shop-products-view'),
            'shop_warehouse'       => HistoryType::record(ShopWarehouse::class, 'shop-stock-view'),
            'shop_supplier'        => HistoryType::record(ShopSupplier::class, 'shop-suppliers-view'),
            'shop_coupon'          => HistoryType::record(ShopCoupon::class, 'shop-coupons-view'),
            'shop_shipping_method' => HistoryType::record(ShopShippingMethod::class, 'shop-shipping-methods-view'),
            'shop_payment_method'  => HistoryType::record(ShopPaymentMethod::class, 'shop-payment-methods-view'),
        ];
    }

    /** @description See AppManifest::retentionSources(). */
    public function retentionSources(): array
    {
        return [ShopRetentionSource::class];
    }

    /** @description See AppManifest::agendaSources(). */
    public function agendaSources(): array
    {
        return [ShopAgendaSource::class];
    }

    /** @description See AppManifest::dashboardSources() - the metrics and the attention of the dashboard. */
    public function dashboardSources(): array
    {
        return [ShopDashboardSource::class];
    }

    /** @description See AppManifest::dashboardPermission(). */
    public function dashboardPermission(): ?string
    {
        return 'shop-view-dashboard';
    }

    /** @description See AppManifest::notificationSources(). */
    public function notificationSources(): array
    {
        return [ShopNotificationSource::class];
    }

    /**
     * @description See AppManifest::notificationModels() - new / changed records of the kinds of
     *   the menu (instant updates).
     */
    public function notificationModels(): array
    {
        return [ShopOrder::class, ShopWithdrawal::class, ShopProduct::class, ShopProductVariant::class];
    }

    /** @description See AppManifest::availabilityModels() - the maintenance switch of the application. */
    public function availabilityModels(): array
    {
        return [ShopSiteSetting::class];
    }

    /** @description See AppManifest::translationPermission(). */
    public function translationPermission(): ?string
    {
        return 'shop-edit-eshop-update';
    }

    /**
     * @description Pictures of the e-shop the admin changes (Texts of the e-shop -> Media). `product.legal_guarantee` = the official
     *   harmonised notice about the legal guarantee (Implementing Regulation (EU) 2025/1960): it must be shown unchanged and in
     *   colour, so it has no default, is stored lossless and the pages never crop it.
     */
    public const MEDIA_SLOTS = [
        'product.legal_guarantee' => ['type' => 'image', 'page' => 'product', 'width' => 1240, 'height' => 1754, 'widths' => [620, 1240, 2480], 'lossless' => true, 'default' => null],
    ];

    /** @description See AppManifest::mediaSlots(). */
    public function mediaSlots(): array
    {
        return self::MEDIA_SLOTS;
    }

    /**
     * @description See AppManifest::mediaPermissions() - the permissions of the Texts of the e-shop.
     */
    public function mediaPermissions(): ?array
    {
        return ['view' => 'shop-edit-eshop-view', 'update' => 'shop-edit-eshop-update'];
    }

    /** @description See AppManifest::languageDeleted() - texts of the e-mails, of the goods, categories and methods. */
    public function languageDeleted(string $code): void
    {
        ShopOrderEmailTemplate::forget(strtolower($code));
        foreach ([ShopProduct::class, ShopProductVariant::class, ShopProductParameter::class, ShopProductFile::class, ShopAttribute::class, ShopAttributeValue::class, ShopCategory::class, ShopShippingMethod::class, ShopPaymentMethod::class] as $model) {
            $model::forgetLanguage(strtolower($code));
        }
    }

    /**
     * @description See AppManifest::hiddenTextKeys() - the copyright line of the footer switched
     *   off on the texts page (ShopSiteSetting.show_footer_copyright) is not counted as missing.
     * @return array<int, string>
     */
    public function hiddenTextKeys(): array
    {
        $settings = ShopSiteSetting::query()->first();

        return $settings && !$settings->show_footer_copyright ? ['footer.copyright_text'] : [];
    }

    /**
     * @description See AppManifest::contentMissing() - the empty texts of the order e-mails
     *   (`order_email` - confirmation, payment reminder, cancellation; the customer would get
     *   Czech in their place).
     */
    public function contentMissing(string $code): array
    {
        $count = count(ShopOrderEmailTemplate::missingIn(ShopSiteSetting::query()->first() ?? new \stdClass(), strtolower($code)));

        return $count > 0 ? ['order_email' => $count] : [];
    }

    /**
     * @description See AppManifest::sitemapPaths() - the catalogue, its categories, every product on sale and the
     *   legal pages of the storefront (routes of erp/src/app/apps/shop/public/shop-public.routes.ts).
     *   The cart and the checkout are no content for search engines.
     * @return array<int, string>
     */
    public function sitemapPaths(): array
    {
        $products = ShopProduct::onSale()->orderBy('id')->get(['id', 'slug'])
            ->map(fn (ShopProduct $product) => '/shop/products/' . rawurlencode((string) ($product->slug ?: $product->id)));

        $categories = ShopCategory::whereIn('id', ShopCategory::shownIds())->whereNotNull('slug')->orderBy('id')->pluck('slug')->map(fn (string $slug) => '/shop/catalog?category=' . rawurlencode($slug));

        $statement = LegalDocuments::versionIdFor('accessibility', null) === null ? [] : ['/shop/accessibility'];

        return array_values(array_merge(['/shop/catalog', '/shop/privacy-policy', '/shop/tos', '/shop/cookies-policy', '/shop/withdrawal'], $statement, $categories->all(), $products->all()));
    }

    /** @description See AppManifest::availability() - the switch of the storefront (shop/settings). */
    public function availability(): AppAvailability
    {
        $settings = ShopSiteSetting::query()->first();

        return new AppAvailability((bool) ($settings->is_shop_active ?? true), $settings?->maintenance_message);
    }

    /**
     * @description See AppManifest::sensitivePermissions() - logs (IP addresses) and records with
     *   personal data of visitors / customers.
     * @return array<int, string>
     */
    public function sensitivePermissions(): array
    {
        return ['shop-view-logs', 'shop-customers-view', 'shop-orders-view'];
    }
}
