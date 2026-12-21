/**
 * @file reference-view.ts
 * @path src/app/apps/web/public/references/reference-view.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One reference (delivered project) in the language of the page - the shared view of
 *   the References list (variant B, 2026-12: big alternating rows) and of the case study page
 *   /references/{slug}. A text missing in the language shows 'Cannot load text'; an optional text
 *   empty in every language is null (not shown). Texts are plain text, never HTML.
 * @dependencies web-content.service (PublicReference, localizedText, optionalText)
 */
import { PublicReference, localizedText, optionalText } from '../web-content.service';

/** One project in the current language. */
export interface ReferenceView {
  id: number;
  /** URL part of the case study (/references/{slug}). */
  slug: string;
  name: string;
  duration: string | null;
  client: string | null;
  /** Optional fields: null = empty in every language (not shown). */
  category: string | null;
  role: string | null;
  result: string | null;
  challenge: string | null;
  solution: string | null;
  description: string;
  features: string[];
  /** Technologies as chips: the values of the stack split at commas, each once. */
  stackChips: string[];
  /** URL of the image, null = none. */
  image: string | null;
}

/**
 * @description Technologies of a project as chips.
 * @param values Values of the stack layers (null = empty in every language).
 * @returns Each technology once, in order ("Angular, TypeScript" → Angular, TypeScript).
 */
export function referenceChips(values: (string | null)[]): string[] {
  const out: string[] = [];
  for (const value of values) {
    for (const part of (value ?? '').split(',')) {
      const chip = part.trim();
      if (chip && !out.includes(chip)) out.push(chip);
    }
  }
  return out;
}

/**
 * @description A reference of the API in a language.
 * @param reference Row of public/web/references.
 * @param lang Language of the page.
 * @param storageUrl Maps a path of the public storage to its URL.
 * @returns The view.
 */
export function toReferenceView(reference: PublicReference, lang: string, storageUrl: (path: string) => string): ReferenceView {
  return {
    id: reference.id,
    slug: reference.slug ?? '',
    name: localizedText(reference.name, lang),
    duration: reference.duration || null,
    client: reference.client || null,
    category: optionalText(reference.category, lang),
    role: optionalText(reference.role, lang),
    result: optionalText(reference.result, lang),
    challenge: optionalText(reference.challenge ?? {}, lang),
    solution: optionalText(reference.solution ?? {}, lang),
    description: localizedText(reference.description, lang),
    features: (reference.features ?? []).map(feature => localizedText(feature, lang)),
    stackChips: referenceChips((reference.stack ?? []).map(layer => optionalText(layer.value, lang))),
    image: reference.image ? storageUrl(reference.image) : null,
  };
}
