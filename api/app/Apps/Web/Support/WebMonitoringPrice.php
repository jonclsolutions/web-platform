<?php

/**
 * @file WebMonitoringPrice.php
 * @path app/Apps/Web/Support/WebMonitoringPrice.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The price of the monitoring and maintenance changed from CZK 302.50 (250 without VAT)
 *   to CZK 300 per month incl. VAT. Replaces the former price in every text of the website of an
 *   installation - ALSO in the texts edited in the administration, which `translations:sync` and
 *   WebTextUpdate leave as they are: the translations of the web (all languages) and the content
 *   in the database (every `*_i18n` column of the `web_*` tables).
 * @usage In a data migration: `WebMonitoringPrice::run()`.
 * @note Only the amount changes, the rest of a text stays. The amount without VAT beside it is left
 *   out (it would be 247.93). `updated_at` is not touched. Running it again changes nothing.
 * @dependencies storage/app/public/translations/web/*.json
 */

namespace App\Apps\Web\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class WebMonitoringPrice
{
    /** @description A space or a non-breaking space. */
    private const GAP = '[ \x{00a0}]';

    /** @description The former amount incl. VAT, not a part of a longer number. */
    private const GROSS = '(?<![\d,.])(?<!\d[ \x{00a0}])302[,.]50(?!\d)';

    /** @description Words after an amount that say it is without VAT (languages of the website). */
    private const NET = '(?:bez DPH|excl\. VAT|excluding VAT|ohne MwSt\.|HT|netto)';

    /**
     * @description Replaces the price in the translations and in the database.
     * @return array{files: int, rows: int} Changed language files and database values.
     */
    public static function run(): array
    {
        $result = ['files' => self::files(), 'rows' => self::rows()];
        if (!app()->runningUnitTests()) {
            echo "  Monitoring price: {$result['files']} language files, {$result['rows']} texts in the database\n";
        }

        return $result;
    }

    /**
     * @description The new price in one text.
     * @param string $text Text of the website.
     * @return string
     */
    public static function text(string $text): string
    {
        if (!preg_match('/' . self::GROSS . '/u', $text)) {
            return $text;
        }
        $gap = self::GAP;
        $gross = self::GROSS;
        $net = self::NET;
        $currency = '(?:Kč|CZK)';
        $rules = [
            // "250 Kč měsíčně bez DPH (302,50 Kč s DPH)" -> "300 Kč měsíčně s DPH"
            "/250({$gap}{$currency}[^()]{0,40}?)(?:{$gap}{$net})?{$gap}\\({$gross}{$gap}{$currency}([^)]*)\\)/u" => '300$1$2',
            "/({$currency}{$gap})250([^()]{0,40}?)(?:{$gap}{$net})?{$gap}\\({$currency}{$gap}{$gross}([^)]*)\\)/u" => '${1}300$2$3',
            // "302,50 Kč měsíčně s DPH (250 Kč bez DPH)" -> without the bracket
            "/({$gross}[^()]{0,60}?){$gap}\\((?:{$currency}{$gap})?250(?!\\d)[^)]*\\)/u" => '$1',
            "/{$gross}/u" => '300',
        ];

        return (string) preg_replace(array_keys($rules), array_values($rules), $text);
    }

    /**
     * @description The new price in every text of a structure; a separate note with the amount
     *   without VAT beside the price (`value` / `note` of the services) is left out.
     * @param array<array-key, mixed> $data Texts.
     * @return array<array-key, mixed>
     */
    private static function texts(array $data): array
    {
        $changed = false;
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::texts($value);
            } elseif (is_string($value)) {
                $data[$key] = self::text($value);
                $changed = $changed || $data[$key] !== $value;
            }
        }
        if ($changed && isset($data['value']) && is_string($data['note'] ?? null)
            && preg_match('/(?<!\d)250(?!\d).*' . self::NET . '/u', $data['note'])) {
            unset($data['note']);
        }

        return $data;
    }

    /**
     * @description Language files of the web on this installation.
     * @return int Changed files.
     */
    private static function files(): int
    {
        $count = 0;
        foreach (glob(storage_path('app/public/translations/web') . '/*.json') ?: [] as $path) {
            $data = json_decode((string) file_get_contents($path), true);
            if (!is_array($data)) {
                continue;
            }
            $new = self::texts($data);
            if ($new !== $data) {
                // Same format as the admin writes the files (TranslationController).
                file_put_contents($path, json_encode($new, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
                $count++;
            }
        }

        return $count;
    }

    /**
     * @description Content of the website in the database.
     * @return int Changed values.
     */
    private static function rows(): int
    {
        $count = 0;
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (!str_starts_with($table, 'web_')) {
                continue;
            }
            $columns = array_filter(Schema::getColumnListing($table), fn (string $column) => str_ends_with($column, '_i18n'));
            foreach ($columns as $column) {
                foreach (DB::table($table)->whereNotNull($column)->get(['id', $column]) as $row) {
                    $texts = json_decode((string) $row->{$column}, true);
                    $new = is_array($texts) ? self::texts($texts) : $texts;
                    if ($new !== $texts) {
                        DB::table($table)->where('id', $row->id)->update([$column => json_encode($new, JSON_UNESCAPED_UNICODE)]);
                        $count++;
                    }
                }
            }
        }

        return $count;
    }
}
