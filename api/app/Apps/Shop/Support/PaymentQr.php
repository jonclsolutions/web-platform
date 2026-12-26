<?php

/**
 * @file PaymentQr.php
 * @path app/Apps/Shop/Support/PaymentQr.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description QR code of a bank transfer: the customer scans it in the application of the bank and the payment is filled in.
 *   CZK to a Czech account = "QR Platba" (standard of the Czech Banking Association, SPD 1.0), EUR to any IBAN = the European
 *   code of the EPC (EPC069-12, version 002). Other currencies have no common code.
 * @note The code holds only what the customer sees next to it: the account, the amount and the symbol - never the name of the buyer.
 * @note A code that cannot be made never breaks the page or the e-mail: the details are always written out as well.
 * @dependencies bacon/bacon-qr-code (drawing, extension gd), BankAccount, ShopPaymentMethod, SiteSetting (registered name = the receiver, banks compare it with the owner of the account)
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopOrder;
use App\Models\Legal\SiteSetting;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Renderer\GDLibRenderer;
use Illuminate\Support\Str;

final class PaymentQr
{
    /** @description Pixels of one square of the code (sharp also on a phone and when printed). */
    private const SQUARE = 6;
    /** @description Empty squares around the code the standards ask for. */
    private const MARGIN = 4;

    /**
     * @description Picture of the code of an order.
     * @param ShopOrder $order The order with its payment method.
     * @return string|null PNG, null = there is no code for the currency or the account.
     */
    public static function png(ShopOrder $order): ?string
    {
        try {
            $text = self::text($order);
            if ($text === null) {
                return null;
            }
            // Level M (15 % may be damaged) is asked for by both standards.
            $code = Encoder::encode($text, ErrorCorrectionLevel::M());
            $size = ($code->getMatrix()->getWidth() + 2 * self::MARGIN) * self::SQUARE;

            return (new GDLibRenderer($size, self::MARGIN))->render($code);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * @description Text of the code.
     * @param ShopOrder $order The order with its payment method.
     * @return string|null
     */
    public static function text(ShopOrder $order): ?string
    {
        $method = $order->paymentMethod;
        $amount = $order->amountToPay();
        if (!$method?->isBankTransfer() || $amount <= 0) {
            return null;
        }
        $iban = trim((string) $method->bank_iban) ?: BankAccount::czechIban(trim((string) $method->bank_account_number), trim((string) $method->bank_account_code));
        if (!$iban || !BankAccount::isIban($iban)) {
            return null;
        }
        $sum = number_format($amount, 2, '.', '');

        return match (true) {
            $order->currency === 'CZK' && str_starts_with($iban, 'CZ') => self::czech($iban, $sum, $method->variableSymbol($order), (string) $order->order_number),
            $order->currency === 'EUR' => self::european($iban, $sum, (string) $method->bank_swift_bic, (string) $order->order_number),
            default => null,
        };
    }

    /**
     * @description "QR Platba": keys divided by asterisks.
     * @param string $iban Account.
     * @param string $sum Amount with two decimals.
     * @param string $symbol Variable symbol ('' = none).
     * @param string $number Number of the order.
     * @return string
     */
    private static function czech(string $iban, string $sum, string $symbol, string $number): string
    {
        return "SPD*1.0*ACC:{$iban}*AM:{$sum}*CC:CZK" . ($symbol !== '' ? "*X-VS:{$symbol}" : '') . '*MSG:' . self::plain("OBJEDNAVKA {$number}", 60);
    }

    /**
     * @description Code of the EPC: one value on a line; the number of the order is the message for the receiver (euro payments have no
     *   variable symbol).
     * @param string $iban Account.
     * @param string $sum Amount with two decimals.
     * @param string $bic SWIFT / BIC (may be empty in the version 002).
     * @param string $number Number of the order.
     * @return string|null Null = the shop has no name to send the money to.
     */
    private static function european(string $iban, string $sum, string $bic, string $number): ?string
    {
        $receiver = self::plain((string) SiteSetting::first()?->company_name, 70);

        return $receiver === '' ? null : implode("\n", ['BCD', '002', '1', 'SCT', trim($bic), $receiver, $iban, "EUR{$sum}", '', '', self::plain($number, 140)]);
    }

    /**
     * @description Text every bank can read: no accents, no asterisks or line breaks.
     * @param string $text Text.
     * @param int $length The most characters.
     * @return string
     */
    private static function plain(string $text, int $length): string
    {
        return trim(substr(trim((string) preg_replace('/[^\x21-\x29\x2B-\x7E]+/', ' ', Str::ascii($text))), 0, $length));
    }
}
