/**
 * @file translations.ts
 * @path src/app/apps/shop/admin/shared/translations.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Texts of the goods, categories and methods in the other languages of the shop (`translations` of the API: field => language =>
 *   text): fields of the generic form for every language (`text__en__name`), their mapping and what is still missing.
 * @dependencies InputDefinition, RowButtonLanguage
 */

import type { RowButtonLanguage } from '../../../../admin/components/builders/row-button-builder/row-button';
import type { InputDefinition } from '../../../../shared/interfaces/input-definiton';

/** Texts by field and language. */
export type Translations = Record<string, Record<string, string | null>>;

/** A text of a record that can be translated. */
export interface TranslatedField {
  key: string;
  label: string;
  /** The Czech text; without it there is nothing to translate. */
  source: string | null | undefined;
  multiline?: boolean;
  max: number;
}

/** Name of the form field of a text in a language. */
const fieldName = (lang: string, field: string) => `text__${lang}__${field}`;

/** @description Name of a language ("English", else "EN"). */
export function languageName(language: RowButtonLanguage): string {
  return language.name || language.code.toUpperCase();
}

/**
 * @description The generic form with the texts in the other languages, each below the Czech one.
 * @param fields Fields of the form.
 * @param texts Names of the fields that are translated.
 * @param languages Languages of the shop besides Czech.
 */
export function withTranslationFields(fields: InputDefinition[], texts: string[], languages: RowButtonLanguage[]): InputDefinition[] {
  return fields.flatMap(field => texts.includes(field.column_name)
    ? [field, ...languages.map(language => ({ ...field, column_name: fieldName(language.code, field.column_name), label: `${field.label} (${languageName(language)})`, required: false, placeholder: '' }))]
    : [field]);
}

/** @description A record with its translations as plain fields for the generic form. */
export function spreadTranslations<T>(record: T): T {
  const fields: Record<string, unknown> = {};
  for (const [field, byLanguage] of Object.entries(((record as any)?.translations ?? {}) as Translations)) {
    for (const [lang, text] of Object.entries(byLanguage)) fields[fieldName(lang, field)] = text;
  }
  return { ...record, ...fields };
}

/** @description The data to save: the plain fields put back into `translations`; a form without them stays as it is. */
export function gatherTranslations(form: any): any {
  const names = Object.keys(form).filter(name => name.startsWith('text__'));
  if (!names.length) return form;
  const data = { ...form };
  const texts: Translations = Object.fromEntries(Object.entries((form.translations ?? {}) as Translations).map(([field, byLanguage]) => [field, { ...byLanguage }]));
  for (const name of names) {
    const [, lang, field] = name.split('__');
    delete data[name];
    texts[field] = { ...(texts[field] ?? {}), [lang]: form[name] || null };
  }
  return { ...data, translations: texts };
}

/** @description Adds the texts to the data of a form with files (`translations[name][en]`). */
export function appendTranslations(data: FormData, prefix: string, texts: Translations | null | undefined): void {
  for (const [field, byLanguage] of Object.entries(texts ?? {})) {
    for (const [lang, text] of Object.entries(byLanguage)) data.append(`${prefix}[${field}][${lang}]`, text ?? '');
  }
}

/** @description How many Czech texts are not translated to a language. */
export function missingTexts(fields: TranslatedField[], texts: Translations | null | undefined, lang: string): number {
  return fields.filter(field => field.source?.trim() && !texts?.[field.key]?.[lang]?.trim()).length;
}
