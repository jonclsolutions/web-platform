<?php

/**
 * @file StripeClient.php
 * @path app/Apps/Shop/Support/StripeClient.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The few requests of the Stripe API the shop needs (hosted payment page, refunds) and the check of the signature of its
 *   messages. A thin client over HTTP, so the application brings no library for four requests.
 * @note Amounts travel in the smallest unit (12.50 = 1250); all currencies of the shop have two decimals there, HUF as well.
 * @note The secret key goes only into the header of the request, never into an address, an exception or a log.
 * @dependencies Laravel HTTP client; docs.stripe.com/api
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopPaymentMethod;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class StripeClient
{
    /** @description Version of the API the code was written for - another setting of the account changes nothing. */
    private const VERSION = '2026-12-16.endive';
    /** @description Seconds a signed message is accepted for (protection against a message sent again by somebody else). */
    public const TOLERANCE = 300;

    /**
     * @param string $key Secret (sk_…) or restricted (rk_…) key.
     */
    public function __construct(#[\SensitiveParameter] private readonly string $key)
    {
    }

    /**
     * @description Client with the key of the shop.
     * @return self
     * @throws StripeException The key is not filled in.
     */
    public static function ofShop(): self
    {
        $key = ShopPaymentMethod::where('code', ShopPaymentMethod::STRIPE)->first()?->config['secret_key'] ?? '';

        return $key === '' ? throw new StripeException(401, 'no_key') : new self($key);
    }

    /**
     * @description Checks that the key works and may work with the payment pages.
     * @return void
     * @throws StripeException
     */
    public function check(): void
    {
        $this->send('get', 'checkout/sessions', ['limit' => 1]);
    }

    /**
     * @description Opens a payment page.
     * @param array<string, mixed> $data Parameters of the session.
     * @param string $once Key of the request: sent twice, it opens one page only.
     * @return array<string, mixed> The session.
     * @throws StripeException
     */
    public function openSession(array $data, string $once): array
    {
        return $this->send('post', 'checkout/sessions', $data, $once);
    }

    /**
     * @description A session with its payment.
     * @param string $id Id of the session.
     * @return array<string, mixed>
     * @throws StripeException
     */
    public function session(string $id): array
    {
        return $this->send('get', 'checkout/sessions/' . rawurlencode($id), ['expand' => ['payment_intent']]);
    }

    /**
     * @description Closes an open payment page; one that is not open any more is refused.
     * @param string $id Id of the session.
     * @return array<string, mixed> The session.
     * @throws StripeException
     */
    public function closeSession(string $id): array
    {
        return $this->send('post', 'checkout/sessions/' . rawurlencode($id) . '/expire');
    }

    /**
     * @description Returns money of a payment.
     * @param string $intent The payment.
     * @param int $amount Amount in the smallest unit.
     * @param string $once Key of the request "shop-refund-<payment>-<refund>": sent again, the money is returned once.
     * @return array<string, mixed> The refund.
     * @throws StripeException
     */
    public function refund(string $intent, int $amount, string $once): array
    {
        return $this->send('post', 'refunds', ['payment_intent' => $intent, 'amount' => $amount, 'metadata' => ['shop_refund' => substr($once, strrpos($once, '-') + 1)]], $once);
    }

    /**
     * @description Refunds of a payment, newest first.
     * @param string $intent The payment.
     * @return array<int, array<string, mixed>>
     * @throws StripeException
     */
    public function refunds(string $intent): array
    {
        return $this->send('get', 'refunds', ['payment_intent' => $intent, 'limit' => 100])['data'] ?? [];
    }

    /**
     * @description Whether a message was really sent by the gateway: the HMAC of the time and the untouched body.
     * @param string $body Body exactly as it came.
     * @param string $header Header Stripe-Signature.
     * @param string $secret Secret of the endpoint (whsec_…).
     * @return bool
     */
    public static function isSigned(string $body, string $header, #[\SensitiveParameter] string $secret): bool
    {
        $time = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($name === 't') {
                $time = $value;
            } elseif ($name === 'v1') {
                $signatures[] = $value;
            }
        }
        if ($secret === '' || $time === null || !ctype_digit($time) || abs(now()->getTimestamp() - (int) $time) > self::TOLERANCE) {
            return false;
        }
        $expected = hash_hmac('sha256', "{$time}.{$body}", $secret);

        return array_filter($signatures, fn (string $signature) => hash_equals($expected, $signature)) !== [];
    }

    /**
     * @description An amount in the smallest unit.
     * @param float|string $amount Amount.
     * @return int
     */
    public static function minor(float|string $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    /**
     * @description Sends a request; a failed connection or an error of the gateway is tried again (safe thanks to the key of the request).
     * @param string $method get / post.
     * @param string $path Path behind /v1/.
     * @param array<string, mixed> $data Parameters.
     * @param string|null $once Idempotency key.
     * @return array<string, mixed>
     * @throws StripeException
     */
    private function send(string $method, string $path, array $data = [], ?string $once = null): array
    {
        $request = Http::asForm()->acceptJson()->withToken($this->key)->withHeaders(['Stripe-Version' => self::VERSION] + ($once ? ['Idempotency-Key' => $once] : []))
            ->connectTimeout(5)->timeout(15)->withoutRedirecting();
        for ($attempt = 1; ; $attempt++) {
            try {
                $answer = $request->{$method}(rtrim((string) config('shop.stripe_url'), '/') . '/v1/' . $path, $data);
                if ($answer->successful() && is_array($answer->json())) {
                    return $answer->json();
                }
                $failure = new StripeException($answer->status(), substr((string) ($answer->json('error.code') ?? $answer->json('error.type') ?? 'unknown'), 0, 60));
            } catch (ConnectionException) {
                $failure = new StripeException(0, 'no_answer');
            }
            if ($attempt === 2 || ($failure->status !== 0 && $failure->status < 500)) {
                throw $failure;
            }
            usleep(300_000);
        }
    }
}
