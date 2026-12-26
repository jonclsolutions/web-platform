<?php

/**
 * @file ShopStripeWebhookController.php
 * @path app/Apps/Shop/Http/Controllers/ShopStripeWebhookController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Messages of the payment gateway: something happened to a payment, money was returned, a buyer disputes a payment.
 * @note Anybody can send a request here, so nothing is done without a right signature (HMAC of the untouched body, five minutes) - and
 *   even then the message only says which payment to ask for; the state comes from the gateway itself. Messages may come
 *   twice or in another order, that changes nothing.
 * @dependencies StripeClient::isSigned(), OnlinePayments::sync(), OnlineRefunds::sync()
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Models\ShopPayment;
use App\Apps\Shop\Models\ShopPaymentMethod;
use App\Apps\Shop\Services\OnlinePayments;
use App\Apps\Shop\Services\OnlineRefunds;
use App\Apps\Shop\Support\StripeClient;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @description POST /api/shop/webhooks/stripe.
 */
class ShopStripeWebhookController extends Controller
{
    /**
     * @description Receives a message.
     * @param Request $request Message of the gateway.
     * @param OnlinePayments $payments Payments.
     * @param OnlineRefunds $refunds Returned money and disputes.
     * @return JsonResponse 200 | 400 wrong signature | 503 the shop has no secret yet; after an error (500) the gateway sends it again.
     */
    public function __invoke(Request $request, OnlinePayments $payments, OnlineRefunds $refunds): JsonResponse
    {
        $method = ShopPaymentMethod::where('code', ShopPaymentMethod::STRIPE)->first();
        $secret = (string) ($method?->config['webhook_secret'] ?? '');
        if ($secret === '') {
            return response()->json(['message' => 'Not configured.'], 503);
        }
        $signed = StripeClient::isSigned($request->getContent(), (string) $request->header('Stripe-Signature'), $secret);
        // The administration shows whether the messages arrive (no history, no author - it is not an edit).
        ShopPaymentMethod::whereKey($method->id)->toBase()->update([$signed ? 'webhook_ok_at' : 'webhook_failed_at' => now()]);
        if (!$signed) {
            return response()->json(['message' => 'Wrong signature.'], 400);
        }

        $event = json_decode($request->getContent(), true);
        $type = (string) ($event['type'] ?? '');
        $id = $event['data']['object']['id'] ?? null;
        if (str_starts_with($type, 'checkout.session.') && is_string($id)) {
            // A payment of another system of the same account is not ours - received and left alone.
            $payment = ShopPayment::where('gateway_transaction_id', $id)->first();
            if ($payment) {
                $payments->sync($payment);
            }
        } elseif (preg_match('/^(charge\.refunded|refund\.|charge\.refund\.|charge\.dispute\.)/', $type) === 1) {
            $payment = ShopPayment::where('intent_id', (string) ($event['data']['object']['payment_intent'] ?? ''))->whereNotNull('intent_id')->first();
            if ($payment && str_starts_with($type, 'charge.dispute.')) {
                $refunds->dispute($payment, (string) ($event['data']['object']['status'] ?? ''));
            } elseif ($payment) {
                $refunds->sync($payment);
            }
        }

        return response()->json(['received' => true]);
    }
}
