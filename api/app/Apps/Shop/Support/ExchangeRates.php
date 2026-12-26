<?php

/**
 * @file ExchangeRates.php
 * @path app/Apps/Shop/Support/ExchangeRates.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Rates to CZK for documents in another currency: the daily rate of the Czech National Bank.
 * @note Section 4(8) of the Czech VAT Act: the rate of the bank valid on the day the tax is due. A correction uses the rate
 *   of the document it corrects (Section 42), see Invoicing.
 * @note The list comes out about 14:30 on working days; before it, at weekends and on holidays the bank gives the last one.
 * @dependencies Laravel HTTP client, shop_exchange_rates, InvoiceSettings, Currencies
 */

namespace App\Apps\Shop\Support;

use App\Support\Time\AppTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class ExchangeRates
{
    /** @var string */
    public const HOME = 'CZK';
    /** @var string Where the rate comes from (stored with the document, InvoiceMoney). */
    public const CNB = 'cnb';

    /** @var string Public list of the bank; the only address the class ever calls. */
    private const URL = 'https://www.cnb.cz/cs/financni-trhy/devizovy-trh/kurzy-devizoveho-trhu/kurzy-devizoveho-trhu/denni_kurz.txt';

    /** @var int The longest time without a new list (Christmas, Easter) - an older one means a mistake. */
    private const MAX_AGE_DAYS = 7;

    /** @var int Minutes between two questions about a list that is not out yet. */
    private const ASK_AGAIN = 30;

    /**
     * @description The rate for a day, from what is stored. Asks nobody: a customer must not wait for the bank.
     * @param string $currency Currency of the document.
     * @param Carbon $day Day of the payment or of the supply.
     * @return array{rate: float, published: string, source: string}|null Null = it is not known.
     */
    public static function for(string $currency, Carbon $day): ?array
    {
        $row = DB::table('shop_exchange_rates')->where('day', self::localDay($day))->where('currency', $currency)->first();

        return $row ? ['rate' => (float) $row->rate, 'published' => substr((string) $row->published, 0, 10), 'source' => self::CNB] : null;
    }

    /**
     * @description Keeps the rate of today ready (the scheduler): the last list of the bank, replaced by the one of today once it is out.
     * @return void
     */
    public static function refresh(): void
    {
        if (self::foreign() === [] || !InvoiceSettings::current()->isAutomatic()) {
            return;
        }
        $today = self::localDay(now());
        $row = DB::table('shop_exchange_rates')->where('day', $today)->first();
        $isFinal = $row && (substr((string) $row->published, 0, 10) === $today || Carbon::parse($today)->isWeekend());
        if (!$isFinal && (!$row || Carbon::parse($row->updated_at)->lte(now()->subMinutes(self::ASK_AGAIN)))) {
            self::load(now());
        }
    }

    /** @description Currencies of the shop other than CZK. @return array<int, string> */
    public static function foreign(): array
    {
        return array_values(array_diff(Currencies::shown(), [self::HOME]));
    }

    /**
     * @description Loads the list valid for a day and stores it. A failure is reported; the documents wait.
     * @param Carbon $day Day.
     * @return bool False = the bank did not answer, or not with a list.
     */
    public static function load(Carbon $day): bool
    {
        $day = self::localDay($day);
        try {
            $answer = Http::connectTimeout(5)->timeout(10)->withOptions(['allow_redirects' => false])->get(self::URL, ['date' => Carbon::parse($day)->format('d.m.Y')])->throw()->body();
            ['published' => $published, 'rates' => $rates] = self::parse($answer);
            if ($published > $day || Carbon::parse($published)->diffInDays(Carbon::parse($day)) > self::MAX_AGE_DAYS) {
                throw new RuntimeException("The list of {$published} is not valid for {$day}.");
            }
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
        $row = ['day' => $day, 'published' => $published, 'created_at' => now(), 'updated_at' => now()];
        DB::table('shop_exchange_rates')->upsert(
            array_map(fn (string $currency) => $row + ['currency' => $currency, 'rate' => $rates[$currency]], array_keys($rates)), ['day', 'currency'], ['published', 'rate', 'updated_at']
        );

        return true;
    }

    /**
     * @description Reads the list: "23.12.2026 #246", a line of headings, then "EMU|euro|1|EUR|24,470".
     * @param string $text Answer of the bank.
     * @return array{published: string, rates: array<string, float>} CZK for one unit, only the currencies the shop supports.
     */
    private static function parse(string $text): array
    {
        $lines = preg_split('/\R/', trim(substr($text, 0, 20_000)));
        if (!preg_match('/^(\d{2})\.(\d{2})\.(\d{4}) #\d+$/', trim($lines[0]), $date)) {
            throw new RuntimeException('The answer is not a list of rates.');
        }
        $rates = [];
        foreach (array_slice($lines, 2) as $line) {
            $cells = explode('|', $line);
            $rate = (float) str_replace(',', '.', $cells[4] ?? '');
            if (count($cells) === 5 && in_array($cells[3], Currencies::SUPPORTED, true) && (int) $cells[2] > 0 && $rate > 0) {
                $rates[$cells[3]] = round($rate / (int) $cells[2], 6);
            }
        }

        return $rates ? ['published' => "{$date[3]}-{$date[2]}-{$date[1]}", 'rates' => $rates] : throw new RuntimeException('The list has no rates.');
    }

    /** @description Day of the installation. */
    private static function localDay(Carbon $day): string
    {
        return AppTime::display($day, 'Y-m-d');
    }
}
