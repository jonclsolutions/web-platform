<?php

/**
 * @file routes.php
 * @path app/Apps/Shop/routes.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description API endpoints of the e-shop application: the public catalogue (shop/public), the
 *   checkout (shop/checkout) and the administration (shop/..., signed-in users with permissions).
 *   Loaded by routes/api.php inside the `api` prefix (AppManifest::routesFile()), so every path
 *   here is below /api.
 * @dependencies
 * - App\Apps\Shop\Http\Controllers\*; core PageTitleController (browser titles of the e-shop
 *   pages); middleware `shop.active` and `shop.permanent` (ShopApp::middlewareAliases()), core `public.form`
 *   (checkout), `auth:sanctum`, `permission`; named rate limiter `public-form`.
 */

use App\Apps\Shop\Http\Controllers\ShopWarehouseController;
use App\Apps\Shop\Http\Middleware\LimitToWarehouses;
use App\Http\Controllers\Api\Legal\PageTitleController;
use App\Apps\Shop\Http\Controllers\ShopAttributeController;
use App\Apps\Shop\Http\Controllers\ShopDashboardController;
use App\Apps\Shop\Http\Controllers\ShopCategoryController;
use App\Apps\Shop\Http\Controllers\ShopCheckoutController;
use App\Apps\Shop\Http\Controllers\ShopComplaintController;
use App\Apps\Shop\Http\Controllers\ShopCouponController;
use App\Apps\Shop\Http\Controllers\ShopCustomerController;
use App\Apps\Shop\Http\Controllers\ShopLogController;
use App\Apps\Shop\Http\Controllers\ShopOrderController;
use App\Apps\Shop\Http\Controllers\ShopPaymentMethodController;
use App\Apps\Shop\Http\Controllers\ShopProductController;
use App\Apps\Shop\Http\Controllers\ShopProductTransferController;
use App\Apps\Shop\Http\Controllers\ShopPublicController;
use App\Apps\Shop\Http\Controllers\ShopPublicOrderController;
use App\Apps\Shop\Http\Controllers\ShopPurchaseOrderController;
use App\Apps\Shop\Http\Controllers\ShopProductExtraController;
use App\Apps\Shop\Http\Controllers\ShopReportController;
use App\Apps\Shop\Http\Controllers\ShopCartReminderController;
use App\Apps\Shop\Http\Controllers\ShopReviewController;
use App\Apps\Shop\Http\Controllers\ShopShippingMethodController;
use App\Apps\Shop\Http\Controllers\ShopSiteSettingController;
use App\Apps\Shop\Http\Controllers\ShopStockController;
use App\Apps\Shop\Http\Controllers\ShopStocktakeController;
use App\Apps\Shop\Http\Controllers\ShopStripeWebhookController;
use App\Apps\Shop\Http\Controllers\ShopInvoiceController;
use App\Apps\Shop\Http\Controllers\ShopManufacturerController;
use App\Apps\Shop\Http\Controllers\ShopSupplierController;
use App\Apps\Shop\Http\Controllers\ShopWithdrawalController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| PUBLIC E-SHOP ROUTES
|--------------------------------------------------------------------------
*/
Route::prefix('shop/public')->group(function () {

    // The shared per-IP bucket of the public reads (statuses, languages, legal documents).
    Route::get('status', [ShopPublicController::class, 'getStatus'])->middleware('throttle:600,1,public-read');
    Route::get('settings', [ShopSiteSettingController::class, 'publicShow'])->middleware('throttle:600,1,public-read');

    // Withdrawal from the contract - also while the e-shop is in maintenance (no `shop.active`): the
    // consumer may use it for the whole period. Captcha, honeypot and quota like the other forms.
    Route::post('withdrawals', [ShopWithdrawalController::class, 'store'])
        ->middleware(['throttle:public-form', 'public.form:shop_withdrawal,email']);

    // Reminder of an unfinished purchase: the wish of the customer, its confirmation from the mailbox, taking it back, the cart of the link.
    Route::post('cart-reminders', [ShopCartReminderController::class, 'store'])->middleware('throttle:20,10,shop-cart-reminder');
    Route::post('cart-reminders/confirm', [ShopCartReminderController::class, 'confirm'])->middleware('throttle:30,1,shop-cart-reminder-link');
    Route::post('cart-reminders/forget', [ShopCartReminderController::class, 'forget'])->middleware('throttle:30,1,shop-cart-reminder-link');
    Route::post('cart-reminders/cart', [ShopCartReminderController::class, 'cart'])->middleware('throttle:30,1,shop-cart-reminder-link');

    // An order for its buyer by the key of the link - also in maintenance, the goods are already ordered.
    Route::post('orders/{number}', [ShopPublicOrderController::class, 'show'])->where('number', '[A-Za-z0-9-]{1,50}')
        ->middleware('throttle:30,1,shop-order-page');
    // Opens the payment page of the gateway for the same order.
    Route::post('orders/{number}/pay', [ShopPublicOrderController::class, 'pay'])->where('number', '[A-Za-z0-9-]{1,50}')
        ->middleware('throttle:10,1,shop-order-pay');
    // A document of the order as a PDF.
    Route::post('orders/{number}/invoices/{invoice}', [ShopPublicOrderController::class, 'invoice'])->where('number', '[A-Za-z0-9-]{1,50}')->whereNumber('invoice')
        ->middleware('throttle:20,1,shop-order-invoice');
    // The buyer reviews the goods he has received.
    Route::post('orders/{number}/review', [ShopPublicOrderController::class, 'review'])->where('number', '[A-Za-z0-9-]{1,50}')
        ->middleware('throttle:20,1,shop-order-review');
    // The buyer cancels an order that is not being prepared yet, or chooses another payment of an unpaid one.
    Route::post('orders/{number}/cancel', [ShopPublicOrderController::class, 'cancel'])->where('number', '[A-Za-z0-9-]{1,50}')
        ->middleware('throttle:10,1,shop-order-change');
    Route::post('orders/{number}/payment-method', [ShopPublicOrderController::class, 'changePayment'])->where('number', '[A-Za-z0-9-]{1,50}')
        ->middleware('throttle:10,1,shop-order-change');

    // The catalogue: a page of the shop asks for several lists at once (products, categories,
    // methods) and every filter or page asks again - per IP, a flood stops before the database.
    Route::middleware(['shop.active', 'throttle:120,1,public-shop-content'])->group(function () {
        Route::get('products', [ShopProductController::class, 'publicIndex']);
        Route::get('products/{slugOrId}', [ShopProductController::class, 'publicShow']);
        Route::get('products/{id}/files/{file}', [ShopProductExtraController::class, 'publicFile'])->whereNumber(['id', 'file']);
        Route::get('products/{id}/reviews', [ShopReviewController::class, 'publicIndex'])->whereNumber('id');
        Route::get('products/{id}/check-stock', [ShopPublicController::class, 'checkStock'])
            ->middleware('throttle:15,1,shop-check-stock');
        Route::get('categories', [ShopCategoryController::class, 'publicIndex']);
        Route::get('attributes', [ShopProductController::class, 'publicAttributes']);
        Route::get('shipping-methods', [ShopPublicController::class, 'getShippingMethods']);
        Route::get('payment-methods', [ShopPublicController::class, 'getPaymentMethods']);
    });
});

