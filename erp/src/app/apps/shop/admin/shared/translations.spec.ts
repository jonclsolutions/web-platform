/**
 * @file translations.spec.ts
 * @path src/app/apps/shop/admin/shared/translations.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the translations in the forms of the shop.
 * @dependencies translations.ts
 */

import { appendTranslations, gatherTranslations, missingTexts, spreadTranslations, withTranslationFields } from './translations';

describe('translations', () => {
  /**
   * @description Every translated field gets an optional field per language right below it.
   * @input  name (required) and price; English with a name, German without one
   * @output 4 fields, 'Name (English)', 'Name (DE)', not required
   */
  it('adds fields per language', () => {
    const fields = [{ column_name: 'name', label: 'Name', type: 'text', required: true }, { column_name: 'price', label: 'Price', type: 'number' }];
    const all = withTranslationFields(fields, ['name'], [{ code: 'en', name: 'English' }, { code: 'de' }]);
    expect(all.map(field => [field.column_name, field.label])).toEqual([['name', 'Name'], ['text__en__name', 'Name (English)'], ['text__de__name', 'Name (DE)'], ['price', 'Price']]);
    expect(all[1].required).toBeFalse();
  });

  /**
   * @description The texts go to plain fields and back; an emptied one is null, a language that is not in the form stays.
   * @input  name in English and German; the form with the English one emptied and a new English description
   * @output the plain fields; both languages of the name, the new description; a form without them unchanged; form data
   */
  it('maps the texts from and to the API', () => {
    const record: any = spreadTranslations({ id: 1, translations: { name: { en: 'Mug', de: 'Tasse' } } } as any);
    expect([record.text__en__name, record.text__de__name]).toEqual(['Mug', 'Tasse']);
    const { text__de__name, ...form } = record;
    const saved = gatherTranslations({ ...form, text__en__name: '', text__en__description: 'Big' });
    expect(saved).toEqual({ id: 1, translations: { name: { en: null, de: text__de__name }, description: { en: 'Big' } } });
    expect(record.translations.name.en).toBe('Mug');
    expect(gatherTranslations({ id: 2 })).toEqual({ id: 2 });
    const data = new FormData();
    appendTranslations(data, 'variants[0][translations]', saved.translations);
    appendTranslations(data, 'translations', null);
    expect(Array.from(data.entries())).toEqual([['variants[0][translations][name][en]', ''], ['variants[0][translations][name][de]', 'Tasse'], ['variants[0][translations][description][en]', 'Big']]);
  });

  /**
   * @description Only written Czech texts can be missing.
   * @input  a name with English, a description without it, an empty short description
   * @output 1 for English, 2 for German
   */
  it('counts the missing texts', () => {
    const fields = [{ key: 'name', label: '', source: 'Hrnek', max: 1 }, { key: 'description', label: '', source: 'Velký', max: 1 }, { key: 'short', label: '', source: ' ', max: 1 }];
    const texts = { name: { en: 'Mug' } };
    expect([missingTexts(fields, texts, 'en'), missingTexts(fields, texts, 'de'), missingTexts(fields, null, 'en')]).toEqual([1, 2, 2]);
  });
});
