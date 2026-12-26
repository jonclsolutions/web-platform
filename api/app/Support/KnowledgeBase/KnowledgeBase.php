<?php
/**
 * @file KnowledgeBase.php
 * @path app/Support/KnowledgeBase/KnowledgeBase.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The internal manual of the administration (Knowledge Base) - content kept in JSON
 * files OUTSIDE the public folder (resources/knowledge-base for the core, Resources/knowledge-base
 * of every registered application, AppManifest::knowledgeBasePath(), merged here), delivered only
 * to signed-in users and only the parts each one may see:
 *   - structure.json - language neutral: pages (id, menu group, order, `permission`) and the
 *     permissions of single sections (`sections`: section key => permission), plus `devNote`
 *     (developer note, never sent);
 *   - {lang}.json (cz.json, en.json, ...) - texts of the pages: navLabel, header, sections
 *     (optional `key`, `heading`, `blocks`).
 * Access follows the existing permissions: a page needs the permission of the admin page it
 * describes, a section (e.g. editing / deleting accounts) the permission of that action. A
 * permission is one key or several separated by `|` (any of them), `sysadmin` = only the
 * sysadmin role, null = every signed-in user. The sysadmin sees everything.
 * @note Editing the manual = editing the JSON files (git diff, review, deploy) - the content is
 *   part of the released product, not user data. A page missing in a language falls back to
 *   English, then Czech.
 * @dependencies App\Models\User (roles, effective permissions), AppRegistry, CorePages
 */

namespace App\Support\KnowledgeBase;

use App\Models\User;
use App\Support\Apps\AppRegistry;
use App\Support\CorePages;
use RuntimeException;

class KnowledgeBase
{
    /** @description Folder of the JSON files. */
    public const DIRECTORY = 'knowledge-base';

    /** @description Role that sees every page and section. */
    private const SYSADMIN_ROLE_NAME = 'sysadmin';

    /** @description Fallback languages of a page missing in the requested language. */
    private const FALLBACK_LANGUAGES = ['en', 'cz'];

    /** @var array<string, array<string, mixed>> Decoded files of this request. */
    private array $files = [];

    private readonly bool $isSysadmin;

    /** @var array<int, string> Effective permissions of the user. */
    private readonly array $permissions;

    /**
     * @param User $user Signed-in user the content is filtered for.
     */
    public function __construct(User $user)
    {
        $this->isSysadmin = $user->roles()->where('role_name', self::SYSADMIN_ROLE_NAME)->exists();
        $this->permissions = $user->permissions ?? [];
    }

    /**
     * @description Menu of the pages the user may open, each with its chapters: the visible
     *   sections that have a heading, `anchor` = position of the section in the `sections` of
     *   page() (the admin renders section N with the id `kb-s-N` and jumps to it).
     * @param string $lang Requested language code.
     * @return array<int, array{id: string, group: string, order: int, label: string,
     *   sections: array<int, array{anchor: int, heading: string}>}>
     */
    public function menu(string $lang): array
    {
        $menu = [];
        foreach ($this->structure()['pages'] as $page) {
            $texts = $this->texts($page['id'], $lang);
            if ($texts === null || !$this->allows($page['permission'] ?? null)) {
                continue;
            }
            $chapters = [];
            foreach ($this->visibleSections($page, $texts) as $anchor => $section) {
                if (($section['heading'] ?? '') !== '') {
                    $chapters[] = ['anchor' => $anchor, 'heading' => (string) $section['heading']];
                }
            }
            $menu[] = [
                'id'       => $page['id'],
                'group'    => $page['group'],
                'order'    => (int) $page['order'],
                'label'    => (string) ($texts['navLabel'] ?? $page['id']),
                'sections' => $chapters,
            ];
        }

        return $menu;
    }

    /**
     * @description One page with only the sections the user may see.
     * @param string $id Page id.
     * @param string $lang Requested language code.
     * @return array<string, mixed>|null The page; null when it does not exist or is not allowed.
     */
    public function page(string $id, string $lang): ?array
    {
        $page = collect($this->structure()['pages'])->firstWhere('id', $id);
        if ($page === null || !$this->allows($page['permission'] ?? null)) {
            return null;
        }
        $texts = $this->texts($id, $lang);
        if ($texts === null) {
            return null;
        }

        $sections = $this->visibleSections($page, $texts);

        return [
            'id'       => $id,
            'group'    => $page['group'],
            'order'    => (int) $page['order'],
            'navLabel' => (string) ($texts['navLabel'] ?? $id),
            'header'   => (string) ($texts['header'] ?? ''),
            'sections' => $sections,
        ];
    }

