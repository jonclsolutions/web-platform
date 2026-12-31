<?php

/**
 * @file LegalText.php
 * @path app/Support/Legal/LegalText.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The light formatting of the legal documents parsed into blocks - the same rules as the web page
 *   (shared/components/legal-text/legal-text.ts, change both together): an empty line separates paragraphs, "- " is
 *   an item of a list, `[text](https://...)` a link (also mailto:, tel: and an address of the site "/..."). Never HTML.
 * @dependencies none
 */

namespace App\Support\Legal;

final class LegalText
{
    /** @description `[text](href)` with an allowed href, or a bare https:// address. */
    private const LINK = '~\[([^\]\n]{1,200})\]\(((?:https?://|mailto:|tel:|/)[^\s)]{1,500})\)|(https?://[^\s<>()]*[^\s<>().,;:!?\'"])~iu';

    /**
     * @description Paragraphs and lists of a text.
     * @param string $content Plain text of a section.
     * @return list<array{kind: 'p'|'ul', lines: list<list<array{text: string, href: string|null}>>}>
     */
    public static function blocks(string $content): array
    {
        $blocks = [];
        $open = null; // kind of the block the next line may continue
        foreach (preg_split('/\r\n?|\n/', $content) ?: [] as $raw) {
            if (trim($raw) === '') {
                $open = null;
                continue;
            }
            $kind = preg_match('/^\s*[-•]\s+(.*)$/u', $raw, $bullet) ? 'ul' : 'p';
            if ($open !== $kind) {
                $blocks[] = ['kind' => $kind, 'lines' => []];
                $open = $kind;
            }
            $blocks[array_key_last($blocks)]['lines'][] = self::inline(trim($kind === 'ul' ? $bullet[1] : $raw));
        }

        return $blocks;
    }

    /**
     * @description Text and links of one line.
     * @param string $line
     * @return list<array{text: string, href: string|null}>
     */
    private static function inline(string $line): array
    {
        $parts = [];
        $last = 0;
        preg_match_all(self::LINK, $line, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        foreach ($matches as $match) {
            [$whole, $start] = $match[0];
            if ($start > $last) {
                $parts[] = ['text' => substr($line, $last, $start - $last), 'href' => null];
            }
            $parts[] = ['text' => $match[1][0] ?? $match[3][0], 'href' => $match[2][0] ?? $match[3][0]];
            $last = $start + strlen($whole);
        }
        if ($last < strlen($line) || $parts === []) {
            $parts[] = ['text' => substr($line, $last), 'href' => null];
        }

        return $parts;
    }
}