/*
|--------------------------------------------------------------------------
| PAYMENT GATEWAY
|--------------------------------------------------------------------------
*/
// Messages of Stripe: no session and no user, every one is checked by its signature. Works in maintenance as well.
Route::post('shop/webhooks/stripe', ShopStripeWebhookController::class)->middleware('throttle:600,1,shop-stripe-webhook');

/*
|--------------------------------------------------------------------------
| CHECKOUT
|--------------------------------------------------------------------------
*/
Route::prefix('shop/checkout')->middleware('shop.active')->group(function () {
    // Price of the cart for the page (nothing is stored) - asked again on every change of the choice.
    Route::post('quote', [ShopCheckoutController::class, 'quote'])->middleware('throttle:90,1,shop-checkout-quote');
    // A public form like the others (PublicFormGuard): per-IP limit `public-form`, honeypot,
    // captcha and the quota of the e-mail the order confirmation is sent to.
    Route::post('create-order', [ShopCheckoutController::class, 'createOrder'])
        ->middleware(['throttle:public-form', 'public.form:shop_checkout,email']);
    Route::post('simulate-payment', [ShopCheckoutController::class, 'simulatePayment'])
        ->middleware('throttle:10,1,shop-checkout-payment');
});

/*
|--------------------------------------------------------------------------
| ADMINISTRATION (signed-in users; every route checks its permission)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'throttle:300,1', 'shop.permanent'])->group(function () {
    Route::prefix('shop')->group(function () {

        // Browser titles of the e-shop pages (shop/edit-eshop).
        Route::get('/page-titles', [PageTitleController::class, 'index'])
            ->defaults('area', 'shop')
            ->middleware('permission:shop-edit-eshop-view');
        Route::put('/page-titles', [PageTitleController::class, 'update'])
            ->defaults('area', 'shop')
            ->middleware('permission:shop-edit-eshop-update');

        Route::prefix('settings')->group(function () {
            Route::get('/', [ShopSiteSettingController::class, 'show'])
                ->middleware('permission:shop-set-maintenance-mode');
            Route::put('/', [ShopSiteSettingController::class, 'update'])
                ->middleware('permission:shop-set-maintenance-mode');
            // Confirmation e-mail of an order (E-shop orders → Edit confirmation e-mail).
            Route::get('/order-email-template', [ShopSiteSettingController::class, 'showOrderEmailTemplate'])
                ->middleware('permission:shop-orders-update');
            Route::put('/order-email-template', [ShopSiteSettingController::class, 'updateOrderEmailTemplate'])
                ->middleware('permission:shop-orders-update');
            // Footer of the public e-shop (copyright line shown) - the texts page (shop/edit-eshop).
            Route::get('/footer', [ShopSiteSettingController::class, 'showFooter'])
                ->middleware('permission:shop-edit-eshop-view');
            Route::put('/footer', [ShopSiteSettingController::class, 'updateFooter'])
                ->middleware('permission:shop-edit-eshop-update');
            // Settings of the sale (E-shop → Sale settings): currencies.
            Route::get('/sales', [ShopSiteSettingController::class, 'showSales'])
                ->middleware('permission:shop-sales-settings-view');
            Route::put('/sales', [ShopSiteSettingController::class, 'updateSales'])
                ->middleware('permission:shop-sales-settings-update');
            // Kind of the e-shop (E-shop → Kind of the e-shop): parts it uses, VAT payer or not.
            Route::get('/kind', [ShopSiteSettingController::class, 'showKind'])
                ->middleware('permission:shop-sales-settings-view');
            Route::put('/kind', [ShopSiteSettingController::class, 'updateKind'])
                ->middleware('permission:shop-sales-settings-update');
            // Shown currencies for the price fields of the forms.
            Route::get('/currencies', [ShopSiteSettingController::class, 'currencies'])
                ->middleware('permission:view-eshop');
            // Deadlines of the unpaid bank-transfer orders (E-shop orders → Unpaid orders).
            Route::get('/unpaid-orders', [ShopSiteSettingController::class, 'showUnpaidOrders'])
                ->middleware('permission:shop-orders-update');
            Route::put('/unpaid-orders', [ShopSiteSettingController::class, 'updateUnpaidOrders'])
                ->middleware('permission:shop-orders-update');
        });

        // Withdrawals from the contract (E-shop → Withdrawals) - part of the work with orders.
        Route::prefix('withdrawals')->group(function () {
            Route::get('/', [ShopWithdrawalController::class, 'index'])->middleware('permission:shop-orders-view');
            Route::get('/{id}', [ShopWithdrawalController::class, 'show'])->middleware('permission:shop-orders-view');
            Route::put('/{id}', [ShopWithdrawalController::class, 'update'])->middleware('permission:shop-orders-update');
        });

        // Complaints about the goods (E-shop → Complaints).
        Route::prefix('complaints')->group(function () {
            Route::get('/', [ShopComplaintController::class, 'index'])->middleware('permission:shop-orders-view');
            Route::get('/order', [ShopComplaintController::class, 'order'])->middleware('permission:shop-orders-update');
            Route::post('/', [ShopComplaintController::class, 'store'])->middleware('permission:shop-orders-update');
            Route::get('/{id}', [ShopComplaintController::class, 'show'])->whereNumber('id')->middleware('permission:shop-orders-view');
            Route::put('/{id}', [ShopComplaintController::class, 'update'])->whereNumber('id')->middleware('permission:shop-orders-update');
            Route::post('/{id}/resolve', [ShopComplaintController::class, 'resolve'])->whereNumber('id')->middleware('permission:shop-orders-update');
        });

        // Orders at the suppliers (E-shop → Purchase orders); goods go to the stock with the permission for the stock.
        Route::prefix('purchase-orders')->middleware(['app.page:shop,purchase-orders', LimitToWarehouses::class . ':purchase'])->group(function () {
            Route::get('/', [ShopPurchaseOrderController::class, 'index'])->middleware('permission:shop-purchases-view');
            Route::get('/suppliers', [ShopPurchaseOrderController::class, 'suppliers'])->middleware('permission:shop-purchases-update');
            Route::get('/goods', [ShopPurchaseOrderController::class, 'goods'])->middleware('permission:shop-purchases-update');
            Route::post('/', [ShopPurchaseOrderController::class, 'store'])->middleware('permission:shop-purchases-update');
            Route::get('/{id}', [ShopPurchaseOrderController::class, 'show'])->whereNumber('id')->middleware('permission:shop-purchases-view');
            Route::put('/{id}', [ShopPurchaseOrderController::class, 'update'])->whereNumber('id')->middleware('permission:shop-purchases-update');
            Route::delete('/{id}', [ShopPurchaseOrderController::class, 'destroy'])->whereNumber('id')->middleware('permission:shop-purchases-update');
            Route::post('/{id}/receive', [ShopPurchaseOrderController::class, 'receive'])->whereNumber('id')->middleware(['permission:shop-purchases-view', 'permission:shop-stock-update']);
            Route::post('/{id}/close', [ShopPurchaseOrderController::class, 'close'])->whereNumber('id')->middleware('permission:shop-purchases-update');
        });

        // Stock-taking (E-shop → Stock-taking).
        Route::prefix('stocktakes')->middleware(['app.page:shop,stocktakes', LimitToWarehouses::class . ':stocktake'])->group(function () {
            Route::get('/', [ShopStocktakeController::class, 'index'])->middleware('permission:shop-stock-view');
            Route::post('/', [ShopStocktakeController::class, 'store'])->middleware('permission:shop-stock-update');
            Route::get('/{id}', [ShopStocktakeController::class, 'show'])->whereNumber('id')->middleware('permission:shop-stock-view');
            Route::put('/{id}/items/{item}', [ShopStocktakeController::class, 'count'])->whereNumber(['id', 'item'])->middleware('permission:shop-stock-update');
            Route::post('/{id}/close', [ShopStocktakeController::class, 'close'])->whereNumber('id')->middleware('permission:shop-stock-update');
            Route::post('/{id}/cancel', [ShopStocktakeController::class, 'cancel'])->whereNumber('id')->middleware('permission:shop-stock-update');
        });

        // Stock (E-shop → Stock, Stock movements): overview, book of movements, receipts and corrections.
        Route::prefix('stock')->middleware('app.page:shop,stock')->group(function () {
            Route::get('/', [ShopStockController::class, 'index'])->middleware('permission:shop-stock-view');
            Route::get('/item', [ShopStockController::class, 'item'])->middleware('permission:shop-stock-view');
            Route::get('/movements', [ShopStockController::class, 'movements'])->middleware('permission:shop-stock-view');
            Route::post('/movements', [ShopStockController::class, 'store'])->middleware('permission:shop-stock-update');
            Route::post('/transfers', [ShopStockController::class, 'transfer'])->middleware(['app.page:shop,warehouses', 'permission:shop-stock-update|shop-stock-transfers']);
        });

        // Warehouses and stores (E-shop → Warehouses and stores).
        Route::prefix('warehouses')->middleware('app.page:shop,warehouses')->group(function () {
            Route::delete('/force-delete-all', [ShopWarehouseController::class, 'forceDeleteAllTrashed'])->middleware('permission:shop-warehouses-update');
            Route::get('/', [ShopWarehouseController::class, 'index'])->middleware('permission:shop-stock-view|shop-orders-view|shop-purchases-view');
            Route::get('/users', [ShopWarehouseController::class, 'users'])->middleware('permission:shop-warehouses-update');
            Route::post('/', [ShopWarehouseController::class, 'store'])->middleware('permission:shop-warehouses-update');
            Route::get('/{id}', [ShopWarehouseController::class, 'show'])->whereNumber('id')->middleware('permission:shop-stock-view');
            Route::match(['put', 'patch'], '/{id}', [ShopWarehouseController::class, 'update'])->whereNumber('id')->middleware('permission:shop-warehouses-update');
            Route::delete('/{id}', [ShopWarehouseController::class, 'destroy'])->whereNumber('id')->middleware('permission:shop-warehouses-update');
            Route::post('/{id}/restore', [ShopWarehouseController::class, 'restore'])->whereNumber('id')->middleware('permission:shop-warehouses-update');
        });

        // Reviews of the goods
        Route::prefix('reviews')->middleware('app.page:shop,reviews')->group(function () {
            Route::get('/', [ShopReviewController::class, 'index'])->middleware('permission:shop-reviews-view');
            Route::get('/{id}', [ShopReviewController::class, 'show'])->whereNumber('id')->middleware('permission:shop-reviews-view');
            Route::delete('/{id}', [ShopReviewController::class, 'destroy'])->whereNumber('id')->middleware('permission:shop-reviews-delete');
        });

        // Overviews of the goods
        Route::prefix('reports')->middleware(['app.page:shop,reports', 'permission:shop-view-reports', 'throttle:60,1,shop-reports'])->group(function () {
            Route::get('/best', [ShopReportController::class, 'best']);
            Route::get('/idle', [ShopReportController::class, 'idle']);
            Route::get('/value', [ShopReportController::class, 'value'])->middleware('permission:shop-costs-view');
        });

        // Products
        Route::prefix('products')->group(function () {
            // Before /{id}: the goods in a table.
            Route::middleware('app.page:shop,transfers')->group(function () {
                Route::get('/export', [ShopProductTransferController::class, 'export'])->middleware(['permission:shop-products-view', 'throttle:10,1,shop-products-export']);
                Route::post('/import', [ShopProductTransferController::class, 'check'])->middleware(['permission:shop-products-update', 'throttle:20,1,shop-products-import']);
                Route::post('/import/commit', [ShopProductTransferController::class, 'commit'])->middleware(['permission:shop-products-update', 'throttle:10,1,shop-products-import-commit']);
            });
            Route::patch('/{id}/category',     [ShopProductController::class, 'updateCategory'])
                ->middleware('permission:shop-products-update');
            Route::get('/{id}',                [ShopProductController::class, 'show'])
                ->middleware('permission:shop-products-view');
            Route::post('/{id}/copy',          [ShopProductController::class, 'copy'])
                ->middleware('permission:shop-products-create');
            Route::post('/{id}/restore',       [ShopProductController::class, 'restore'])
                ->middleware('permission:shop-products-delete');
            Route::post('/{id}/variants/{variantId}/restore', [ShopProductController::class, 'restoreVariant'])
                ->middleware('permission:shop-products-update');
            Route::delete('/force-delete-all', [ShopProductController::class, 'forceDeleteAllTrashed'])
                ->middleware('permission:shop-products-delete');
        });
        // Related goods, parameters and files
        Route::get('products/{id}/extras', [ShopProductExtraController::class, 'show'])->whereNumber('id')->middleware('permission:shop-products-view');
        Route::put('products/{id}/extras', [ShopProductExtraController::class, 'update'])->whereNumber('id')->middleware('permission:shop-products-update');
        Route::get('products/{id}/files/{file}', [ShopProductExtraController::class, 'file'])->whereNumber(['id', 'file'])->middleware('permission:shop-products-view');
        Route::get('products',        [ShopProductController::class, 'index'])
            ->middleware('permission:shop-products-view');
        Route::post('products',       [ShopProductController::class, 'store'])
            ->middleware('permission:shop-products-create');
        Route::put('products/{id}',   [ShopProductController::class, 'update'])
            ->middleware('permission:shop-products-update');
        Route::patch('products/{id}', [ShopProductController::class, 'update'])
            ->middleware('permission:shop-products-update');
        Route::delete('products/{id}', [ShopProductController::class, 'destroy'])
            ->middleware('permission:shop-products-delete');

        // Customers
        Route::prefix('customers')->group(function () {
            // No bulk delete / import for this resource yet.
            Route::get('/{id}',                [ShopCustomerController::class, 'show'])
                ->middleware('permission:shop-customers-view');
            Route::post('/{id}/restore',       [ShopCustomerController::class, 'restore'])
                ->middleware('permission:shop-customers-delete');
            // Data of the customer for his request (GDPR) - both kinds of data are in it.
            Route::post('/{id}/export-data',   [ShopCustomerController::class, 'exportData'])
                ->middleware(['permission:shop-customers-view', 'permission:shop-orders-view', 'throttle:20,1,shop-customer-export']);
            // One person with more records: the similar ones, and merging one of them into this customer.
            Route::get('/{id}/merge-candidates', [ShopCustomerController::class, 'mergeCandidates'])->whereNumber('id')
                ->middleware('permission:shop-customers-update');
            Route::post('/{id}/merge', [ShopCustomerController::class, 'merge'])->whereNumber('id')
                ->middleware('permission:shop-customers-update');
            // GDPR erasure that keeps the orders (open finding #22) - same permission as delete.
            Route::post('/{id}/anonymize',     [ShopCustomerController::class, 'anonymize'])
                ->middleware('permission:shop-customers-delete');
            Route::delete('/force-delete-all', [ShopCustomerController::class, 'forceDeleteAllTrashed'])
                ->middleware('permission:shop-customers-delete');
        });
        Route::get('customers',        [ShopCustomerController::class, 'index'])
            ->middleware('permission:shop-customers-view');
        Route::post('customers',       [ShopCustomerController::class, 'store'])
            ->middleware('permission:shop-customers-create');
        Route::put('customers/{id}',   [ShopCustomerController::class, 'update'])
            ->middleware('permission:shop-customers-update');
        Route::patch('customers/{id}', [ShopCustomerController::class, 'update'])
            ->middleware('permission:shop-customers-update');
        Route::delete('customers/{id}', [ShopCustomerController::class, 'destroy'])
            ->middleware('permission:shop-customers-delete');

        // The latest orders of the dashboard (only the columns it shows)
        Route::get('dashboard/recent-orders', [ShopDashboardController::class, 'recentOrders'])
            ->middleware(['permission:shop-orders-view', 'throttle:60,1,shop-dashboard-orders']);

        // Invoices (E-shop → Invoices); an issued document cannot be changed or deleted.
        Route::prefix('invoices')->middleware('app.page:shop,invoices')->group(function () {
            Route::get('/', [ShopInvoiceController::class, 'index'])->middleware('permission:shop-invoices-view');
            Route::get('/settings', [ShopInvoiceController::class, 'settings'])->middleware('permission:shop-invoices-view');
            Route::put('/settings', [ShopInvoiceController::class, 'updateSettings'])->middleware('permission:shop-invoices-update');
            Route::get('/sample', [ShopInvoiceController::class, 'sample'])->middleware(['permission:shop-invoices-view', 'throttle:30,1,shop-invoice-pdf']);
            Route::get('/export', [ShopInvoiceController::class, 'export'])->middleware(['permission:shop-invoices-view', 'throttle:10,1,shop-invoice-export']);
            Route::get('/{id}', [ShopInvoiceController::class, 'show'])->whereNumber('id')->middleware('permission:shop-invoices-view');
            Route::get('/{id}/pdf', [ShopInvoiceController::class, 'pdf'])->whereNumber('id')->middleware(['permission:shop-invoices-view', 'throttle:60,1,shop-invoice-pdf']);
            Route::post('/{id}/send', [ShopInvoiceController::class, 'send'])->whereNumber('id')->middleware(['permission:shop-invoices-update', 'throttle:30,1,shop-invoice-send']);
        });

        // Orders
        Route::prefix('orders')->middleware(LimitToWarehouses::class . ':order')->group(function () {
            // Issues the missing document of an order.
            Route::post('/{id}/invoices',      [ShopInvoiceController::class, 'issue'])->whereNumber('id')
                ->middleware(['app.page:shop,invoices', 'permission:shop-invoices-update']);
            // No bulk delete for this resource yet.
            // Price of the edited order for the form (nothing is stored).
            Route::post('/quote',              [ShopOrderController::class, 'quote'])
                ->middleware('permission:shop-orders-view');
            // Methods and coupons the form of an order offers.
            Route::get('/form-options',        [ShopOrderController::class, 'formOptions'])
                ->middleware('permission:shop-orders-view');
            // Goods for a line of an order, found by name or code.
            Route::get('/goods',               [ShopOrderController::class, 'goods'])
                ->middleware('permission:shop-orders-view');
            // Goods of the chosen orders for the picking list and the packing slips.
            Route::post('/packing',            [ShopOrderController::class, 'packing'])
                ->middleware('permission:shop-orders-view');
            // One step for more orders at once.
            Route::post('/advance',            [ShopOrderController::class, 'advanceMany'])
                ->middleware('permission:shop-orders-update');
            Route::get('/{id}',                [ShopOrderController::class, 'show'])
                ->middleware('permission:shop-orders-view');
            Route::post('/{id}/restore',       [ShopOrderController::class, 'restore'])
                ->middleware('permission:shop-orders-delete');
            Route::post('/{id}/advance',       [ShopOrderController::class, 'advance'])
                ->middleware('permission:shop-orders-update');
            // Goods sent from another warehouse than the proposed one.
            Route::post('/{id}/sources',       [ShopOrderController::class, 'changeSource'])->whereNumber('id')
                ->middleware(['app.page:shop,warehouses', 'permission:shop-orders-update']);
            // Parcels of an order sent in more parts.
            Route::put('/{id}/shipments/{shipment}', [ShopOrderController::class, 'updateShipment'])->whereNumber(['id', 'shipment'])
                ->middleware('permission:shop-orders-update');
            Route::delete('/{id}/shipments/{shipment}', [ShopOrderController::class, 'destroyShipment'])->whereNumber(['id', 'shipment'])
                ->middleware('permission:shop-orders-update');
            // Money of an online payment back to the card of the buyer.
            Route::post('/{id}/payments/{payment}/refund', [ShopOrderController::class, 'refundPayment'])
                ->middleware(['permission:shop-payments-refund', 'throttle:20,1,shop-refund']);
            Route::post('/{id}/return',        [ShopOrderController::class, 'receiveReturn'])
                ->middleware('permission:shop-orders-update');
            Route::delete('/force-delete-all', [ShopOrderController::class, 'forceDeleteAllTrashed'])
                ->middleware('permission:shop-orders-delete');
        });
        Route::get('orders',        [ShopOrderController::class, 'index'])
            ->middleware('permission:shop-orders-view');
        Route::post('orders',       [ShopOrderController::class, 'store'])
            ->middleware('permission:shop-orders-create');
        Route::put('orders/{id}',   [ShopOrderController::class, 'update'])
            ->middleware(['permission:shop-orders-update', LimitToWarehouses::class . ':order']);
        Route::patch('orders/{id}', [ShopOrderController::class, 'update'])
            ->middleware(['permission:shop-orders-update', LimitToWarehouses::class . ':order']);
        Route::delete('orders/{id}', [ShopOrderController::class, 'destroy'])
            ->middleware(['permission:shop-orders-delete', LimitToWarehouses::class . ':order']);

        // Manufacturers - part of the data of the products, so the permissions of the products
        Route::prefix('manufacturers')->middleware('app.page:shop,manufacturers')->group(function () {
            Route::delete('/force-delete-all', [ShopManufacturerController::class, 'forceDeleteAllTrashed'])
                ->middleware('permission:shop-products-delete');
            Route::get('/', [ShopManufacturerController::class, 'index'])
                ->middleware('permission:shop-products-view');
            Route::post('/', [ShopManufacturerController::class, 'store'])
                ->middleware('permission:shop-products-create');
            Route::get('/{id}', [ShopManufacturerController::class, 'show'])->whereNumber('id')
                ->middleware('permission:shop-products-view');
            Route::match(['put', 'patch'], '/{id}', [ShopManufacturerController::class, 'update'])->whereNumber('id')
                ->middleware('permission:shop-products-update');
            Route::delete('/{id}', [ShopManufacturerController::class, 'destroy'])->whereNumber('id')
                ->middleware('permission:shop-products-delete');
            Route::post('/{id}/restore', [ShopManufacturerController::class, 'restore'])->whereNumber('id')
                ->middleware('permission:shop-products-delete');
        });

        // Attributes of the variants - part of the data of the products, so the permissions of the products
        Route::prefix('attributes')->middleware('app.page:shop,attributes')->group(function () {
            Route::get('/', [ShopAttributeController::class, 'index'])
                ->middleware('permission:shop-products-view');
            Route::post('/', [ShopAttributeController::class, 'store'])
                ->middleware('permission:shop-products-create');
            Route::get('/{id}', [ShopAttributeController::class, 'show'])->whereNumber('id')
                ->middleware('permission:shop-products-view');
            Route::put('/{id}', [ShopAttributeController::class, 'update'])->whereNumber('id')
                ->middleware('permission:shop-products-update');
            Route::delete('/{id}', [ShopAttributeController::class, 'destroy'])->whereNumber('id')
                ->middleware('permission:shop-products-delete');
        });

        // Suppliers
        Route::prefix('suppliers')->middleware('app.page:shop,suppliers')->group(function () {
            Route::post('/bulk-delete', [ShopSupplierController::class, 'bulkDestroy'])
                ->middleware('permission:shop-suppliers-delete');
            Route::get('/import/template', [ShopSupplierController::class, 'importTemplate'])
                ->middleware('permission:shop-suppliers-create');
            Route::post('/import/validate', [ShopSupplierController::class, 'importValidate'])
                ->middleware(['throttle:30,1,import-suppliers-validate', 'permission:shop-suppliers-create']);
            Route::post('/import/commit', [ShopSupplierController::class, 'importCommit'])
                ->middleware(['throttle:30,1,import-suppliers-commit', 'permission:shop-suppliers-create']);
            Route::get('/{id}',                [ShopSupplierController::class, 'show'])
                ->middleware('permission:shop-suppliers-view');
            Route::post('/{id}/restore',       [ShopSupplierController::class, 'restore'])
                ->middleware('permission:shop-suppliers-delete');
            Route::delete('/force-delete-all', [ShopSupplierController::class, 'forceDeleteAllTrashed'])
                ->middleware('permission:shop-suppliers-delete');
        });
        Route::get('suppliers',        [ShopSupplierController::class, 'index'])
            ->middleware(['permission:shop-suppliers-view', 'app.page:shop,suppliers']);
        Route::post('suppliers',       [ShopSupplierController::class, 'store'])
            ->middleware(['permission:shop-suppliers-create', 'app.page:shop,suppliers']);
        Route::put('suppliers/{id}',   [ShopSupplierController::class, 'update'])
            ->middleware(['permission:shop-suppliers-update', 'app.page:shop,suppliers']);
        Route::patch('suppliers/{id}', [ShopSupplierController::class, 'update'])
            ->middleware(['permission:shop-suppliers-update', 'app.page:shop,suppliers']);
        Route::delete('suppliers/{id}', [ShopSupplierController::class, 'destroy'])
            ->middleware(['permission:shop-suppliers-delete', 'app.page:shop,suppliers']);

        // Shop Logs
        Route::prefix('logs')->group(function () {
            Route::get('/',     [ShopLogController::class, 'index'])
                ->middleware('permission:shop-view-logs');
            Route::get('/{id}', [ShopLogController::class, 'show'])
                ->middleware('permission:shop-view-logs');
        });

        // Coupons
        Route::prefix('coupons')->middleware('app.page:shop,coupons')->group(function () {
            // No bulk delete / import for this resource yet.
            Route::get('/{id}',                [ShopCouponController::class, 'show'])
                ->middleware('permission:shop-coupons-view');
            Route::post('/{id}/restore',       [ShopCouponController::class, 'restore'])
                ->middleware('permission:shop-coupons-delete');
            Route::delete('/force-delete-all', [ShopCouponController::class, 'forceDeleteAllTrashed'])
                ->middleware('permission:shop-coupons-delete');
        });
        Route::get('coupons',        [ShopCouponController::class, 'index'])
            ->middleware(['permission:shop-coupons-view', 'app.page:shop,coupons']);
        Route::post('coupons',       [ShopCouponController::class, 'store'])
            ->middleware(['permission:shop-coupons-create', 'app.page:shop,coupons']);
        Route::put('coupons/{id}',   [ShopCouponController::class, 'update'])
            ->middleware(['permission:shop-coupons-update', 'app.page:shop,coupons']);
        Route::patch('coupons/{id}', [ShopCouponController::class, 'update'])
            ->middleware(['permission:shop-coupons-update', 'app.page:shop,coupons']);
        Route::delete('coupons/{id}', [ShopCouponController::class, 'destroy'])
            ->middleware(['permission:shop-coupons-delete', 'app.page:shop,coupons']);

        // Categories
        Route::prefix('categories')->group(function () {
            // No bulk delete for this resource yet.
            Route::get('/{id}', [ShopCategoryController::class, 'show'])
                ->middleware('permission:shop-categories-view');
            Route::get('/{id}/goods-only-here', [ShopCategoryController::class, 'goodsOnlyHere'])->whereNumber('id')
                ->middleware('permission:shop-categories-view');
        });
        Route::get('categories',        [ShopCategoryController::class, 'index'])
            ->middleware('permission:shop-categories-view');
        Route::post('categories',       [ShopCategoryController::class, 'store'])
            ->middleware('permission:shop-categories-create');
        Route::put('categories/{id}',   [ShopCategoryController::class, 'update'])
            ->middleware('permission:shop-categories-update');
        Route::patch('categories/{id}', [ShopCategoryController::class, 'update'])
            ->middleware('permission:shop-categories-update');
        Route::post('categories/{id}/image', [ShopCategoryController::class, 'storeImage'])->whereNumber('id')
            ->middleware('permission:shop-categories-update');
        Route::delete('categories/{id}/image', [ShopCategoryController::class, 'destroyImage'])->whereNumber('id')
            ->middleware('permission:shop-categories-update');
        Route::delete('categories/{id}', [ShopCategoryController::class, 'destroy'])
            ->middleware('permission:shop-categories-delete');

        // Shipping Methods
        Route::prefix('shipping_methods')->group(function () {
            // No bulk delete for this resource yet.
            Route::get('/{id}',                [ShopShippingMethodController::class, 'show'])
                ->middleware('permission:shop-shipping-methods-view');
            Route::post('/{id}/restore',       [ShopShippingMethodController::class, 'restore'])
                ->middleware('permission:shop-shipping-methods-delete');
            Route::delete('/force-delete-all', [ShopShippingMethodController::class, 'forceDeleteAllTrashed'])
                ->middleware('permission:shop-shipping-methods-delete');
        });
        Route::get('shipping_methods',        [ShopShippingMethodController::class, 'index'])
            ->middleware('permission:shop-shipping-methods-view');
        Route::post('shipping_methods',       [ShopShippingMethodController::class, 'store'])
            ->middleware('permission:shop-shipping-methods-create');
        Route::put('shipping_methods/{id}',   [ShopShippingMethodController::class, 'update'])
            ->middleware('permission:shop-shipping-methods-update');
        Route::patch('shipping_methods/{id}', [ShopShippingMethodController::class, 'update'])
            ->middleware('permission:shop-shipping-methods-update');
        Route::delete('shipping_methods/{id}', [ShopShippingMethodController::class, 'destroy'])
            ->middleware('permission:shop-shipping-methods-delete');

        // Payment methods (index / update only - no destroy(), no bulk delete).
        Route::prefix('payment_methods')->group(function () {
            Route::get('/{id}', [ShopPaymentMethodController::class, 'show'])
                ->middleware('permission:shop-payment-methods-view');
        });
        Route::get('payment_methods',        [ShopPaymentMethodController::class, 'index'])
            ->middleware('permission:shop-payment-methods-view');
        Route::put('payment_methods/{id}',   [ShopPaymentMethodController::class, 'update'])
            ->middleware('permission:shop-payment-methods-update');
        Route::patch('payment_methods/{id}', [ShopPaymentMethodController::class, 'update'])
            ->middleware('permission:shop-payment-methods-update');

    });
});
