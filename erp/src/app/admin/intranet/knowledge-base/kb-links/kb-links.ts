/**
 * @file kb-links.ts
 * @path src/app/admin/intranet/knowledge-base/kb-links/kb-links.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Links inside the texts of the manual: `[text](target)` parsed into parts the
 *   templates draw (nothing is inserted as HTML). Targets:
 *   - `#key` - a chapter (section with that `key`) of the same page,
 *   - `kb:page` / `kb:page#key` - another page of the manual (and its chapter),
 *   - `/admin/…` - a page of the administration (with its query, e.g. `?languages=open`),
 *   - `https://…`, `mailto:`, `tel:` - outside (a new tab for https).
 *   Any other text in brackets (e.g. the placeholders `[Company name]`) stays text.
 * @usage `parseKbText('Viz [kapitola 03](#chapter-03).')` → [{text: 'Viz '}, {text: 'kapitola 03', target: '#chapter-03'}, {text: '.'}]
 * @dependencies none
 */

/** One part of a text: plain text, or a link (`target` as written). */
export interface KbTextPart {
  text: string;
  target?: string;
}

/** `[text](target)` with a target of the allowed kinds. */
const LINK = /\[([^\]\n]{1,200})\]\(((?:#|kb:|\/admin\/|https:\/\/|mailto:|tel:)[^\s)]{0,300})\)/g;

/**
 * @description Splits a text into text and link parts.
 * @param text Text of a block (may be empty).
 * @returns Parts in order; adjacent texts are kept separate only around links.
 */
export function parseKbText(text: string | null | undefined): KbTextPart[] {
  const source = String(text ?? '');
  const parts: KbTextPart[] = [];
  let last = 0;
  for (const match of source.matchAll(LINK)) {
    const at = match.index ?? 0;
    if (at > last) parts.push({ text: source.slice(last, at) });
    parts.push({ text: match[1], target: match[2] });
    last = at + match[0].length;
  }
  if (last < source.length || parts.length === 0) parts.push({ text: source.slice(last) });
  return parts;
}

/**
 * @description The text without the link markup (`[text](target)` → `text`) - e.g. for a title.
 * @param text Text.
 */
export function plainKbText(text: string | null | undefined): string {
  return parseKbText(text).map(part => part.text).join('');
}
