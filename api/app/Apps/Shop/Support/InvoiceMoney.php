<?php

/**
 * @file InvoiceMoney.php
 * @path app/Apps/Shop/Support/InvoiceMoney.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Amounts of a document in CZK.
 * @dependencies ExchangeRates, ShopInvoice
 */

namespace App\Apps\Shop\Support;

use App\Apps\Shop\Models\ShopInvoice;
use Illuminate\Support\Collection;

final class InvoiceMoney
{
    /** @var string The rate of the corrected documents. */
    public const ORIGINAL = 'original';

    /**
     * @description A row of the VAT in CZK.
     * @param array{base: float, vat: float, gross: float} $row Row in the currency of the document.
     * @param float $rate CZK for one unit.
     * @return array{base: float, vat: float, gross: float}
     */
    public static function inCzk(array $row, float $rate): array
    {
        $base = round($row['base'] * $rate, 2) + 0.0;
        $vat = round($row['vat'] * $rate, 2) + 0.0;

        return ['base' => $base, 'vat' => $vat, 'gross' => round($base + $vat, 2) + 0.0];
    }

    /**
     * @description The rows of a document in CZK by a rate.
     * @param array{rate: float, published: ?string, source: string} $rate Rate of ExchangeRates::for().
     * @param array<array-key, array{gross: float, base: float, vat: float}> $rates Rows by VAT rate.
     * @return array<string, mixed> rate, published, source, vat.
     */
    public static function of(array $rate, array $rates): array
    {
        return $rate + ['vat' => array_values(array_map(fn (array $row) => self::inCzk($row, $rate['rate']), $rates))];
    }

    /**
     * @description The rows of a correction in CZK by the rate of the documents it corrects, so canceling them leaves nothing in CZK either.
     * @param Collection<int, ShopInvoice> $before Corrected documents.
     * @param array<array-key, array{gross: float, base: float, vat: float}> $rates Rows by VAT rate.
     * @return array<string, mixed>|null Null = they have no amounts in CZK.
     */
    public static function ofCorrection(Collection $before, array $rates): ?array
    {
        $done = [];
        foreach ($before as $document) {
            foreach ($document->data['czk']['vat'] ?? [] as $i => $local) {
                $row = $document->data['vat'][$i];
                foreach (['base', 'vat', 'gross'] as $part) {
                    $done[(string) $row['rate']][$part] = ($done[(string) $row['rate']][$part] ?? 0) + $row[$part];
                    $done[(string) $row['rate']][$part . '_czk'] = ($done[(string) $row['rate']][$part . '_czk'] ?? 0) + $local[$part];
                }
            }
        }
        $gross = array_sum(array_column($done, 'gross'));
        if (abs($gross) < 0.005) {
            return null;
        }
        $rate = round(array_sum(array_column($done, 'gross_czk')) / $gross, 6);
        $rows = [];
        foreach ($rates as $percent => $row) {
            $had = $done[(string) $percent] ?? null;
            $isCanceled = $had && abs($had['gross'] + $row['gross']) < 0.005 && abs($had['vat'] + $row['vat']) < 0.005;
            $rows[] = $isCanceled ? array_map(fn (float $amount) => round(-$amount, 2) + 0.0, ['base' => $had['base_czk'], 'vat' => $had['vat_czk'], 'gross' => $had['gross_czk']]) : self::inCzk($row, $rate);
        }

        return ['rate' => $rate, 'published' => null, 'source' => self::ORIGINAL, 'vat' => $rows];
    }
}