    /**
     * @description Full-text search over the pages and sections the user may see, in the requested
     *   language (with the same fallback as page()): every word of the query (at least 2
     *   characters) must begin a word of the section in some form - case and diacritics do not
     *   matter and the endings of the words are left out (stem(): "jazyků" finds "jazyky",
     *   "zákazníci" finds "zákazník", "log" does not find "catalog"). A page whose title holds the words ranks first, then a section whose heading
     *   does; at most MAX_PER_PAGE sections of one page.
     * @param string $query What the user typed (at most MAX_QUERY characters are used).
     * @param string $lang Requested language code.
     * @param int $limit Most results.
     * @return array<int, array{page: string, page_label: string, anchor: int|null, heading: string,
     *   snippet: string, highlights: array<int, array{0: int, 1: int}>}> `anchor` = index of the
     *   section (kb-s-N), null = the top of the page; `highlights` = [start, length] of the found
     *   words in `snippet` (characters).
     */
    public function search(string $query, string $lang, int $limit = 20): array
    {
        $stems = self::queryStems($query);
        if ($stems === []) {
            return [];
        }
        $has = fn (string $text) => array_filter($stems, fn (string $stem) => !self::hasWordStart($text, $stem)) === [];
        $results = [];
        foreach ($this->structure()['pages'] as $page) {
            $texts = $this->texts($page['id'], $lang);
            if ($texts === null || !$this->allows($page['permission'] ?? null)) {
                continue;
            }
            $label = (string) ($texts['navLabel'] ?? $page['id']);
            $header = (string) ($texts['header'] ?? '');
            // the page itself is about the words (its menu label / title)
            $pageRank = $has(self::normalize($label)) ? 1000 : ($has(self::normalize($header)) ? 300 : 0);
            $found = [];
            foreach ($this->visibleSections($page, $texts) as $anchor => $section) {
                $heading = (string) ($section['heading'] ?? '');
                $body = self::sectionText($section);
                if (!$has(self::normalize($label . ' ' . $header . ' ' . $heading . ' ' . $body))) {
                    continue;
                }
                [$snippet, $highlights] = self::snippet($body !== '' ? $body : $heading, $stems);
                $headingHits = count(array_filter($stems, fn (string $stem) => self::hasWordStart(self::normalize($heading), $stem)));
                $found[] = [
                    'page'       => $page['id'],
                    'page_label' => $label,
                    'anchor'     => $anchor === 0 && $heading === '' ? null : $anchor,
                    'heading'    => $heading,
                    'snippet'    => $snippet,
                    'highlights' => $highlights,
                    'rank'       => $pageRank + $headingHits * 10 + min(count($highlights), 9),
                ];
            }
            usort($found, fn (array $a, array $b) => $b['rank'] <=> $a['rank']);
            array_push($results, ...array_slice($found, 0, self::MAX_PER_PAGE));
        }
        usort($results, fn (array $a, array $b) => $b['rank'] <=> $a['rank']);

        return array_map(function (array $result) {
            unset($result['rank']);
            return $result;
        }, array_slice($results, 0, $limit));
    }

    /** @description Most sections of one page among the results (the others stay on the page). */
    private const MAX_PER_PAGE = 3;

    /** @description Shortest stem (characters) - a shorter word is searched as typed. */
    private const MIN_STEM = 3;

    /**
     * @description Endings left out of a word (normalized, longest first): Czech case and number
     *   endings and the English plural - "jazyky", "jazyků", "jazykem" → "jazyk".
     */
    private const ENDINGS = ['atech', 'atum', 'etem', 'ovi', 'ove', 'ich', 'ych', 'ymi', 'ami', 'emi', 'ech', 'ach',
        'imi', 'ies', 'um', 'em', 'om', 'ou', 'am', 'ym', 'im', 'ek', 'es', 'a', 'e', 'i', 'o', 'u', 'y', 's'];

    /**
     * @description Stem of a normalized word: the ending left out (ENDINGS) when MIN_STEM
     *   characters stay; a consonant that changes before -i / -e (c/k, z/h, r/ř, s/ch …) is left
     *   out too, so both forms match ("zakaznici" → "zakazni" finds "zakaznik").
     * @param string $word Normalized word.
     * @return string
     */
    public static function stem(string $word): string
    {
        if (mb_strlen($word) <= self::MIN_STEM) {
            return $word;
        }
        foreach (self::ENDINGS as $ending) {
            if (str_ends_with($word, $ending) && mb_strlen($word) - strlen($ending) >= self::MIN_STEM) {
                $stem = substr($word, 0, -strlen($ending));
                if (in_array($ending, ['i', 'e', 'ich', 'ech', 'imi', 'em'], true) && preg_match('/[czrs]$/', $stem) && mb_strlen($stem) > self::MIN_STEM) {
                    $stem = substr($stem, 0, -1);
                }
                return $stem;
            }
        }

        return $word;
    }

