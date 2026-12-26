<?php
/**
 * @file HasUniqueSlug.php
 * @path app/Apps/Shop/Models/Concerns/HasUniqueSlug.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Address (`slug`) of a product or a category made from its name.
 */

namespace App\Apps\Shop\Models\Concerns;

use Illuminate\Support\Str;

/**
 * @description Trait of the shop models with a public address.
 */
trait HasUniqueSlug
{
    /**
     * @description Address made from a text ("Káva 250 g" -> "kava-250-g"), with a number when another record (also in the trash) has it.
     * @param string $text Name, or an address typed by the admin.
     * @param int|null $ignoreId The record itself.
     * @return string Empty when the text has no letter or digit.
     */
    public static function uniqueSlug(string $text, ?int $ignoreId = null): string
    {
        $base = Str::limit(Str::slug($text), 140, '');
        $taken = fn (string $slug) => static::withoutGlobalScopes()->where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
        for ($slug = $base, $n = 2; $slug !== '' && $taken($slug); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }
}
