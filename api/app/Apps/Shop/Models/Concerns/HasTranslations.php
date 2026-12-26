<?php

/**
 * @file HasTranslations.php
 * @path app/Apps/Shop/Models/Concerns/HasTranslations.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Texts of a record in the other languages of the e-shop: the column `translations` (field => language => text), the Czech texts
 *   stay in their own columns.
 * @usage The model has `public const TRANSLATED = ['name' => 200, 'description' => 5000]` (field => characters) and `MULTILINE` (fields that keep
 *   their line breaks).
 * @dependencies I18nText, ShopLanguage
 */

namespace App\Apps\Shop\Models\Concerns;

use App\Apps\Shop\Support\ShopLanguage;
use App\Support\I18n\I18nText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * @property array<string, array<string, string>>|null $translations Field => language => text.
 */
trait HasTranslations
{
    /** @description The column can be filled and is read as an array. */
    public function initializeHasTranslations(): void
    {
        $this->mergeFillable(['translations']);
        $this->mergeCasts(['translations' => 'array']);
    }

    /**
     * @description Stores only known fields and languages, cleaned (plain text, the length); null when nothing is left.
     * @param mixed $texts Field => language => text.
     * @return void
     */
    public function setTranslationsAttribute(mixed $texts): void
    {
        $clean = [];
        foreach (static::TRANSLATED as $field => $length) {
            $clean[$field] = I18nText::clean(is_array($texts) ? ($texts[$field] ?? null) : null, $length, in_array($field, static::MULTILINE, true), ShopLanguage::others());
        }
        $clean = array_filter($clean);
        $this->attributes['translations'] = $clean ? json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    }

    /**
     * @description A text in a language, the Czech one when it is not translated.
     * @param string $field One of TRANSLATED.
     * @param string|null $lang Language, null = Czech.
     * @return string|null
     */
    public function textIn(string $field, ?string $lang): ?string
    {
        $text = $lang === null || $lang === ShopLanguage::PRIMARY ? null : ($this->translations[$field][$lang] ?? null);

        return $text ?? $this->{$field};
    }

    /**
     * @description Validation rules of the texts in a request.
     * @param string $prefix Path of the field, e.g. "variants.*.translations".
     * @return array<string, mixed>
     */
    public static function translationRules(string $prefix = 'translations'): array
    {
        $rules = [$prefix => 'nullable|array:' . implode(',', array_keys(static::TRANSLATED))];
        foreach (static::TRANSLATED as $field => $length) {
            $rules["{$prefix}.{$field}"] = ['nullable', 'array', 'max:' . I18nText::MAX_LANGUAGES];
            $rules["{$prefix}.{$field}.*"] = ['nullable', 'string', "max:{$length}"];
        }

        return $rules;
    }

    /**
     * @description SQL of a translated text (NULL = not translated), for the search and the sorting.
     * @param string $field One of TRANSLATED.
     * @param string $lang Language of ShopLanguage::others().
     * @return string
     */
    public static function translationSql(string $field, string $lang): string
    {
        if (!isset(static::TRANSLATED[$field]) || !preg_match(I18nText::LANG_PATTERN, $lang)) {
            throw new \InvalidArgumentException('Unknown text or language.');
        }
        $table = (new static())->getTable();
        $sql = DB::connection()->getQueryGrammar()->wrap("{$table}.translations->{$field}->{$lang}");

        // The databases of the installations compare JSON texts by bytes - the search has to ignore the case and the accents.
        return DB::connection()->getDriverName() === 'sqlite' ? $sql : "CONVERT({$sql} USING utf8mb4) COLLATE utf8mb4_unicode_ci";
    }

    /**
     * @description Records with a Czech text that is not translated to at least one of the languages.
     * @param Builder $query Query.
     * @param array<int, string> $languages Languages.
     * @return Builder
     */
    public function scopeUntranslated(Builder $query, array $languages): Builder
    {
        $table = $this->getTable();

        return $query->where(function (Builder $q) use ($languages, $table): void {
            $q->whereRaw('1 = 0');
            foreach ($languages as $lang) {
                foreach (array_keys(static::TRANSLATED) as $field) {
                    $q->orWhereRaw("(COALESCE({$table}.{$field}, '') <> '' AND " . static::translationSql($field, $lang) . ' IS NULL)');
                }
            }
        });
    }

    /**
     * @description Removes the texts of a deleted language, also from the records in the trash.
     * @param string $code Language.
     * @return void
     */
    public static function forgetLanguage(string $code): void
    {
        static::query()->withoutGlobalScopes()->where('translations', 'like', '%"' . $code . '"%')->eachById(function (self $record) use ($code): void {
            $texts = array_filter(array_map(fn (array $byLanguage) => array_diff_key($byLanguage, [$code => true]), $record->translations ?? []));
            // Not through the model: the change of a language is not a change of the goods in their history.
            DB::table($record->getTable())->where('id', $record->getKey())->update(['translations' => $texts ? json_encode($texts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null]);
        });
    }
}