    /**
     * @description Whether a stem begins a word of a normalized text.
     * @param string $text Normalized text.
     * @param string $stem Stem.
     * @return bool
     */
    public static function hasWordStart(string $text, string $stem): bool
    {
        return self::wordStarts($text, $stem) !== [];
    }

    /**
     * @description Positions (characters) where a stem begins a word of a normalized text.
     * @param string $text Normalized text.
     * @param string $stem Stem.
     * @return array<int, int>
     */
    private static function wordStarts(string $text, string $stem): array
    {
        if ($stem === '' || !preg_match_all('/(?<![\p{L}\p{N}])' . preg_quote($stem, '/') . '/u', $text, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        return array_map(fn (array $match) => mb_strlen(substr($text, 0, $match[1])), $matches[0]);
    }

    /**
     * @description Stems of the words of a query (queryWords() → stem()), each once.
     * @param string $query Query.
     * @return array<int, string>
     */
    public static function queryStems(string $query): array
    {
        return array_values(array_unique(array_map(fn (string $word) => self::stem($word), self::queryWords($query))));
    }

    /** @description Longest query used (characters). */
    public const MAX_QUERY = 100;

    /** @description Most words of a query. */
    private const MAX_WORDS = 6;

    /** @description Length of a snippet (characters). */
    private const SNIPPET_LENGTH = 180;

    /**
     * @description Words of a query: normalized, at least 2 characters, at most MAX_WORDS.
     * @param string $query Query.
     * @return array<int, string>
     */
    public static function queryWords(string $query): array
    {
        $query = mb_substr(trim($query), 0, self::MAX_QUERY);
        $words = preg_split('/[^\p{L}\p{N}]+/u', self::normalize($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_slice(array_values(array_unique(array_filter($words, fn (string $word) => mb_strlen($word) >= 2))), 0, self::MAX_WORDS);
    }

    /**
     * @description Lower case without diacritics, character for character (the positions stay
     *   the same as in the original text - the highlights of a snippet point into it).
     * @param string $text Text.
     * @return string
     */
    public static function normalize(string $text): string
    {
        $out = '';
        foreach (mb_str_split($text) as $char) {
            $ascii = \Illuminate\Support\Str::ascii($char);
            $out .= mb_strlen($ascii) === 1 && $ascii !== '?' ? strtolower($ascii) : mb_strtolower($char);
        }

        return $out;
    }

    /**
     * @description Plain text of a section: every text of its blocks, links of the inline format
     *   `[text](target)` reduced to their text.
     * @param array<string, mixed> $section Section.
     * @return string
     */
    public static function sectionText(array $section): string
    {
        $parts = [];
        foreach ($section['blocks'] ?? [] as $block) {
            foreach (['content', 'caption', 'label'] as $field) {
                if (is_string($block[$field] ?? null)) {
                    $parts[] = $block[$field];
                }
            }
            if (is_string($block['highlight'] ?? null)) {
                $parts[] = $block['highlight'];
            }
            foreach ($block['items'] ?? [] as $item) {
                $parts[] = (string) $item;
            }
            foreach ($block['cards'] ?? [] as $card) {
                $parts[] = ($card['title'] ?? '') . ' ' . ($card['text'] ?? '');
            }
            foreach ($block['steps'] ?? [] as $step) {
                $parts[] = ($step['label'] ?? '') . ' ' . ($step['text'] ?? '');
            }
        }

        return trim((string) preg_replace(['/\[([^\]\n]+)\]\([^)\s]+\)/u', '/\s+/u'], ['$1', ' '], implode(' ', $parts)));
    }

    /**
     * @description A part of a text around the first match of the words, with the positions of
     *   every match in it (to the end of the matched word).
     * @param string $text Plain text.
     * @param array<int, string> $words Normalized words / stems.
     * @return array{0: string, 1: array<int, array{0: int, 1: int}>}
     */
    private static function snippet(string $text, array $words): array
    {
        $normalized = self::normalize($text);
        $first = null;
        foreach ($words as $word) {
            $at = self::wordStarts($normalized, $word)[0] ?? null;
            if ($at !== null && ($first === null || $at < $first)) {
                $first = $at;
            }
        }
        $length = mb_strlen($text);
        $start = $first === null ? 0 : max(0, $first - 40);
        if ($start > 0 && ($space = mb_strpos($text, ' ', $start)) !== false && $space < $first) {
            $start = $space + 1;
        }
        $snippet = mb_substr($text, $start, self::SNIPPET_LENGTH);
        $prefix = $start > 0 ? '… ' : '';
        $suffix = $start + self::SNIPPET_LENGTH < $length ? ' …' : '';
        $snippet = $prefix . $snippet . $suffix;

        $normalizedSnippet = self::normalize($snippet);
        $highlights = [];
        $chars = mb_str_split($normalizedSnippet);
        foreach ($words as $word) {
            foreach (self::wordStarts($normalizedSnippet, $word) as $at) {
                // a stem marks its whole word ("jazyk" → "jazyků")
                $end = $at + mb_strlen($word);
                while ($end < count($chars) && preg_match('/[\p{L}\p{N}]/u', $chars[$end])) {
                    $end++;
                }
                $highlights[] = [$at, $end - $at];
            }
        }
        usort($highlights, fn (array $a, array $b) => $a[0] <=> $b[0]);
        // overlapping matches ("jaz" + "jazyk") become one range
        $merged = [];
        foreach ($highlights as [$at, $len]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $at <= $merged[$last][0] + $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $at + $len - $merged[$last][0]);
            } else {
                $merged[] = [$at, $len];
            }
        }

        return [$snippet, $merged];
    }

    /**
     * @description Sections of a page the user may see, in their order (re-indexed from 0 - the
     *   index is the chapter anchor of the menu).
     * @param array<string, mixed> $page Page of structure.json (section permissions).
     * @param array<string, mixed> $texts Texts of the page in the chosen language.
     * @return array<int, array<string, mixed>>
     */
    private function visibleSections(array $page, array $texts): array
    {
        $sectionPermissions = $page['sections'] ?? [];

        return array_values(array_filter(
            $texts['sections'] ?? [],
            fn (array $section) => $this->allows($sectionPermissions[$section['key'] ?? ''] ?? null)
        ));
    }

    /**
     * @description Whether the user satisfies a permission expression (see the file header).
     * @param string|null $permission Null = everybody.
     * @return bool
     */
    private function allows(?string $permission): bool
    {
        if ($permission === null || $permission === '' || $this->isSysadmin) {
            return true;
        }
        $keys = array_diff(explode('|', $permission), [self::SYSADMIN_ROLE_NAME]);

        return array_intersect($keys, $this->permissions) !== [];
    }

    /**
     * @description Texts of a page: the requested language, else the fallback languages.
     * @param string $id Page id.
     * @param string $lang Language code.
     * @return array<string, mixed>|null
     */
    private function texts(string $id, string $lang): ?array
    {
        foreach (array_unique([$lang, ...self::FALLBACK_LANGUAGES]) as $code) {
            $pages = $this->language($code)['pages'] ?? [];
            if (isset($pages[$id])) {
                return $pages[$id];
            }
        }

        return null;
    }

    /**
     * @description Pages of the manual without the ones of the switched-off core pages
     *   (config/core_pages.php).
     * @return array{pages: array<int, array<string, mixed>>}
     */
    private function structure(): array
    {
        $structure = $this->read('structure') ?? throw new RuntimeException('knowledge-base/structure.json is missing.');
        $off = AppRegistry::switchedOffPages();
        // `adminPage` = the admin page the manual page belongs to: switched off by its application, it is not in the manual either.
        $structure['pages'] = array_values(array_filter($structure['pages'], fn (array $page) => CorePages::allowsManualPage($page['id'])
            && !in_array($page['adminPage'] ?? null, $off[$page['group']] ?? [], true)));

        return $structure;
    }

    /**
     * @description Texts of a language - an unknown or invalid code is an empty set.
     * @param string $code Language code (letters only).
     * @return array<string, mixed>
     */
    private function language(string $code): array
    {
        return preg_match('/^[a-z]{2,5}$/', $code) === 1 ? ($this->read($code) ?? []) : [];
    }

    /**
     * @description One JSON file of the manual: the core file merged with the same file of every
     *   registered application (pages of `structure` appended, `pages` of a language added) -
     *   cached for the request.
     * @param string $name File name without `.json` (validated by the callers).
     * @return array<string, mixed>|null Null when the core file does not exist.
     */
    private function read(string $name): ?array
    {
        if (!array_key_exists($name, $this->files)) {
            $merged = self::decode(resource_path(self::DIRECTORY . "/{$name}.json"));
            foreach (AppRegistry::apps() as $app) {
                $extra = ($dir = $app->knowledgeBasePath()) ? self::decode("{$dir}/{$name}.json") : null;
                if ($merged !== null && $extra !== null) {
                    $merged['pages'] = $name === 'structure'
                        ? [...$merged['pages'], ...($extra['pages'] ?? [])]
                        : ($merged['pages'] ?? []) + ($extra['pages'] ?? []);
                }
            }
            $this->files[$name] = $merged;
        }

        return $this->files[$name];
    }

    /**
     * @description Decodes a JSON file.
     * @param string $path Absolute path.
     * @return array<string, mixed>|null Null when the file does not exist.
     */
    public static function decode(string $path): ?array
    {
        return is_file($path) ? json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR) : null;
    }
}
