/**
 * @file surveys.models.ts
 * @path src/app/apps/surveys/admin/surveys.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shapes and helpers of JS Dotazníky in the administration: a survey of the API, its
 *   structure (sections → questions → choices with the jumps), the editable copy of the editor
 *   (every row with a stable client key), the payload of a save, the checks of the editor (what
 *   the API refuses on publishing - shown at the fields first), the range of a number / date
 *   question, the summary of the results, the plural forms of a text.
 * @note A section is referenced by its `key`: the id of a saved one as text, a new one "new-N"
 *   (SurveyStructure of the API). Jumps go only forward - `jumpTargets()` offers only the later
 *   sections and the end.
 */

/** The primary language: the Czech texts are required, every missing text falls back to Czech. */
export const PRIMARY_LANG = 'cz';

/** Jump to the end of the survey. */
export const END = 'end';

/** The choice "Other…" in an answer (SurveyFlow::OTHER). */
export const OTHER = 'other';

/** Types of the questions in the order of the menu of the editor. */
export const QUESTION_TYPES = ['short_text', 'long_text', 'single', 'multiple', 'select', 'scale', 'number', 'date', 'email'] as const;
export type QuestionType = typeof QUESTION_TYPES[number];

/** Questions with choices. */
export const CHOICE_TYPES: readonly QuestionType[] = ['single', 'multiple', 'select'];

/** Questions whose choice may jump to another section (one answer). */
export const JUMP_TYPES: readonly QuestionType[] = ['single', 'select'];

/** Limits of the editor (config/surveys.php of the API). */
export const LIMITS = { sections: 30, questions: 200, options: 100 } as const;

/** Lengths of the texts (the TEXTS constants of the models of the API). */
export const MAX = {
  title: 200, description: 3000, thankYou: 1000, sectionTitle: 200, sectionDescription: 2000,
  question: 500, help: 1000, option: 300, scaleLabel: 60, slug: 120,
} as const;

export type SurveyStatus = 'draft' | 'published' | 'closed';
export type SurveyVisibility = 'public' | 'link';

/** Texts of one field per language (code → text). */
export type I18n = Record<string, string>;

/** A choice of the API. */
export interface SurveyOption {
  id: number;
  label_i18n: I18n;
  go_to: string | null;
}

/** A question of the API. */
export interface SurveyQuestion {
  id: number;
  type: QuestionType;
  is_required: boolean;
  allow_other: boolean;
  title_i18n: I18n;
  help_i18n: I18n;
  scale_min: number | null;
  scale_max: number | null;
  scale_min_label_i18n: I18n;
  scale_max_label_i18n: I18n;
  /** Range of a number (numbers) / date (Y-m-d) question; null = no limit. */
  range_min?: string | null;
  range_max?: string | null;
  options: SurveyOption[];
}

/** A section of the API. */
export interface SurveySection {
  id: number;
  key: string;
  title_i18n: I18n;
  description_i18n: I18n;
  next: string | null;
  questions: SurveyQuestion[];
}

/** A survey of the API (SurveyResource). */
export interface Survey {
  id: number;
  title: string;
  slug: string;
  status: SurveyStatus;
  effective_status: SurveyStatus;
  visibility: SurveyVisibility;
  is_editable: boolean;
  title_i18n: I18n;
  description_i18n: I18n;
  thank_you_i18n: I18n;
  closes_at: string | null;
  published_at: string | null;
  closed_at: string | null;
  public_url: string | null;
  link_url?: string;
  responses_count?: number;
  questions_count?: number;
  sections?: SurveySection[];
  created_at?: string;
  updated_at?: string;
  [authorship: string]: unknown;
}

/** A choice of the editor. */
export interface OptionDraft {
  uid: string;
  id: number | null;
  label: I18n;
  goTo: string | null;
}

/** A question of the editor. */
export interface QuestionDraft {
  uid: string;
  id: number | null;
  type: QuestionType;
  required: boolean;
  allowOther: boolean;
  title: I18n;
  help: I18n;
  scaleMin: number;
  scaleMax: number;
  scaleMinLabel: I18n;
  scaleMaxLabel: I18n;
  /** Range of a number / date question ('' = no limit). */
  rangeMin: string;
  rangeMax: string;
  options: OptionDraft[];
}

