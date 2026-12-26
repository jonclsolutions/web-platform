<?php

/**
 * @file 2026_12_27_000002_shop_attributes.php
 * @path app/Apps/Shop/Database/Migrations/2026_12_27_000002_shop_attributes.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description List of the attributes of the variants (colour, size) and their values. The texts typed at the variants become values of the list - "Barva" and "barva" one attribute.
 * @dependencies Authorship, shop_product_variants
 */

use App\Support\Audit\Authorship;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /** @description Typed texts before. */
    private const OLD = ['attribute_1_name' => 50, 'attribute_1_value' => 100, 'attribute_2_name' => 50, 'attribute_2_value' => 100];

    /**
     * @description Creates the list, moves the typed texts with their translations into it and drops their columns.
     * @return void
     */
    public function up(): void
    {
        Schema::create('shop_attributes', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 50);
            $table->mediumText('translations')->nullable()->comment('JSON: field => language => text');
            Authorship::columns($table);
            $table->timestamps();
        });
        Schema::create('shop_attribute_values', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('attribute_id');
            $table->string('name', 100);
            $table->mediumText('translations')->nullable()->comment('JSON: field => language => text');
            $table->unsignedInteger('sort_order')->default(0);
            Authorship::columns($table);
            $table->timestamps();
            $table->foreign('attribute_id')->references('id')->on('shop_attributes')->cascadeOnDelete();
        });
        Schema::table('shop_product_variants', function (Blueprint $table) {
            foreach ([1, 2, 3] as $n) {
                $table->unsignedInteger("attribute_value_{$n}_id")->nullable();
                $table->foreign("attribute_value_{$n}_id")->references('id')->on('shop_attribute_values')->restrictOnDelete();
            }
        });
        $this->moveTexts();
        Schema::table('shop_product_variants', fn (Blueprint $table) => $table->dropColumn(array_keys(self::OLD)));
    }

    /**
     * @description Typed columns back with the first two values; the third one is lost.
     * @return void
     */
    public function down(): void
    {
        Schema::table('shop_product_variants', function (Blueprint $table) {
            foreach (self::OLD as $column => $length) {
                $table->string($column, $length)->nullable();
            }
        });
        $values = DB::table('shop_attribute_values as v')->join('shop_attributes as a', 'a.id', '=', 'v.attribute_id')->get(['v.id', 'v.name as value', 'a.name'])->keyBy('id');
        foreach (DB::table('shop_product_variants')->get(['id', 'attribute_value_1_id', 'attribute_value_2_id']) as $row) {
            $texts = [];
            foreach ([1, 2] as $n) {
                $value = $values->get($row->{"attribute_value_{$n}_id"});
                $texts += ["attribute_{$n}_name" => $value?->name, "attribute_{$n}_value" => $value?->value];
            }
            DB::table('shop_product_variants')->where('id', $row->id)->update($texts);
        }
        foreach ([1, 2, 3] as $n) {
            Schema::table('shop_product_variants', fn (Blueprint $table) => $table->dropForeign(["attribute_value_{$n}_id"]));
            Schema::table('shop_product_variants', fn (Blueprint $table) => $table->dropColumn("attribute_value_{$n}_id"));
        }
        Schema::dropIfExists('shop_attribute_values');
        Schema::dropIfExists('shop_attributes');
    }

    /**
     * @description Every pair name + value becomes a value of the list, whatever its letter case, accents and spaces. A half of a pair says
     *   nothing about the goods and is left out. Translations are taken from the first variant that has them.
     * @return void
     */
    private function moveTexts(): void
    {
        $key = fn (string $text) => mb_strtolower(Str::ascii($text)) ?: mb_strtolower($text);
        $json = fn (array $texts) => $texts ? json_encode(['name' => $texts], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        $list = [];
        foreach (DB::table('shop_product_variants')->orderBy('id')->get(['id', 'translations', ...array_keys(self::OLD)]) as $row) {
            $translations = json_decode((string) $row->translations, true) ?: [];
            $ids = [];
            foreach ([1, 2] as $n) {
                [$name, $value] = [Str::squish((string) $row->{"attribute_{$n}_name"}), Str::squish((string) $row->{"attribute_{$n}_value"})];
                if ($name === '' || $value === '') {
                    continue;
                }
                $attribute = &$list[$key($name)];
                $attribute ??= ['id' => DB::table('shop_attributes')->insertGetId(['name' => $name, 'created_at' => now(), 'updated_at' => now()]), 'texts' => [], 'values' => []];
                $attribute['texts'] += array_filter($translations["attribute_{$n}_name"] ?? []);
                $stored = &$attribute['values'][$key($value)];
                $stored ??= ['id' => DB::table('shop_attribute_values')->insertGetId([
                    'attribute_id' => $attribute['id'], 'name' => $value, 'sort_order' => count($attribute['values']), 'created_at' => now(), 'updated_at' => now(),
                ]), 'texts' => []];
                $stored['texts'] += array_filter($translations["attribute_{$n}_value"] ?? []);
                $ids[$attribute['id']] ??= $stored['id'];
                unset($attribute, $stored);
            }
            $rest = array_diff_key($translations, self::OLD);
            DB::table('shop_product_variants')->where('id', $row->id)->update([
                'attribute_value_1_id' => array_values($ids)[0] ?? null, 'attribute_value_2_id' => array_values($ids)[1] ?? null,
                'translations' => $rest ? json_encode($rest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            ]);
        }
        foreach ($list as $attribute) {
            DB::table('shop_attributes')->where('id', $attribute['id'])->update(['translations' => $json($attribute['texts'])]);
            foreach ($attribute['values'] as $value) {
                DB::table('shop_attribute_values')->where('id', $value['id'])->update(['translations' => $json($value['texts'])]);
            }
        }
    }
};
