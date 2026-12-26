<?php

/**
 * @file ProductTable.php
 * @path app/Apps/Shop/Support/ProductTable.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The table of the goods as a file: headings in Czech and English, cells the way Excel writes them, and reading of what comes back from it.
 * @dependencies Refusal
 */

namespace App\Apps\Shop\Support;

use Illuminate\Http\UploadedFile;

final class ProductTable
{
    /** @var int The most rows of a file. */
    public const MAX_ROWS = 5000;

    /** @var array<string, array{0: string, 1: string}> Column => heading in Czech and in English; prices have the currency in it. */
    private const HEADINGS = [
        'product_id' => ['ID produktu', 'Product ID'], 'variant_id' => ['ID varianty', 'Variant ID'], 'name' => ['Název', 'Name'], 'variant' => ['Varianta', 'Variant'], 'sku' => ['SKU', 'SKU'], 'ean' => ['EAN', 'EAN'],
        'category' => ['Kategorie', 'Category'], 'manufacturer' => ['Výrobce', 'Manufacturer'], 'supplier' => ['Dodavatel', 'Supplier'], 'vat_rate' => ['DPH %', 'VAT %'], 'cost_price' => ['Nákupní cena EUR', 'Purchase price EUR'],
        'stock' => ['Kusy', 'Pieces'], 'stock_exported' => ['Kusy při exportu', 'Pieces at the export'], 'warning_level' => ['Upozornit při kusech', 'Warn at pieces'], 'weight' => ['Váha kg', 'Weight kg'],
        'active' => ['V prodeji', 'On sale'], 'short_description' => ['Krátký popis', 'Short description'], 'description' => ['Popis', 'Description'],
    ];

    /**
     * @description Heading of a column.
     * @param string $column Column.
     * @param string $lang cz | en.
     * @return string
     */
    public static function heading(string $column, string $lang): string
    {
        $names = str_starts_with($column, 'price_') ? ['Cena ' . substr($column, 6), 'Price ' . substr($column, 6)] : self::HEADINGS[$column];

        return $names[$lang === 'cz' ? 0 : 1];
    }

