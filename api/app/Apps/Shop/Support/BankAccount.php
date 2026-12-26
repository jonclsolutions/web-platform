<?php

/**
 * @file BankAccount.php
 * @path app/Apps/Shop/Support/BankAccount.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Checks of a bank account customers send money to, and the IBAN of a Czech account.
 * @note A typing error in an account must never be saved: the money of the customers would go elsewhere.
 * @dependencies none
 */

namespace App\Apps\Shop\Support;

final class BankAccount
{
    /** @description Weights of the digits of a Czech account from the right (Decree No. 169/2011 Coll., modulo 11). */
    private const WEIGHTS = [1, 2, 4, 8, 5, 10, 9, 7, 3, 6];

    /**
     * @description Check digits of an IBAN (ISO 13616, modulo 97).
     * @param string $iban IBAN without spaces, upper case.
     * @return bool
     */
    public static function isIban(string $iban): bool
    {
        return preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban) === 1 && self::remainder(substr($iban, 4) . substr($iban, 0, 4)) === 1;
    }

    /**
     * @description Whether it is a Czech account: "[prefix-]number" with right check digits and a four-digit code of the bank.
     * @param string $number Number of the account, e.g. "19-2000145399".
     * @param string $code Code of the bank, e.g. "0800".
     * @return bool
     */
    public static function isCzech(string $number, string $code): bool
    {
        if (preg_match('/^(?:(\d{1,6})-)?(\d{2,10})$/', $number, $m) !== 1 || preg_match('/^\d{4}$/', $code) !== 1 || (int) $m[2] === 0) {
            return false;
        }

        return self::divisible($m[1]) && self::divisible($m[2]);
    }

    /**
     * @description IBAN of a Czech account.
     * @param string $number Number of the account.
     * @param string $code Code of the bank.
     * @return string|null Null = not a valid Czech account.
     */
    public static function czechIban(string $number, string $code): ?string
    {
        if (!self::isCzech($number, $code)) {
            return null;
        }
        [$prefix, $main] = str_contains($number, '-') ? explode('-', $number) : ['', $number];
        $account = $code . str_pad($prefix, 6, '0', STR_PAD_LEFT) . str_pad($main, 10, '0', STR_PAD_LEFT);

        return 'CZ' . str_pad((string) (98 - self::remainder($account . 'CZ00')), 2, '0', STR_PAD_LEFT) . $account;
    }

    /**
     * @description Whether the weighted sum of the digits can be divided by 11 (an empty part is fine).
     * @param string $digits Digits.
     * @return bool
     */
    private static function divisible(string $digits): bool
    {
        $sum = 0;
        foreach (str_split(strrev($digits)) as $i => $digit) {
            $sum += (int) $digit * self::WEIGHTS[$i];
        }

        return $sum % 11 === 0;
    }

    /**
     * @description Remainder modulo 97 of a text whose letters stand for numbers (A = 10 … Z = 35).
     * @param string $text Digits and upper-case letters.
     * @return int
     */
    private static function remainder(string $text): int
    {
        $remainder = 0;
        foreach (str_split($text) as $char) {
            $remainder = (int) ($remainder . (ctype_digit($char) ? $char : (string) (ord($char) - 55))) % 97;
        }

        return $remainder;
    }
}
