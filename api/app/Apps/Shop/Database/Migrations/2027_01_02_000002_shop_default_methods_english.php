<?php

/**
 * @file 2027_01_02_000002_shop_default_methods_english.php
 * @path app/Apps/Shop/Database/Migrations/2027_01_02_000002_shop_default_methods_english.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description English names and descriptions of the payment and shipping methods that came with the e-shop.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @description Tables of the methods and the files of their default texts. */
    private const FILES = ['shop_payment_methods' => 'shop_payment_methods', 'shop_shipping_methods' => 'shop_shipping_methods'];

    /**
     * @description Adds the English text only where the Czech one is still the default one and no English text exists.
     * @return void
     */
    public function up(): void
    {
        foreach (self::FILES as $table => $file) {
            foreach (require dirname(__DIR__) . "/Seeders/data/{$file}.php" as $method) {
                $row = DB::table($table)->where('code', $method['code'])->first(['id', 'name', 'description', 'translations']);
                if (!$row) {
                    continue;
                }
                $texts = $before = json_decode((string) $row->translations, true) ?: [];
                foreach ($method['translations'] as $field => $text) {
                    if (trim((string) $row->{$field}) === $method[$field] && trim((string) ($texts[$field]['en'] ?? '')) === '') {
                        $texts[$field] = ['en' => $text['en']] + ($texts[$field] ?? []);
                    }
                }
                if ($texts !== $before) {
                    DB::table($table)->where('id', $row->id)->update(['translations' => json_encode($texts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                }
            }
        }
    }

    /**
     * @description Nothing to take back - it cannot be told from the texts of the administrator, and an unused text is harmless.
     * @return void
     */
    public function down(): void
    {
    }
};
