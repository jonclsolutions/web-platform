<?php

/**
 * @file WordSearch.php
 * @path app/Apps/Shop/Support/WordSearch.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Search word by word: every typed word has to be found, in any order and each of them somewhere else ("red mug" finds
 *   "Mug red", "Nová Eva" the customer Eva Nová), and the common forms of a word for the visitors of the e-shop.
 * @dependencies Support\Database\Like.
 */

namespace App\Apps\Shop\Support;

use Closure;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * @description Conditions of a search.
 * @usage WordSearch::apply($query, $text, fn ($q, string $word) => $q->orWhereRaw(Like::sql('name'), [Like::pattern($word)]));
 */
final class WordSearch
{
    /** @description Most words of a search, the others are left out. */
    public const MAX_WORDS = 6;

    /** @var string[] Words that only join the others (Czech, Slovak, English): "triko pro děti" is looked for as "triko děti". */
    private const JOINING = [
        'a', 'i', 'k', 'ke', 'ku', 'na', 'do', 'od', 'ode', 'po', 'pro', 'pri', 'při', 'před', 's', 'se', 'so', 'v', 've', 'vo', 'z', 'ze', 'zo', 'u', 'o', 'bez', 'nebo', 'pre', 'alebo',
        'the', 'an', 'of', 'for', 'and', 'or', 'with', 'in', 'on', 'to', 'from',
    ];

    /**
     * @description Words of the typed text; joining words count only when there is nothing else. A capital letter alone stays (a size "S").
     * @param string $text Typed text.
     * @return array<int, string>
     */
    public static function words(string $text): array
    {
        $words = array_values(array_unique(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []));
        $said = array_values(array_filter($words, fn (string $word) => !in_array(mb_strlen($word) === 1 ? $word : mb_strtolower($word), self::JOINING, true)));

        return array_slice($said ?: $words, 0, self::MAX_WORDS);
    }

    /**
     * @description Beginnings of the other forms of a word, so that a visitor finds "Hrnek modrý" by "modré hrnky" and "Mug" by "mugs". No dictionary:
     *   the ending is cut off, a vowel that comes and goes in Czech (hrnek - hrnky) stands as any letter. Codes and short words have no other form.
     * @param string $word Typed word.
     * @param string $lang Language of the page.
     * @return array<int, string> LIKE patterns of the beginning of a word (`_` = any letter), [] = only the word itself.
     */
    public static function beginnings(string $word, string $lang): array
    {
        $word = mb_strtolower($word);
        if (mb_strlen($word) < 4 || !preg_match('/^\p{L}+$/u', $word)) {
            return [];
        }
        if (!in_array($lang, ['cz', 'sk'], true)) {
            return $lang === 'en' && preg_match('/^(.{3,}?)(es|s)$/u', $word, $parts) ? [$parts[1]] : [];
        }
        $stem = preg_replace('/(?<=.{3})(ého|ému|ými|ých|ým|ami|emi|ách|ech|ích|ům|em|ou|ej|[aáeéěiíoóuúůyý])$/u', '', $word);
        // hrnk(y) -> hrn_k = hrnek; hrnek -> hrnk = hrnky
        if (preg_match('/^(.+[^aáeéěiíoóuúůyý])([kclnrtv])$/u', $stem, $parts)) {
            return [$stem, "{$parts[1]}_{$parts[2]}"];
        }
        if (preg_match('/^(.+[^aáeéěiíoóuúůyý])e([kclnrtv])$/u', $stem, $parts)) {
            return [$stem, $parts[1] . $parts[2]];
        }

        return $stem === $word ? [] : [$stem];
    }

    /**
     * @description Adds the conditions to the query (AND between the words).
     * @param Builder $query Query.
     * @param string $text Typed text; an empty one changes nothing.
     * @param Closure(Builder, string): mixed $where Adds the places of one word (OR between them).
     * @return void
     */
    public static function apply(Builder $query, string $text, Closure $where): void
    {
        foreach (self::words($text) as $word) {
            $query->where(fn ($places) => $where($places, $word));
        }
    }
}