    /**
     * @description A value as a cell.
     * @param string $column Column.
     * @param mixed $value Value.
     * @param string $lang cz | en.
     * @return string
     */
    public static function cell(string $column, mixed $value, string $lang): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $lang === 'cz' ? ($value ? 'ano' : 'ne') : ($value ? 'yes' : 'no');
        }
        if (is_float($value)) {
            return str_replace('.', ',', (string) round($value, 4));
        }
        $text = (string) $value;
        if (in_array($column, ['sku', 'ean'], true) && preg_match('/^(0\d+|\d{9,})$/', $text)) {
            return "=\"{$text}\""; // Excel would show a long code as 8,59E+12 and drop zeros at the start.
        }

        // Nothing typed by a person may run as a formula.
        return is_string($value) && preg_match('/^[=+\-@\t\r]/', $text) ? "'" . $text : $text;
    }

    /**
     * @description Writes a line.
     * @param resource $out File.
     * @param array<int, string> $cells Cells.
     * @return void
     */
    public static function write($out, array $cells): void
    {
        fputcsv($out, $cells, ';', '"', '');
    }

    /**
     * @description Reads an uploaded table: UTF-8 or the Windows encoding of Excel; semicolons, commas or tabs.
     * @param UploadedFile $file File.
     * @param array<int, string> $columns Columns the account may change.
     * @return array{rows: array<int, array<string, string>>, ignored: array<int, string>} Rows by the number of the line, headings that were left out.
     * @throws \Illuminate\Validation\ValidationException SHOP_IMPORT_FILE, SHOP_IMPORT_COLUMNS, SHOP_IMPORT_ROWS.
     */
    public static function read(UploadedFile $file, array $columns): array
    {
        $text = (string) file_get_contents($file->getRealPath());
        if (trim($text) === '' || str_contains($text, "\0") || str_starts_with($text, 'PK')) {
            throw Refusal::because('SHOP_IMPORT_FILE', 'file', 'The file is not a table in CSV.');
        }
        $text = str_starts_with($text, "\u{FEFF}") ? substr($text, 3) : $text;
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = (string) iconv('WINDOWS-1250', 'UTF-8//IGNORE', $text);
        }
        $first = strtok($text, "\r\n") ?: '';
        $counts = array_map(fn (string $mark) => substr_count($first, $mark), [';' => ';', ',' => ',', "\t" => "\t"]);
        $mark = array_search(max($counts), $counts, true);

        $in = fopen('php://temp', 'r+');
        fwrite($in, $text);
        rewind($in);
        $headings = array_map(fn ($heading) => trim((string) $heading), fgetcsv($in, null, $mark, '"', '') ?: []);
        $known = self::byHeading($columns);
        $places = $ignored = [];
        foreach ($headings as $place => $heading) {
            $column = $known[mb_strtolower($heading)] ?? null;
            if ($column !== null && !in_array($column, $places, true)) {
                $places[$place] = $column;
            } elseif ($heading !== '') {
                $ignored[] = mb_substr($heading, 0, 60);
            }
        }
        if (!array_intersect(['product_id', 'variant_id', 'sku', 'name'], $places)) {
            throw Refusal::because('SHOP_IMPORT_COLUMNS', 'file', 'The first line has no known headings.');
        }
        $rows = [];
        for ($line = 2; ($cells = fgetcsv($in, null, $mark, '"', '')) !== false; $line++) {
            $row = [];
            foreach ($places as $place => $column) {
                $row[$column] = self::plain((string) ($cells[$place] ?? ''));
            }
            if (implode('', $row) !== '') {
                $rows[$line] = $row;
            }
            if (count($rows) > self::MAX_ROWS) {
                throw Refusal::because('SHOP_IMPORT_ROWS', 'file', 'The file has too many rows.', ['limit' => self::MAX_ROWS]);
            }
        }

        return $rows ? ['rows' => $rows, 'ignored' => array_slice($ignored, 0, 20)] : throw Refusal::because('SHOP_IMPORT_FILE', 'file', 'The file has no rows.');
    }

    /** @description "1 234" => 1234; null = not a whole number from zero up. */
    public static function whole(string $cell): ?int
    {
        $value = self::decimal($cell);

        return $value !== null && $value === floor($value) && $value < 1e15 ? (int) $value : null;
    }

    /** @description "1 234,50" and "1234.5" => 1234.5; null = not a number from zero up. */
    public static function decimal(string $cell): ?float
    {
        $plain = str_replace(',', '.', preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $cell));

        return preg_match('/^\d+(\.\d+)?$/', $plain) ? (float) $plain : null;
    }

    /** @description ano / ne in both languages; null = something else. */
    public static function yes(string $cell): ?bool
    {
        return ['ano' => true, 'yes' => true, '1' => true, 'true' => true, 'pravda' => true, 'ne' => false, 'no' => false, '0' => false, 'false' => false, 'nepravda' => false][mb_strtolower($cell)] ?? null;
    }

    /** @description A cell without what cell() and Excel put around it. */
    private static function plain(string $cell): string
    {
        $cell = trim($cell);
        if (preg_match('/^="(.*)"$/s', $cell, $code)) {
            return trim($code[1]);
        }

        return preg_match("/^'[=+\\-@\t\r]/", $cell) ? substr($cell, 1) : $cell;
    }

    /** @description Columns by their headings in both languages, in small letters. @param array<int, string> $columns @return array<string, string> */
    private static function byHeading(array $columns): array
    {
        $known = [];
        foreach ($columns as $column) {
            foreach (['cz', 'en'] as $lang) {
                $known[mb_strtolower(self::heading($column, $lang))] = $column;
            }
        }

        return $known;
    }
}
