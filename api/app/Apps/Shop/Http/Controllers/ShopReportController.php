<?php

/**
 * @file ShopReportController.php
 * @path app/Apps/Shop/Http/Controllers/ShopReportController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Overviews of the goods for the page Reports.
 * @dependencies GoodsReport, PurchasePrices
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Services\GoodsReport;
use App\Apps\Shop\Support\PurchasePrices;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @description /api/shop/reports/*.
 */
class ShopReportController extends Controller
{
    /**
     * @description Best-selling goods of a period.
     * @param Request $request from, to (Y-m-d, both included).
     * @return JsonResponse 200 GoodsReport::best().
     */
    public function best(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);

        return $this->respond(GoodsReport::best($data['from'], $data['to']));
    }

    /**
     * @description Goods without a buyer.
     * @param Request $request days (GoodsReport::IDLE_DAYS).
     * @return JsonResponse 200 GoodsReport::idle().
     */
    public function idle(Request $request): JsonResponse
    {
        $days = (int) $request->validate(['days' => ['required', Rule::in(GoodsReport::IDLE_DAYS)]])['days'];

        return $this->respond(GoodsReport::idle($days, PurchasePrices::visibleTo($request)));
    }

    /**
     * @description Value of the stock and the margins; only for who sees the purchase prices.
     * @return JsonResponse 200 GoodsReport::value().
     */
    public function value(): JsonResponse
    {
        return $this->respond(GoodsReport::value());
    }
}
