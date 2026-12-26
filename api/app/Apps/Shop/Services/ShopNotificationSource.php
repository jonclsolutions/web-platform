<?php
/**
 * @file ShopNotificationSource.php
 * @path app/Apps/Shop/Services/ShopNotificationSource.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Notifications of the e-shop: new orders and active products at / below their stock
 * warning level that changed after the last look (a sale or a stock edit that left them low) -
 * unread, red; goods for sale without a manufacturer (shop_safety_missing, attention); variants without a price in a shown currency (shop_variant_price_missing, attention); online payments that cannot be settled (shop_payments_to_settle, attention); sent orders nobody has paid (shop_orders_sent_unpaid, attention); goods a supplier did not deliver by the expected day (shop_purchases_late, attention); complaints whose legal period ends (shop_complaints_due, attention); goods on sale without a translation (shop_products_untranslated, attention); texts, page titles and texts of the order e-mails (shop_order_email_missing, Czech
 * always) missing in the active languages of the e-shop (attention, orange - for the admins who may
 * edit them), each with `preparing`: the same in the switched off languages (grey dot).
 * Registered in ShopApp::notificationSources().
 * @note A product that stays low and does not change is not counted again - it is unread once.
 * @dependencies ShopOrder, ShopProduct, ShopSiteSetting, ShopOrderEmailTemplate, MissingTranslations,
 *   MissingPageTitles, TranslationController, NotificationContext
 */

namespace App\Apps\Shop\Services;

use App\Apps\Shop\Models\ShopComplaint;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Models\ShopPayment;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopPurchaseOrder;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Models\ShopWithdrawal;
use App\Apps\Shop\Support\OrderDocuments;
use App\Apps\Shop\Support\ShopLanguage;
use App\Apps\Shop\Support\InvoiceSettings;
use App\Apps\Shop\Support\ShopOrderEmailTemplate;
use App\Apps\Shop\Support\Currencies;
use App\Http\Controllers\Api\TranslationController;
use App\Services\Notifications\NotificationContext;
use App\Services\Notifications\NotificationSource;
use App\Support\I18n\MissingTranslations;
use App\Support\I18n\MissingPageTitles;

final class ShopNotificationSource implements NotificationSource
{
    /** @description See NotificationSource::kinds(). */
    public function kinds(NotificationContext $context): array
    {
        $kinds = [];
        if ($context->can('shop-orders-view')) {
            $kinds[] = $context->created('shop_orders', '/admin/shop/orders', ShopOrder::query());
            $kinds[] = $context->attention('shop_payments_to_settle', '/admin/shop/orders?preset=payments_to_settle', ShopPayment::toSettle()->distinct()->count('order_id'));
            // Accepted orders nobody has paid, sent orders without the money, and differences after a change of a paid order.
            $kinds[] = $context->attention('shop_orders_held_unpaid', '/admin/shop/orders?preset=held_unpaid', ShopOrder::heldUnpaid()->count());
            $kinds[] = $context->attention('shop_orders_sent_unpaid', '/admin/shop/orders?preset=sent_unpaid', ShopOrder::sentUnpaid()->count());
            $kinds[] = $context->attention('shop_orders_to_settle', '/admin/shop/orders?preset=to_settle', ShopOrder::toSettle()->count());
            $kinds[] = $context->created('shop_withdrawals', '/admin/shop/withdrawals', ShopWithdrawal::query());
            $kinds[] = $context->attention('shop_withdrawals_due', '/admin/shop/withdrawals?preset=due', ShopWithdrawal::due()->count());
            $kinds[] = $context->attention('shop_complaints_due', '/admin/shop/complaints?preset=due', ShopComplaint::due()->count());
        }
        if ($context->can('shop-products-view')) {
            $kinds[] = $context->created('shop_low_stock', '/admin/shop/products', ShopProduct::where('is_active', true)->lowStock(), 'updated_at');
            $kinds[] = $context->attention('shop_stock_stranded', '/admin/shop/products?preset=stranded_stock', ShopProduct::strandedStock()->count());
            $kinds[] = $context->attention('shop_safety_missing', '/admin/shop/products?preset=without_safety_data', ShopProduct::withoutSafetyData()->count());
            $kinds[] = $context->attention('shop_variant_price_missing', '/admin/shop/products?preset=variant_price_missing', ShopProduct::onSale()->variantPriceMissing(Currencies::shown())->count());
        }

        if ($context->can('shop-purchases-view')) {
            $kinds[] = $context->attention('shop_purchases_late', '/admin/shop/purchase-orders?preset=late', ShopPurchaseOrder::late()->count());
        }

        $inactive = TranslationController::inactiveLanguageCodes('shop');
        if ($context->can('shop-products-update')) {
            $byLanguage = fn (array $languages) => array_filter(collect($languages)->mapWithKeys(fn (string $lang) => [$lang => ShopProduct::onSale()->untranslated([$lang])->count()])->all());
            $kinds[] = $context->attention('shop_products_untranslated', '/admin/shop/products?preset=untranslated', ShopProduct::onSale()->untranslated(ShopLanguage::shownOthers())->count(),
                $byLanguage(ShopLanguage::shownOthers()), $byLanguage($inactive));
        }
        if ($context->can('shop-edit-eshop-update')) {
            $missing = MissingTranslations::byLanguage('shop');
            $kinds[] = $context->attention('shop_texts_missing', '/admin/shop/edit-eshop', array_sum($missing), $missing,
                MissingTranslations::byLanguage('shop', $inactive));
            $titles = MissingPageTitles::byLanguage('shop');
            $kinds[] = $context->attention('shop_page_titles_missing', '/admin/shop/edit-eshop', array_sum($titles), $titles,
                MissingPageTitles::byLanguage('shop', $inactive));
        }
        // Nobody can order without the published terms and privacy policy.
        if ($context->can('shop-orders-view')) {
            $kinds[] = $context->attention('shop_orders_blocked', '/admin/core/edit-legal', OrderDocuments::arePublished() ? 0 : 1);
        }
        // Invoices are switched on, but nothing can be issued: the shop would find out only from the customers.
        if ($context->can('shop-invoices-view')) {
            $kinds[] = $context->attention('shop_invoices_blocked', '/admin/shop/invoices', InvoiceSettings::current()->isBlocked() ? 1 : 0);
        }
        if ($context->can('shop-orders-update')) {
            $settings = ShopSiteSetting::first();
            $email = ShopOrderEmailTemplate::countsByLanguage($settings, array_merge(['cz'], TranslationController::activeLanguageCodes('shop')));
            $kinds[] = $context->attention('shop_order_email_missing', '/admin/shop/orders', array_sum($email), $email,
                ShopOrderEmailTemplate::countsByLanguage($settings, $inactive));
        }

        return $kinds;
    }
}