/** A section of the editor. */
export interface SectionDraft {
  key: string;
  id: number | null;
  title: I18n;
  description: I18n;
  next: string | null;
  questions: QuestionDraft[];
}

/** The editable copy of a survey. */
export interface SurveyDraft {
  title: I18n;
  description: I18n;
  thankYou: I18n;
  slug: string;
  visibility: SurveyVisibility;
  /** Local date-time of the closing (`YYYY-MM-DDTHH:mm`), '' = none. */
  closesAt: string;
  sections: SectionDraft[];
}

/** A target of a jump in the menu of the editor. */
export interface JumpTarget {
  value: string;
  /** Number of the section (1-based), 0 = the end. */
  number: number;
  title: string;
}

/** The summary of one question (SurveyResults::summary of the API). */
export interface QuestionSummary {
  id: number;
  type: QuestionType;
  title: string;
  answered: number;
  options?: { id: number; label: string; count: number }[];
  /** "Other…": its count and its texts grouped (the same text once with its count). */
  other?: { count: number; latest: TextCount[] } | null;
  scale?: { min: number; max: number; min_label: string; max_label: string; counts: { value: number; count: number }[]; average: number | null };
  number?: { average: number; min: number; max: number } | null;
  date?: { first: string; last: string } | null;
  /** The texts grouped (the most frequent first). */
  latest?: TextCount[];
}

/** A text of the answers with how many answered it (SurveyResults::grouped of the API). */
export interface TextCount {
  text: string;
  count: number;
}

/** The summary of a survey. */
export interface SurveySummary {
  responses: number;
  questions: QuestionSummary[];
}

let uidCounter = 0;

/** @returns A new key of a row of the editor (unique on the page). */
export function newUid(prefix = 'u'): string {
  uidCounter += 1;
  return `${prefix}-${Date.now().toString(36)}-${uidCounter}`;
}

/**
 * @description A text without surrounding white space ('' for nothing).
 * @param value Any value of a field.
 */
export function trimText(value: unknown): string {
  return typeof value === 'string' ? value.trim() : '';
}

/**
 * @description A copy of the texts of a field (only strings).
 * @param texts Texts of the API (an object, or nothing).
 */
export function copyTexts(texts: unknown): I18n {
  const out: I18n = {};
  if (texts && typeof texts === 'object') {
    for (const [code, text] of Object.entries(texts as Record<string, unknown>)) {
      if (typeof text === 'string') out[code] = text;
    }
  }
  return out;
}

/**
 * @description The texts of a field for the API: the filled ones only, trimmed.
 * @param texts Texts of the editor.
 */
export function cleanTexts(texts: I18n): I18n {
  const out: I18n = {};
  for (const [code, text] of Object.entries(texts)) {
    const clean = trimText(text);
    if (clean) out[code] = clean;
  }
  return out;
}

/**
 * @description The text of a language, Czech when it is empty there.
 * @param texts Texts of a field.
 * @param lang Language code.
 */
export function pickText(texts: I18n | null | undefined, lang: string): string {
  return trimText(texts?.[lang]) || trimText(texts?.[PRIMARY_LANG]);
}

/** @returns Whether a question has choices. */
export function hasChoices(type: QuestionType): boolean {
  return CHOICE_TYPES.includes(type);
}

/** @returns Whether a question of the type has a range (a number, a date). */
export function hasRange(type: QuestionType): boolean {
  return type === 'number' || type === 'date';
}

/**
 * @description A bound of a range as the API stores it (SurveyStructure::rangeValue): a number
 *   with a dot, a day Y-m-d; anything else = none.
 * @param type Type of the question.
 * @param value Value of the field.
 */
export function rangeValue(type: QuestionType, value: string | null | undefined): string | null {
  const text = (value ?? '').toString().replace(/\s/g, '').replace(',', '.');
  if (!text) return null;
  if (type === 'number') return /^-?\d+(\.\d+)?$/.test(text) ? String(Number(text)) : null;
  if (type === 'date') {
    // a real day only (JS would roll 2026-02-30 over to March)
    const [y, m, d] = text.split('-').map(Number);
    const day = new Date(Date.UTC(y, (m ?? 0) - 1, d ?? 0));
    return /^\d{4}-\d{2}-\d{2}$/.test(text) && day.getUTCFullYear() === y && day.getUTCMonth() === m - 1 && day.getUTCDate() === d ? text : null;
  }
  return null;
}

