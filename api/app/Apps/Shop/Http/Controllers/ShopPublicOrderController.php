<?php

/**
 * @file ShopPublicOrderController.php
 * @path app/Apps/Shop/Http/Controllers/ShopPublicOrderController.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page of an order for its buyer (/shop/order/{number}#key): the state, goods, amounts, where to pay and the tracking -
 *   without signing in, by the secret key of the link from the e-mails.
 *   From here the buyer pays online as well (OnlinePayments).
 * @note The key travels in the body and in the fragment of the page address, so it stays out of the logs of the servers and
 *   of the referrer. It opens only this one order and nothing can be changed by it.
 * @dependencies ShopOrder::accessKey(), PublicOrderResource, OnlinePayments
 */

namespace App\Apps\Shop\Http\Controllers;

use App\Apps\Shop\Http\Resources\PublicOrderResource;
use App\Apps\Shop\Models\ShopOrder;
use App\Apps\Shop\Services\BuyerOrder;
use App\Apps\Shop\Services\OnlinePayments;
use App\Apps\Shop\Services\Reviews;
use App\Apps\Shop\Support\InvoicePdf;
use App\Apps\Shop\Support\StripeException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * @description POST /api/shop/public/orders/{number}, /pay, /cancel, /payment-method, /review and /invoices/{id}.
 */
class ShopPublicOrderController extends Controller
{
    /** @description Months the link of an order works (the time to claim a defect of the goods). */
    public const VALID_MONTHS = 24;

    /**
     * @description The order of a link. Wrong key, unknown, deleted or too old order and an erased customer have the same
     *   answer - nobody learns which numbers exist.
     * @param Request $request {key}: the secret of the link, or {payment}: the token of the way back from the payment page.
     * @param string $number Order number.
     * @param OnlinePayments $payments Service.
     * @return JsonResponse 200 with `meta.order_key` | 404.
     */
    public function show(Request $request, string $number, OnlinePayments $payments): JsonResponse
    {
        $order = $this->paidOrder($request->input('payment'), $number, $payments) ?? $this->orderOf($request, $number);
        if (!$order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }

        return $this->answer($order);
    }

    /**
     * @description Opens the payment page of the order.
     * @param Request $request {key}: the secret of the link.
     * @param string $number Order number.
     * @param OnlinePayments $payments Service.
     * @return JsonResponse 200 {url} | 404 | 409 there is nothing to pay (any more) | 502 the gateway refused or does not answer.
     */
    public function pay(Request $request, string $number, OnlinePayments $payments): JsonResponse
    {
        $order = $this->orderOf($request, $number);
        if (!$order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }
        try {
            $url = $payments->start($order);
        } catch (StripeException $e) {
            report($e);

            return response()->json(['message' => 'The payment cannot be started now.'], 502);
        }

        return $url === null
            ? response()->json(['message' => 'There is nothing to pay.'], 409)
            : $this->respond(['url' => $url])->header('Cache-Control', 'no-store');
    }

    /**
     * @description The buyer cancels the order (BuyerOrder::cancel()).
     * @param Request $request {key}: the secret of the link.
     * @param string $number Order number.
     * @param BuyerOrder $buyer Service.
     * @return JsonResponse 200 the order | 404 | 409 it is being prepared, or it has just been paid.
     */
    public function cancel(Request $request, string $number, BuyerOrder $buyer): JsonResponse
    {
        $order = $this->orderOf($request, $number);

        return match (true) {
            !$order => response()->json(['message' => 'Order not found.'], 404),
            !$buyer->cancel($order) => response()->json(['message' => 'The order cannot be canceled now.'], 409),
            default => $this->answer($order->fresh()),
        };
    }

