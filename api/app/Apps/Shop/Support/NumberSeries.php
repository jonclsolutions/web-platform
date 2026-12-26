<?php

/**
 * @file NumberSeries.php
 * @path app/Apps/Shop/Support/NumberSeries.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Numbers of documents that follow one another without a gap (table shop_number_series).
 */

namespace App\Apps\Shop\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * @description The next number of a series.
 */
final class NumberSeries
{
    /**
     * @description The next number. The row of the series stays locked until the end of the surrounding transaction, so parallel
     *   documents wait for each other and never get the same number.
     * @param string $name Name of the series, e.g. "202612".
     * @param Closure|null $first Number of the first document of a new series (documents from before the series), null = 1.
     * @return int
     */
    public static function next(string $name, ?Closure $first = null): int
    {
        return DB::transaction(function () use ($name, $first) {
            $series = DB::table('shop_number_series');
            $value = $first && !(clone $series)->where('name', $name)->exists() ? (int) $first() : 1;
            (clone $series)->upsert([['name' => $name, 'value' => $value]], ['name'], ['value' => DB::raw('shop_number_series.value + 1')]);

            return (int) (clone $series)->where('name', $name)->value('value');
        });
    }

    /**
     * @description Number of a document of a year: "PO-2026-0001".
     * @param string $prefix Prefix of the documents.
     * @param string $year Year of the installation.
     * @return string
     */
    public static function yearly(string $prefix, string $year): string
    {
        return "{$prefix}-{$year}-" . str_pad((string) self::next("{$prefix}{$year}"), 4, '0', STR_PAD_LEFT);
    }
}