/**
 * @description Whether a question of a type can jump (a single choice, a drop-down).
 * @param type Type of the question.
 */
export function canJump(type: QuestionType): boolean {
  return JUMP_TYPES.includes(type);
}

/**
 * @description A new empty question of a type (a choice question with one empty choice; a scale
 *   1-5).
 * @param type Type of the question.
 */
export function newQuestion(type: QuestionType = 'short_text'): QuestionDraft {
  return {
    uid: newUid('q'), id: null, type, required: false, allowOther: false,
    title: {}, help: {}, scaleMin: 1, scaleMax: 5, scaleMinLabel: {}, scaleMaxLabel: {}, rangeMin: '', rangeMax: '',
    options: hasChoices(type) ? [newOption()] : [],
  };
}

/** @returns A new empty choice. */
export function newOption(): OptionDraft {
  return { uid: newUid('o'), id: null, label: {}, goTo: null };
}

/** @returns A new empty section (continues after itself). */
export function newSection(): SectionDraft {
  return { key: newUid('new'), id: null, title: {}, description: {}, next: null, questions: [] };
}

/**
 * @description The editable copy of a survey of the API (a survey without sections gets one empty
 *   section).
 * @param survey Survey with its structure.
 * @param closesAt The closing date as the local value of the field.
 */
export function toDraft(survey: Survey, closesAt: string): SurveyDraft {
  const sections = (survey.sections ?? []).map(section => ({
    key: String(section.key ?? section.id),
    id: section.id,
    title: copyTexts(section.title_i18n),
    description: copyTexts(section.description_i18n),
    next: section.next ?? null,
    questions: (section.questions ?? []).map(question => ({
      uid: `q-${question.id}`,
      id: question.id,
      type: question.type,
      required: !!question.is_required,
      allowOther: !!question.allow_other,
      title: copyTexts(question.title_i18n),
      help: copyTexts(question.help_i18n),
      scaleMin: question.scale_min ?? 1,
      scaleMax: question.scale_max ?? 5,
      scaleMinLabel: copyTexts(question.scale_min_label_i18n),
      scaleMaxLabel: copyTexts(question.scale_max_label_i18n),
      rangeMin: question.range_min ?? '',
      rangeMax: question.range_max ?? '',
      options: (question.options ?? []).map(option => ({
        uid: `o-${option.id}`, id: option.id, label: copyTexts(option.label_i18n), goTo: option.go_to ?? null,
      })),
    })),
  }));
  return {
    title: copyTexts(survey.title_i18n),
    description: copyTexts(survey.description_i18n),
    thankYou: copyTexts(survey.thank_you_i18n),
    slug: survey.slug ?? '',
    visibility: survey.visibility ?? 'link',
    closesAt,
    sections: sections.length ? sections : [newSection()],
  };
}

/**
 * @description The structure of the save (PUT surveys/surveys/:id `sections`).
 * @param draft The editor.
 */
export function sectionsPayload(draft: SurveyDraft): unknown[] {
  return draft.sections.map(section => ({
    key: section.key,
    id: section.id,
    title_i18n: cleanTexts(section.title),
    description_i18n: cleanTexts(section.description),
    next: section.next,
    questions: section.questions.map(question => ({
      id: question.id,
      type: question.type,
      is_required: question.required,
      allow_other: hasChoices(question.type) && question.allowOther,
      title_i18n: cleanTexts(question.title),
      help_i18n: cleanTexts(question.help),
      scale_min: question.type === 'scale' ? question.scaleMin : null,
      scale_max: question.type === 'scale' ? question.scaleMax : null,
      scale_min_label_i18n: question.type === 'scale' ? cleanTexts(question.scaleMinLabel) : {},
      scale_max_label_i18n: question.type === 'scale' ? cleanTexts(question.scaleMaxLabel) : {},
      range_min: hasRange(question.type) ? rangeValue(question.type, question.rangeMin) : null,
      range_max: hasRange(question.type) ? rangeValue(question.type, question.rangeMax) : null,
      options: hasChoices(question.type) ? question.options.map(option => ({
        id: option.id,
        label_i18n: cleanTexts(option.label),
        go_to: canJump(question.type) ? option.goTo : null,
      })) : [],
    })),
  }));
}

