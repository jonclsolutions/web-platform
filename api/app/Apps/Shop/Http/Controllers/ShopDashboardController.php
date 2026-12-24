<?php

/**
 * @file ShopDashboardController.php
 * @path app/Apps/Shop/Http/Controllers/ShopDashboardController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The latest orders of the dashboard of the e-shop (GET shop/dashboard/recent-orders):
 *   the newest orders with only the columns the dashboard shows (number, name of the buyer, state,
 *   payment, amount, moment) - never the e-mail, the phone, the address or the company of the
 *   buyer (GDPR: data minimisation - the whole order is on the page Orders).
 * @dependencies ShopOrder (contact() - the buyer as given for the order), AppTime.
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Models\ShopOrder;
use App\Http\Controllers\Controller;
use App\Support\Time\AppTime;
use Illuminate\Http\JsonResponse;

class ShopDashboardController extends Controller
{
    /** @description Number of the orders listed. */
    public const LIMIT = 8;

    /**
     * @description The newest orders (not the deleted ones).
     * @return JsonResponse `data`: [{ id, order_number, buyer, status, payment_status, final_amount, currency, created_at }].
     */
    public function recentOrders(): JsonResponse
    {
        $rows = ShopOrder::query()->with('customer:id,first_name,last_name')->latest('created_at')->latest('id')->limit(self::LIMIT)->get()
            ->map(fn (ShopOrder $order) => [
                'id'             => $order->id,
                'order_number'   => $order->order_number,
                'buyer'          => $order->contact()['full_name'] ?: null,
                'status'         => $order->status,
                'payment_status' => $order->payment_status,
                'final_amount'   => (float) $order->final_amount,
                'currency'       => $order->currency,
                'created_at'     => AppTime::api($order->created_at),
            ]);

        return $this->respond($rows->values()->all());
    }
}
