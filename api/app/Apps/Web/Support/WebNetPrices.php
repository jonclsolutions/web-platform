<?php

/**
 * @file WebNetPrices.php
 * @path app/Apps/Web/Support/WebNetPrices.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The Services page shows prices only incl. VAT. Leaves the amounts without VAT out of
 *   its texts on an installation - ALSO of the texts edited in the administration, which
 *   `translations:sync` leaves as they are: "9 999 Kč bez DPH (12 099 Kč s DPH)" becomes
 *   "12 099 Kč s DPH", a note under a price with only the amount without VAT disappears.
 * @usage In a data migration: `WebNetPrices::run()`.
 * @note Only `services.*` of the web, all languages; a price given ONLY without VAT stays (there is
 *   nothing to replace it with). Running it again changes nothing.
 * @dependencies storage/app/public/translations/web/*.json
 */

namespace App\Apps\Web\Support;

class WebNetPrices
{
    /** @description An amount with its currency on either side, e.g. "9 999 Kč", "CZK 9,999". */
    private const AMOUNT = '(?:\d[\d \x{00a0},.]*[ \x{00a0}](?:Kč|CZK)|CZK[ \x{00a0}]\d[\d,.]*\d)';

    /** @description Words that say an amount is without VAT (languages of the website). */
    private const NET = '(?:bez DPH|excl\. VAT|excluding VAT|ohne MwSt\.|HT|netto)';

    /**
     * @description Leaves the amounts without VAT out of the texts of the Services page.
     * @return int Changed language files.
     */
    public static function run(): int
    {
        $count = 0;
        foreach (glob(storage_path('app/public/translations/web') . '/*.json') ?: [] as $path) {
            $data = json_decode((string) file_get_contents($path), true);
            if (!is_array($data) || !is_array($data['services'] ?? null)) {
                continue;
            }
            $services = self::texts($data['services']);
            if ($services !== $data['services']) {
                $data['services'] = $services;
                // Same format as the admin writes the files (TranslationController).
                file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
                $count++;
            }
        }
        if (!app()->runningUnitTests()) {
            echo "  Prices without VAT on the Services page: {$count} language files changed\n";
        }

        return $count;
    }

    /**
     * @description One text without the amounts that are also given incl. VAT.
     * @param string $text Text of the page.
     * @return string
     */
    public static function text(string $text): string
    {
        $amount = self::AMOUNT;
        $net = self::NET;

        // "1 200 Kč ročně bez DPH (1 452 Kč s DPH)" -> "1 452 Kč ročně s DPH"
        return (string) preg_replace(
            "/{$amount}([^().]{0,30}?)[ \\x{00a0}]{$net}[ \\x{00a0}]\\(({$amount})([^)]*)\\)/u",
            '$2$1$3',
            $text
        );
    }

    /**
     * @description The texts of a structure; a note under a price that is only an amount without VAT is left out.
     * @param array<array-key, mixed> $data Texts.
     * @return array<array-key, mixed>
     */
    private static function texts(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::texts($value);
            } elseif (is_string($value)) {
                $data[$key] = self::text($value);
            }
        }
        if (isset($data['value']) && is_string($data['note'] ?? null)
            && preg_match('/^' . self::AMOUNT . '[ \x{00a0}]' . self::NET . '$/u', trim($data['note']))) {
            unset($data['note']);
        }

        return $data;
    }
}