/**
 * @description Where a section or a choice of the section at `index` may continue: the later
 *   sections and the end (never back - no loop).
 * @param draft The editor.
 * @param index Position of the section.
 * @param lang Language of the titles.
 */
export function jumpTargets(draft: SurveyDraft, index: number, lang: string): JumpTarget[] {
  const later = draft.sections
    .map((section, position) => ({ value: section.key, number: position + 1, title: pickText(section.title, lang) }))
    .filter(target => target.number - 1 > index);
  return [...later, { value: END, number: 0, title: '' }];
}

/**
 * @description Clears the jumps that no longer go forward (after a section was moved or removed).
 * @param draft The editor (changed in place).
 * @returns Number of the jumps cleared.
 */
export function repairJumps(draft: SurveyDraft): number {
  let cleared = 0;
  draft.sections.forEach((section, index) => {
    const allowed = new Set(jumpTargets(draft, index, PRIMARY_LANG).map(target => target.value));
    if (section.next !== null && !allowed.has(section.next)) {
      section.next = null;
      cleared++;
    }
    for (const question of section.questions) {
      for (const option of question.options) {
        if (option.goTo !== null && !allowed.has(option.goTo)) {
          option.goTo = null;
          cleared++;
        }
      }
    }
  });
  return cleared;
}

/** A problem of the editor: where (`section`, `question`, `option` positions) and its code. */
export interface DraftProblem {
  code: 'title' | 'no_questions' | 'question_title' | 'no_options' | 'option_label' | 'scale' | 'range' | 'too_many_questions' | 'slug' | 'closes_at';
  section?: number;
  question?: number;
  option?: number;
}

/** Shape of an address of a survey. */
export const SLUG_PATTERN = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;

/** Addresses of the public pages a survey can never take (SurveyController::RESERVED_SLUGS). */
export const RESERVED_SLUGS: readonly string[] = ['link', 'embed', 'preview', 'maintenance', 'privacy-policy'];

/**
 * @description What blocks a save / a publication (the checks of the API, shown first): the Czech
 *   title, the slug, too many questions; for publishing also at least one question, the Czech
 *   texts of the questions and choices, at least one choice, a scale from lower to higher.
 * @param draft The editor.
 * @param forPublish Also the checks of publishing.
 * @param now The moment (tests).
 */
export function draftProblems(draft: SurveyDraft, forPublish: boolean, now: number = Date.now()): DraftProblem[] {
  const problems: DraftProblem[] = [];
  if (!trimText(draft.title[PRIMARY_LANG])) problems.push({ code: 'title' });
  if (!SLUG_PATTERN.test(draft.slug) || draft.slug.length > MAX.slug || RESERVED_SLUGS.includes(draft.slug)) problems.push({ code: 'slug' });
  const total = draft.sections.reduce((sum, section) => sum + section.questions.length, 0);
  if (total > LIMITS.questions) problems.push({ code: 'too_many_questions' });
  if (!forPublish) return problems;
  if (draft.closesAt && new Date(draft.closesAt).getTime() <= now) problems.push({ code: 'closes_at' });
  if (total === 0) problems.push({ code: 'no_questions' });
  draft.sections.forEach((section, s) => section.questions.forEach((question, q) => {
    if (!trimText(question.title[PRIMARY_LANG])) problems.push({ code: 'question_title', section: s, question: q });
    if (hasChoices(question.type)) {
      if (!question.options.length) problems.push({ code: 'no_options', section: s, question: q });
      question.options.forEach((option, o) => {
        if (!trimText(option.label[PRIMARY_LANG])) problems.push({ code: 'option_label', section: s, question: q, option: o });
      });
    }
    if (question.type === 'scale' && question.scaleMin >= question.scaleMax) problems.push({ code: 'scale', section: s, question: q });
    if (hasRange(question.type) && rangeProblem(question)) problems.push({ code: 'range', section: s, question: q });
  }));
  return problems;
}

/**
 * @description Whether the range of a number / date question is wrong: a bound that is no number
 *   / day, or the lowest above the highest.
 * @param question The question.
 */
