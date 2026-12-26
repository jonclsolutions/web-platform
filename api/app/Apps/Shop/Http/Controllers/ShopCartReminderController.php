<?php

/**
 * @file ShopCartReminderController.php
 * @path app/Apps/Shop/Http/Controllers/ShopCartReminderController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The wish for a reminder of an unfinished purchase, taking it back and the cart of its link.
 * @dependencies CartReminders, ShopFeatures
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Services\CartReminders;
use App\Apps\Shop\Support\ShopFeatures;
use App\Apps\Shop\Support\ShopLanguage;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @description POST /api/shop/public/cart-reminders, /confirm, /cart and /forget.
 */
class ShopCartReminderController extends Controller
{
    /**
     * @description The customer ticked the reminder in the checkout, or changed the cart or the address after it.
     * @param Request $request {email, consent: true, items: [{product_id, product_variant_id?, quantity}], lang?, replaces?: secret of the last answer}.
     * @return JsonResponse 200 {token, confirmed} | 404 the part is switched off | 422.
     */
    public function store(Request $request): JsonResponse
    {
        abort_unless(ShopFeatures::on(ShopFeatures::CART_REMINDERS), 404);
        $data = $request->validate([
            'email' => 'required|email|max:150', 'consent' => 'accepted', 'replaces' => 'nullable|string|size:40',
            'items' => 'required|array|min:1|max:100', 'items.*.product_id' => 'required|integer', 'items.*.product_variant_id' => 'nullable|integer', 'items.*.quantity' => 'required|integer|between:1,100000',
        ]);

        return $this->respond(CartReminders::ask($data['email'], $data['items'], ShopLanguage::of($request), $data['replaces'] ?? null, (string) $request->ip()));
    }

    /**
     * @description The link of the confirmation e-mail.
     * @param Request $request {token}.
     * @return JsonResponse 200 {confirmed}, false = the link does not work any more.
     */
    public function confirm(Request $request): JsonResponse
    {
        return $this->respond(['confirmed' => CartReminders::confirm($request->validate(['token' => 'required|string|size:40'])['token'])])->header('Cache-Control', 'no-store');
    }

    /**
     * @description Takes the wish back, or deletes the address by the link of the e-mail. Works also when the part is switched off.
     * @param Request $request {token}.
     * @return JsonResponse 204 also for an unknown secret.
     */
    public function forget(Request $request): JsonResponse
    {
        CartReminders::forget($request->validate(['token' => 'required|string|size:40'])['token']);

        return response()->json(null, 204);
    }

    /**
     * @description The cart of the link of the e-mail.
     * @param Request $request {token}.
     * @return JsonResponse 200 [{product_id, product_variant_id, quantity}], [] = the link does not work any more.
     */
    public function cart(Request $request): JsonResponse
    {
        return $this->respond(CartReminders::cart($request->validate(['token' => 'required|string|size:40'])['token']))->header('Cache-Control', 'no-store');
    }
}
