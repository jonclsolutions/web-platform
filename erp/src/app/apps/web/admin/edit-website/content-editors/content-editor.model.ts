/**
 * @file content-editor.model.ts
 * @path src/app/apps/web/admin/edit-website/content-editors/content-editor.model.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Types of the content editors of the public website (web/edit-website, tabs FAQ,
 *   Jobs, References and Knowledge base; API web/faq, web/jobs, web/references, web/knowledge-base). Every text is stored per language (`{ cz: '...', en: '...' }`).
 * @dependencies none
 */

/** Text per language code; the editor keeps '' for every language of the module. */
export type I18nText = Record<string, string>;

/** Language of the public web module (`languages/web`). */
export interface ContentLang {
  code: string;
  name: string;
  iconUrl?: string | null;
  active: boolean;
  isBuiltIn?: boolean;
}

/**
 * A text that must exist in every language (`optional: false`), or an optional one (heading,
 * type, place) - that one is missing only when it is filled in another language.
 */
export interface CheckedText {
  text: I18nText;
  optional?: boolean;
}

/** One FAQ question (`key` = client-side identity for the lists, never sent). */
export interface FaqItemDraft {
  key: number;
  id: number | null;
  question_i18n: I18nText;
  answer_i18n: I18nText;
}

/** One FAQ category with its questions; `open` = expanded in the editor (not sent). */
export interface FaqCategoryDraft {
  key: number;
  id: number | null;
  name_i18n: I18nText;
  items: FaqItemDraft[];
  open: boolean;
}

/** One block of a job detail (optional heading + text). */
export interface JobSectionDraft {
  key: number;
  id: number | null;
  heading_i18n: I18nText;
  body_i18n: I18nText;
}

/** One open position; `open` = expanded in the editor (not sent). */
export interface JobDraft {
  key: number;
  id: number | null;
  slug: string;
  is_active: boolean;
  title_i18n: I18nText;
  summary_i18n: I18nText;
  type_i18n: I18nText;
  location_i18n: I18nText;
  sections: JobSectionDraft[];
  open: boolean;
}

/** One key feature of a reference. */
export interface ReferenceFeatureDraft {
  key: number;
  id: number | null;
  text_i18n: I18nText;
}

/** One row of the technology stack of a reference (label + value). */
export interface ReferenceStackDraft {
  key: number;
  id: number | null;
  label_i18n: I18nText;
  value_i18n: I18nText;
}

/**
 * One reference (delivered project); `open` = expanded in the editor (not sent). Year and client
 * are the same in every language; the image is uploaded on its own (not part of the draft).
 */
export interface ReferenceDraft {
  key: number;
  id: number | null;
  /** URL of the case study (/references/{slug}); empty = the server makes it from the name. */
  slug: string;
  /** Category per language (free text, e.g. "Audit"; optional). */
  category_i18n: I18nText;
  duration: string;
  client: string;
  is_active: boolean;
  /** Highlighted on the Services page ("Examples of our work"; at most MAX_FEATURED). */
  is_featured: boolean;
  name_i18n: I18nText;
  size_i18n: I18nText;
  role_i18n: I18nText;
  description_i18n: I18nText;
  /** The challenge and the solution of the case study per language (optional). */
  challenge_i18n: I18nText;
  solution_i18n: I18nText;
  result_i18n: I18nText;
  features: ReferenceFeatureDraft[];
  stack: ReferenceStackDraft[];
  open: boolean;
}

/** One sub-block of a knowledge base block (smaller heading + text). */
export interface KbItemDraft {
  key: number;
  id: number | null;
  title_i18n: I18nText;
  text_i18n: I18nText;
}

/**
 * The introduction (`is_intro`: main heading + first text, always the first entry, no sub-blocks,
 * no image) or a block of the knowledge base; `open` = expanded in the editor (not sent). The
 * image of a block is uploaded on its own (not part of the draft).
 */
export interface KbSectionDraft {
  key: number;
  id: number | null;
  is_intro: boolean;
  is_active: boolean;
  heading_i18n: I18nText;
  text_i18n: I18nText;
  items: KbItemDraft[];
  open: boolean;
}