export function rangeProblem(question: QuestionDraft): boolean {
  const min = rangeValue(question.type, question.rangeMin);
  const max = rangeValue(question.type, question.rangeMax);
  if ((question.rangeMin.trim() && min === null) || (question.rangeMax.trim() && max === null)) return true;
  if (min === null || max === null) return false;
  return question.type === 'number' ? Number(min) > Number(max) : min > max;
}

/**
 * @description The problems of the API on publishing (`question_title:2.3`) as DraftProblems.
 * @param codes `problems` of the 422 SURVEY_INCOMPLETE.
 */
export function apiProblems(codes: unknown): DraftProblem[] {
  if (!Array.isArray(codes)) return [];
  return codes.filter((code): code is string => typeof code === 'string').map(code => {
    const [name, at] = code.split(':');
    const [section, question] = (at ?? '').split('.').map(part => Number(part) - 1);
    return {
      code: name as DraftProblem['code'],
      ...(Number.isInteger(section) && section >= 0 ? { section } : {}),
      ...(Number.isInteger(question) && question >= 0 ? { question } : {}),
    };
  });
}

/**
 * @description Number of the texts missing in a language: every filled Czech text of the survey
 *   without its translation (the respondents of the language would read Czech there).
 * @param draft The editor.
 * @param code Language code.
 */
export function missingTexts(draft: SurveyDraft, code: string): number {
  if (code === PRIMARY_LANG) {
    return trimText(draft.title[PRIMARY_LANG]) ? 0 : 1;
  }
  const fields: I18n[] = [draft.title, draft.description, draft.thankYou];
  for (const section of draft.sections) {
    fields.push(section.title, section.description);
    for (const question of section.questions) {
      fields.push(question.title, question.help);
      if (question.type === 'scale') fields.push(question.scaleMinLabel, question.scaleMaxLabel);
      if (hasChoices(question.type)) fields.push(...question.options.map(option => option.label));
    }
  }
  return fields.filter(texts => trimText(texts[PRIMARY_LANG]) && !trimText(texts[code])).length;
}

/**
 * @description The local value of a date-time field (`YYYY-MM-DDTHH:mm`) of an ISO time.
 * @param iso Time of the API (UTC with the offset) or null.
 */
export function toLocalInput(iso: string | null | undefined): string {
  if (!iso) return '';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

/**
 * @description The ISO time of a local date-time field ('' = null).
 * @param local Value of the field.
 */
export function fromLocalInput(local: string): string | null {
  if (!local) return null;
  const date = new Date(local);
  return Number.isNaN(date.getTime()) ? null : date.toISOString();
}

/**
 * @description A slug of a title (lower-case words without diacritics joined by dashes).
 * @param title The title.
 */
export function slugOf(title: string): string {
  return title.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
    .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 100).replace(/-+$/, '');
}

/**
 * @description Moves an item of a list one place up or down (in place).
 * @param list The list.
 * @param index Position of the item.
 * @param step -1 up, 1 down.
 * @returns Whether it moved.
 */
export function moveItem<T>(list: T[], index: number, step: -1 | 1): boolean {
  const target = index + step;
  if (index < 0 || index >= list.length || target < 0 || target >= list.length) return false;
  [list[index], list[target]] = [list[target], list[index]];
  return true;
}

/**
 * @description A copy of a question as a new one (new keys, no ids; the jumps kept).
 * @param question The question.
 */
export function copyQuestion(question: QuestionDraft): QuestionDraft {
  return {
    ...question,
    uid: newUid('q'), id: null,
    title: { ...question.title }, help: { ...question.help },
    scaleMinLabel: { ...question.scaleMinLabel }, scaleMaxLabel: { ...question.scaleMaxLabel },
    options: question.options.map(option => ({ ...option, uid: newUid('o'), id: null, label: { ...option.label } })),
  };
}

/**
 * @description Changes the type of a question: a choice type gets one empty choice when it has
 *   none, the jumps are cleared when the new type cannot jump, the range is cleared.
 * @param question The question (changed in place).
 * @param type The new type.
 */
export function changeType(question: QuestionDraft, type: QuestionType): void {
  // a range belongs to one type (a number is no day) - a kept one would be invisible in the new
  // fields and block publishing (re-audit N2)
  if (question.type !== type) {
    question.rangeMin = '';
    question.rangeMax = '';
  }
  question.type = type;
  if (hasChoices(type) && !question.options.length) question.options.push(newOption());
  if (!canJump(type)) question.options.forEach(option => { option.goTo = null; });
  if (!hasChoices(type)) question.allowOther = false;
}

