/**
 * @file search-text.spec.ts
 * @path src/app/admin/components/admin-search/search-text.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the matching of the admin search - the same results as the API
 *   (KnowledgeBaseTest::test_search_finds_the_forms_of_the_words).
 * @dependencies search-text.ts
 */

import { hasWordStart, normalizeSearch, queryStems, stemWord } from './search-text';

describe('search-text', () => {
  /**
   * @description Normalizing keeps the length; stems leave out the endings (and a softened
   *   consonant); a query gives its stems once; a word must begin with the stem.
   * @input 'Čeština Ů'; jazyky / jazyku / jazykem / zakaznici / orders / role / kod / uzivatele;
   *   '  Jazyků, KÓD! a  '; 'catalog' / 'catalog, logy' with 'log'
   * @output 'cestina u' (same length); jazyk ×3, zakazni, order, rol, kod, uzivatel; [jazyk, kod];
   *   false / true
   */
  it('matches the forms of the words like the API', () => {
    expect(normalizeSearch('Čeština Ů')).toBe('cestina u');
    const cases: Record<string, string> = { jazyky: 'jazyk', jazyku: 'jazyk', jazykem: 'jazyk', zakaznici: 'zakazni', orders: 'order', role: 'rol', kod: 'kod', uzivatele: 'uzivatel' };
    for (const [word, stem] of Object.entries(cases)) expect(stemWord(word)).withContext(word).toBe(stem);
    expect(queryStems('  Jazyků, KÓD! a  ')).toEqual(['jazyk', 'kod']);
    expect(queryStems('a')).toEqual([]);
    expect(hasWordStart('catalog', 'log')).toBeFalse();
    expect(hasWordStart('catalog, logy', 'log')).toBeTrue();
  });
});
