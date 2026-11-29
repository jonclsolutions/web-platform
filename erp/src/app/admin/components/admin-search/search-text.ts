/**
 * @file search-text.ts
 * @path src/app/admin/components/admin-search/search-text.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Matching of the admin search - the same rules as the search of the manual on the
 *   API (KnowledgeBase::normalize / stem / hasWordStart): lower case without diacritics, the
 *   endings of the words left out ("jazyků", "jazykem" → "jazyk"; "zákazníci" → "zakazni"),
 *   a word must begin with the stem ("log" is not found in "catalog").
 * @dependencies none
 */

/** Longest query used (characters). */
export const MAX_QUERY = 100;
/** Most words of a query. */
const MAX_WORDS = 6;
/** Shortest stem - a shorter word is searched as typed. */
const MIN_STEM = 3;
/** Endings left out of a word (normalized, longest first) - see KnowledgeBase::ENDINGS. */
const ENDINGS = ['atech', 'atum', 'etem', 'ovi', 'ove', 'ich', 'ych', 'ymi', 'ami', 'emi', 'ech', 'ach',
  'imi', 'ies', 'um', 'em', 'om', 'ou', 'am', 'ym', 'im', 'ek', 'es', 'a', 'e', 'i', 'o', 'u', 'y', 's'];
/** Endings before which a softened consonant (c/k, z/h, r/ř, s/ch) is left out too. */
const SOFTENING = ['i', 'e', 'ich', 'ech', 'imi', 'em'];

/**
 * @description Lower case without diacritics, character for character (positions stay the same).
 * @param text Text.
 */
export function normalizeSearch(text: string): string {
  return Array.from(text ?? '').map(char => {
    const plain = char.normalize('NFD').replace(/[̀-ͯ]/g, '');
    return (plain.length === 1 ? plain : char).toLowerCase();
  }).join('');
}

/**
 * @description Stem of a normalized word (see the description of the file).
 * @param word Normalized word.
 */
export function stemWord(word: string): string {
  if (word.length <= MIN_STEM) return word;
  for (const ending of ENDINGS) {
    if (word.endsWith(ending) && word.length - ending.length >= MIN_STEM) {
      let stem = word.slice(0, -ending.length);
      if (SOFTENING.includes(ending) && /[czrs]$/.test(stem) && stem.length > MIN_STEM) stem = stem.slice(0, -1);
      return stem;
    }
  }
  return word;
}

/**
 * @description Stems of the words of a query: at least 2 characters, at most 6 words, each once.
 * @param query What the user typed.
 */
export function queryStems(query: string): string[] {
  const words = normalizeSearch(String(query ?? '').trim().slice(0, MAX_QUERY))
    .split(/[^\p{L}\p{N}]+/u)
    .filter(word => Array.from(word).length >= 2);
  return [...new Set(words.slice(0, MAX_WORDS).map(stemWord))];
}

/**
 * @description Whether a stem begins a word of a normalized text.
 * @param text Normalized text.
 * @param stem Stem.
 */
export function hasWordStart(text: string, stem: string): boolean {
  if (!stem) return false;
  let at = text.indexOf(stem);
  while (at !== -1) {
    if (at === 0 || !/[\p{L}\p{N}]/u.test(text[at - 1])) return true;
    at = text.indexOf(stem, at + 1);
  }
  return false;
}