/** A section of the public shape of the preview (the shape of SurveyStructure::forPublic of the API). */
export interface PreviewSection {
  id: number;
  title: string;
  description: string;
  next: number | 'end' | null;
  questions: {
    id: number; type: QuestionType; required: boolean; allow_other: boolean; title: string; help: string;
    scale: { min: number; max: number; min_label: string; max_label: string } | null;
    range: { min: string | null; max: string | null } | null;
    options: { id: number; label: string; go_to: number | 'end' | null }[];
  }[];
}

/**
 * @description The editor as the public page gets a survey (SurveyPublicController::payload) - the
 *   preview shows the unsaved changes too. New rows get temporary ids (negative, unique), the jumps
 *   point to the ids of the sections.
 * @param draft The editor.
 * @param lang Language of the texts (Czech where a text misses).
 * @param slug Address of the survey.
 */
export function toPreviewSurvey(draft: SurveyDraft, lang: string, slug: string): {
  closed: false; preview: true; slug: string; lang: string; title: string; description: string; thank_you: string;
  closes_at: string | null; sections: PreviewSection[];
} {
  let temp = 0;
  const idOf = (id: number | null) => id ?? --temp;
  const sectionIds = new Map(draft.sections.map(section => [section.key, idOf(section.id)]));
  const target = (key: string | null): number | 'end' | null => key === END ? END : key === null ? null : sectionIds.get(key) ?? null;
  return {
    closed: false, preview: true, slug, lang,
    title: pickText(draft.title, lang), description: pickText(draft.description, lang), thank_you: pickText(draft.thankYou, lang),
    closes_at: fromLocalInput(draft.closesAt),
    sections: draft.sections.map(section => ({
      id: sectionIds.get(section.key)!,
      title: pickText(section.title, lang),
      description: pickText(section.description, lang),
      next: target(section.next),
      questions: section.questions.map(question => ({
        id: idOf(question.id),
        type: question.type,
        required: question.required,
        allow_other: hasChoices(question.type) && question.allowOther,
        title: pickText(question.title, lang),
        help: pickText(question.help, lang),
        scale: question.type === 'scale' ? {
          min: question.scaleMin, max: question.scaleMax,
          min_label: pickText(question.scaleMinLabel, lang), max_label: pickText(question.scaleMaxLabel, lang),
        } : null,
        range: hasRange(question.type) && (rangeValue(question.type, question.rangeMin) !== null || rangeValue(question.type, question.rangeMax) !== null)
          ? { min: rangeValue(question.type, question.rangeMin), max: rangeValue(question.type, question.rangeMax) } : null,
        options: hasChoices(question.type) ? question.options.map(option => ({
          id: idOf(option.id), label: pickText(option.label, lang), go_to: canJump(question.type) ? target(option.goTo) : null,
        })) : [],
      })),
    })),
  };
}

/**
 * @description A number with its word in the right form of the admin language (never "1
 *   otázek"): the text `<path>_<form>` by Intl.PluralRules (one, few, many, other), else
 *   `<path>_other`, else `<path>`; `{count}` and the other placeholders replaced. (The same rule as
 *   the other apps - an app never imports another one.)
 * @param i18n Texts of the administration (findValue answers null for a missing text).
 * @param path Path of the text without the form (`surveys-list.questions_count`).
 * @param count The number.
 * @param params More placeholders ({name}…).
 * @returns E.g. "1 otázka", "3 otázky", "5 otázek".
 */
export function pluralText(i18n: { getValue(path: string): string; findValue(path: string): string | null; getDateLocale(): string },
                           path: string, count: number, params: Record<string, string | number> = {}): string {
  let form: string;
  try {
    form = new Intl.PluralRules(i18n.getDateLocale()).select(count);
  } catch {
    form = 'other';
  }
  const values: Record<string, string | number> = { count, n: count, ...params };
  const fill = (text: string) => text.replace(/\{(\w+)\}/g, (whole, key: string) => (key in values ? String(values[key]) : whole));
  for (const candidate of [`${path}_${form}`, `${path}_other`]) {
    const text = i18n.findValue(candidate);
    if (text) return fill(text);
  }
  return fill(i18n.getValue(path));
}
