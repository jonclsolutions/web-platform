/**
 * @file legal-text.ts
 * @path src/app/shared/components/legal-text/legal-text.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The light formatting of the plain text of the legal documents (written in the
 *   admin, never HTML) parsed into blocks the templates draw - nothing is inserted as HTML:
 *   - an empty line separates paragraphs, a single new line is a line break;
 *   - lines starting with "- " (or "• ") are the items of a bullet list;
 *   - `[text](https://…)` is a link (also mailto:, tel: and an address of the site "/…"), a bare
 *     https:// address becomes a link too; any other scheme stays plain text.
 * @usage `parseLegalText(section.content)` → blocks for LegalTextComponent.
 * @dependencies none (plain TypeScript).
 */

/** A piece of a line: text, or a link (href only of the allowed kinds). */
export interface LegalInline {
  text: string;
  href?: string;
  /** Opens in a new tab (an address of another site). */
  external?: boolean;
}

/** A paragraph (its lines) or a bullet list (its items). */
export type LegalBlock =
  | { kind: 'p'; lines: LegalInline[][] }
  | { kind: 'ul'; items: LegalInline[][] };

/** `[text](href)` with an allowed href, or a bare https:// address (no closing punctuation). */
const LINK = /\[([^\]\n]{1,200})\]\(((?:https?:\/\/|mailto:|tel:|\/)[^\s)]{1,500})\)|(https?:\/\/[^\s<>()]*[^\s<>().,;:!?'"])/g;

/** A line of a bullet list. */
const BULLET = /^\s*[-•]\s+(.*)$/;

/**
 * @description Splits a line into text and links.
 * @param line One line of a paragraph or of a list item.
 * @returns Pieces in order (at least one).
 */
export function parseLegalInline(line: string): LegalInline[] {
  const parts: LegalInline[] = [];
  let last = 0;
  for (const match of line.matchAll(LINK)) {
    const start = match.index ?? 0;
    if (start > last) parts.push({ text: line.slice(last, start) });
    const href = match[2] ?? match[3];
    parts.push({ text: match[1] ?? match[3], href, external: /^https?:/i.test(href) });
    last = start + match[0].length;
  }
  if (last < line.length || parts.length === 0) parts.push({ text: line.slice(last) });
  return parts;
}

/**
 * @description Parses the content of a section into paragraphs and bullet lists.
 * @param content Plain text of the section.
 * @returns Blocks in order (empty for an empty text).
 */
export function parseLegalText(content: string | null | undefined): LegalBlock[] {
  const blocks: LegalBlock[] = [];
  let current: LegalBlock | null = null;
  for (const raw of (content ?? '').replace(/\r\n?/g, '\n').split('\n')) {
    if (raw.trim() === '') {
      current = null;
      continue;
    }
    const bullet = BULLET.exec(raw);
    if (bullet) {
      if (current?.kind !== 'ul') {
        current = { kind: 'ul', items: [] };
        blocks.push(current);
      }
      current.items.push(parseLegalInline(bullet[1].trim()));
    } else {
      if (current?.kind !== 'p') {
        current = { kind: 'p', lines: [] };
        blocks.push(current);
      }
      current.lines.push(parseLegalInline(raw.trim()));
    }
  }
  return blocks;
}