    /**
     * @description The buyer chooses another payment of an unpaid order (BuyerOrder::changePayment()).
     * @param Request $request {key, payment_method_id}.
     * @param string $number Order number.
     * @param BuyerOrder $buyer Service.
     * @return JsonResponse 200 the order | 404 | 409 the payment is not possible (any more) | 422.
     */
    public function changePayment(Request $request, string $number, BuyerOrder $buyer): JsonResponse
    {
        $data = $request->validate(['payment_method_id' => 'required|integer']);
        $order = $this->orderOf($request, $number);

        return match (true) {
            !$order => response()->json(['message' => 'Order not found.'], 404),
            !$buyer->changePayment($order, (int) $data['payment_method_id']) => response()->json(['message' => 'The payment cannot be changed to this one now.'], 409),
            default => $this->answer($order->fresh()),
        };
    }

    /**
     * @description The buyer writes a review of goods of the order, changes it, or takes it back (Reviews).
     * @param Request $request {key, product_id, rating?: 1 - 5, null = take it back, author?, content?}.
     * @param string $number Order number.
     * @return JsonResponse 200 the order | 404 | 409 the goods cannot be reviewed (not delivered, not in the order, switched off) | 422.
     */
    public function review(Request $request, string $number): JsonResponse
    {
        $data = $request->validate(['product_id' => 'required|integer', 'rating' => 'nullable|integer|between:1,5', 'author' => 'nullable|string|max:60', 'content' => 'nullable|string|max:2000']);
        $order = $this->orderOf($request, $number);
        if (!$order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }
        if (empty($data['rating'])) {
            Reviews::takeBack($order, (int) $data['product_id']);
        } elseif (!Reviews::write($order, (int) $data['product_id'], $data)) {
            return response()->json(['message' => 'The goods cannot be reviewed.'], 409);
        }

        return $this->answer($order->fresh());
    }

    /**
     * @description A document of the order as a PDF.
     * @param Request $request {key}: the secret of the link.
     * @param string $number Order number.
     * @param int $invoice Document id.
     * @return Response|JsonResponse 200 application/pdf | 404.
     */
    public function invoice(Request $request, string $number, int $invoice): Response|JsonResponse
    {
        $document = $this->orderOf($request, $number)?->invoices()->find($invoice);

        return $document
            ? ShopInvoiceController::file(InvoicePdf::render($document), $document->fileName())
            : response()->json(['message' => 'Document not found.'], 404);
    }

    /**
     * @description The order for its page.
     * @param ShopOrder $order The order.
     * @return JsonResponse 200 with `meta.order_key`.
     */
    private function answer(ShopOrder $order): JsonResponse
    {
        return $this->respond(new PublicOrderResource($order->load(['items', 'shippingMethod', 'paymentMethod', 'withdrawals'])), 200, ['order_key' => $order->accessKey()])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * @description The order of a buyer who has just come back from the payment page: the address holds a token of that one payment.
     *   The gateway is asked how it ended, so the buyer sees the result at once and does not wait for its message.
     * @param mixed $token Token of the address.
     * @param string $number Order number of the same address.
     * @param OnlinePayments $payments Service.
     * @return ShopOrder|null
     */
    private function paidOrder(mixed $token, string $number, OnlinePayments $payments): ?ShopOrder
    {
        $payment = is_string($token) ? OnlinePayments::ofReturn($token, $number) : null;
        if (!$payment || $payment->order->trashed()) {
            return null;
        }
        try {
            $payments->sync($payment);
        } catch (StripeException $e) {
            report($e); // the page shows the order as it is, the message of the gateway follows
        }

        return $payment->order->fresh();
    }

    /**
     * @description The order of the link, see show().
     * @param Request $request {key}.
     * @param string $number Order number.
     * @return ShopOrder|null
     */
    private function orderOf(Request $request, string $number): ?ShopOrder
    {
        $key = $request->input('key');
        $order = ShopOrder::where('order_number', $number)->first();
        // The key is always compared, also without an order - the time of the answer says nothing.
        $matches = hash_equals($order?->accessKey() ?? str_repeat('0', ShopOrder::ACCESS_KEY_LENGTH), is_string($key) ? $key : '');

        return !$order || !$matches || $order->created_at->lt(now()->subMonths(self::VALID_MONTHS))
            // An erased customer still needs the page of an order that is on its way.
            || ($order->customer?->isAnonymized() && in_array($order->status, ShopOrder::FINISHED_STATES, true)) ? null : $order;
    }
}
