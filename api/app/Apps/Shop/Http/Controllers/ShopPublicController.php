<?php
/**
 * @file ShopPublicController.php
 * @path app/Apps/Shop/Http/Controllers/ShopPublicController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Provides public-facing API endpoints for shop storefront operations, including stock verification, payment/shipping configuration and the state of the e-shop (the price of the cart and its coupon: ShopCheckoutController::quote()).
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Apps\Shop\Models\ShopProduct;
use App\Apps\Shop\Models\ShopProductVariant;
use App\Apps\Shop\Models\ShopShippingMethod;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Models\ShopSiteSetting;
use App\Apps\Shop\Http\Resources\ShopShippingMethodResource;
use App\Apps\Shop\Http\Resources\ShopPaymentMethodResource;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * @description Handles public shop storefront requests.
 * @note Implements caching mechanisms to optimize high-traffic queries like stock availability.
 */
class ShopPublicController extends Controller
{
    /**
     * Retrieves all active shipping methods for public selection.
     *
     * @param Request $request Incoming request.
     * @return JsonResponse Collection of active shipping methods.
     */
    public function getShippingMethods(Request $request): JsonResponse
    {
        $methods = ShopShippingMethod::where('is_active', true)
            ->orderBy('sort_order', 'asc')
            ->get();

        return $this->respond(ShopShippingMethodResource::collection($methods));
    }

    /**
     * Retrieves all active payment methods for public checkout.
     *
     * @param Request $request Incoming request.
     * @return JsonResponse Collection of active payment methods.
     */
    public function getPaymentMethods(Request $request): JsonResponse
    {
        $methods = ShopPaymentMethod::where('is_active', true)
            ->orderBy('sort_order', 'asc')
            ->get();

        return $this->respond(ShopPaymentMethodResource::collection($methods));
    }

    /**
     * Verifies product or variant stock availability against a requested quantity.
     * * Uses a cache layer to minimize database load for frequent storefront inventory checks.
     *
     * @param Request $request Request containing optional variant_id and quantity.
     * @param int $id The product ID.
     * @return JsonResponse JSON object containing availability boolean.
     */
    public function checkStock(Request $request, $id): JsonResponse
    {
        $variantId = $request->query('variant_id');
        $requestedQuantity = (int)$request->query('quantity');

        $cacheKey = "product_stock_{$id}" . ($variantId ? "_v{$variantId}" : "");

        $stockQuantity = Cache::remember($cacheKey, now()->addMinutes(2), function () use ($id, $variantId) {
            $product = ShopProduct::find($id);
            if (!$product) return 0;

            if ($variantId) {
                $variant = ShopProductVariant::where('product_id', $product->id)->find($variantId);
                return $variant ? $variant->stock_quantity : 0;
            }

            return $product->stock_quantity;
        });

        return $this->respond([
            'available' => $requestedQuantity <= $stockQuantity
        ]);
    }

    /**
     * @description Global shop activity status from shop-owned site settings, with the text of the
     *   maintenance page written by the admin when switching the shop off (only while switched
     *   off; null = the page shows its own translated text).
     * @return JsonResponse { is_shop_active, maintenance_message, show_footer_copyright }
     */
    public function getStatus(): JsonResponse
    {
        $settings = ShopSiteSetting::first();

        return $this->respond([
            'is_shop_active' => (bool) ($settings->is_shop_active ?? true),
            'maintenance_message' => ($settings->is_shop_active ?? true) ? null : ($settings->maintenance_message ?: null),
            // the footer shows the copyright line (texts page of the admin)
            'show_footer_copyright' => (bool) ($settings->show_footer_copyright ?? true),
        ]);
    }
}
