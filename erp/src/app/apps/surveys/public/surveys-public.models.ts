/**
 * @file surveys-public.models.ts
 * @path src/app/apps/surveys/public/surveys-public.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shapes of the public survey API (SurveyPublicController - the texts already in the
 *   language of the page) and the helpers of the form: the path of the sections along the jumps,
 *   the check of one answer (the same rules as SurveyFlow of the API - the server checks again),
 *   the body of a response, the text of an error of the API, the locale of the page, the plural
 *   forms of a text and the answers kept in the tab (sessionStorage) while filling in.
 * @note A jump goes only forward or to the end (SurveyStructure of the API) - the path always ends.
 */

import { publicFormErrorKey } from '../../../shared/utils/public-form-errors';
import { urlCodeOfLanguage } from '../../../shared/utils/language-url';

/** Jump to the end of the survey. */
export const END = 'end';

/** The choice "Other…" in an answer. */
export const OTHER = 'other';

/** Longest answers (SurveyFlow of the API). */
export const MAX_SHORT = 500;
export const MAX_LONG = 5000;
export const MAX_OTHER = 500;

export type PublicQuestionType = 'short_text' | 'long_text' | 'single' | 'multiple' | 'select' | 'scale' | 'number' | 'date' | 'email';

/** A choice of a question. */
export interface PublicSurveyOption {
  id: number;
  label: string;
  /** Jump of a single choice / drop-down: null, 'end' or the id of a later section. */
  go_to: number | 'end' | null;
}

/** A question. */
export interface PublicSurveyQuestion {
  id: number;
  type: PublicQuestionType;
  required: boolean;
  allow_other: boolean;
  title: string;
  help: string;
  scale: { min: number; max: number; min_label: string; max_label: string } | null;
  /** Range of a number (numbers) / date (Y-m-d) question; null / a missing bound = no limit. */
  range?: { min: string | null; max: string | null } | null;
  options: PublicSurveyOption[];
}

/** A section (one part of the form). */
export interface PublicSurveySection {
  id: number;
  title: string;
  description: string;
  /** Where it continues without a jump: null (the next section), 'end' or a later section id. */
  next: number | 'end' | null;
  questions: PublicSurveyQuestion[];
}

/** A survey of the public page (or of the preview of the administration). */
export interface PublicSurvey {
  closed: boolean;
  slug: string;
  lang: string;
  title: string;
  description?: string;
  thank_you?: string;
  closes_at?: string | null;
  sections?: PublicSurveySection[];
  preview?: boolean;
}

/** A survey of the list of the open public ones. */
export interface PublicSurveySummary {
  slug: string;
  title: string;
  description: string;
  closes_at: string | null;
  questions: number;
}

/** The survey of the secret link opened in this tab (the card at the start of the list). */
export interface LinkedSurveySummary extends PublicSurveySummary {
  token: string;
}

/** Status of the public pages. */
export interface PublicSurveysStatus {
  is_surveys_active: boolean;
  maintenance_message: string | null;
  show_footer_copyright?: boolean;
}

/** One answer of the form: a text, a choice id, the ids / 'other' of the checkboxes. */
export type AnswerValue = string | number | (number | string)[] | null;

/** The answers of the form: question id → value; the own texts of "Other…". */
export interface SurveyAnswers {
  values: Record<number, AnswerValue>;
  other: Record<number, string>;
}

/**
 * @description A text with its placeholders filled (`{year}` → 2026).
 * @param text The text (a missing one = '').
 * @param params The values.
 */
export function fillText(text: unknown, params: Record<string, string | number> = {}): string {
  const value = typeof text === 'string' ? text : '';
  return value.replace(/\{(\w+)\}/g, (whole, key: string) => (key in params ? String(params[key]) : whole));
}

/**
 * @description A text in the plural form of a count: the key `<base>_<rule>` of Intl.PluralRules
 *   of the language (cz: one / few / many / other, en: one / other), then `<base>_other`, then
 *   `<base>`; `{count}` is filled.
 * @param texts The texts.
 * @param base Key without the form.
 * @param count The count.
 * @param lang Language (translation code: cz, en…).
 * @param params More placeholders.
 */
export function pluralText(texts: Record<string, unknown> | null | undefined, base: string, count: number, lang: string,
                           params: Record<string, string | number> = {}): string {
  let rule = 'other';
  try {
    rule = new Intl.PluralRules(localeOf(lang)).select(count);
  } catch {
    rule = count === 1 ? 'one' : 'other';
  }
  const text = texts?.[`${base}_${rule}`] ?? texts?.[`${base}_other`] ?? texts?.[base];
  return fillText(text, { count, ...params });
}

/**
 * @description Locale of a language of the page for Intl (cz → cs); unknown = English.
 * @param lang Translation code of the page.
 */
export function localeOf(lang: string): string {
  const code = urlCodeOfLanguage(lang || 'en');
  try {
    return Intl.DateTimeFormat.supportedLocalesOf([code]).length ? code : 'en';
  } catch {
    return 'en';
  }
}

/**
 * @description A moment of the API as the local date and time of the page ('' for none).
 * @param iso Time of the API.
 * @param lang Language of the page.
 */
export function formatMoment(iso: string | null | undefined, lang: string): string {
  if (!iso) return '';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  return new Intl.DateTimeFormat(localeOf(lang), { day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(date);
}

/**
 * @description Whether an answer is empty.
 * @param value The value.
 */
export function isEmpty(value: AnswerValue | undefined): boolean {
  return value === null || value === undefined || (typeof value === 'string' && value.trim() === '') || (Array.isArray(value) && value.length === 0);
}

/**
 * @description The section after a section by its answers: the jump of the chosen choice of the
 *   last single choice / drop-down that has one, else "after the section", else the next section.
 * @param sections All sections.
 * @param index Position of the section.
 * @param answers The answers.
 * @returns Position of the next section, or -1 for the end.
 */
export function nextIndex(sections: PublicSurveySection[], index: number, answers: SurveyAnswers): number {
  const section = sections[index];
  let target: number | 'end' | null = null;
  for (const question of section.questions) {
    if (question.type !== 'single' && question.type !== 'select') continue;
    const chosen = question.options.find(option => option.id === Number(answers.values[question.id]));
    if (chosen?.go_to !== null && chosen?.go_to !== undefined) target = chosen.go_to;
  }
  target ??= section.next;
  if (target === END) return -1;
  if (target !== null) {
    const position = sections.findIndex(item => item.id === target);
    if (position > index) return position;
  }
  return index + 1 < sections.length ? index + 1 : -1;
}

/**
 * @description The positions of the sections the respondent goes through (from the first one).
 * @param sections All sections.
 * @param answers The answers.
 */
export function pathOf(sections: PublicSurveySection[], answers: SurveyAnswers): number[] {
  const path: number[] = [];
  let index = sections.length ? 0 : -1;
  while (index >= 0 && index < sections.length && !path.includes(index)) {
    path.push(index);
    index = nextIndex(sections, index, answers);
  }
  return path;
}

/**
 * @description The problem of one answer (the keys of the texts `errors`), null when fine.
 * @param question The question.
 * @param value Its answer.
 * @param other Own text of "Other…".
 */
export function answerProblem(question: PublicSurveyQuestion, value: AnswerValue | undefined, other: string | undefined): string | null {
  if (isEmpty(value)) return question.required ? 'required' : null;
  const text = typeof value === 'string' ? value.trim() : '';
  switch (question.type) {
    case 'short_text': return text.length > MAX_SHORT ? 'too_long' : null;
    case 'long_text': return text.length > MAX_LONG ? 'too_long' : null;
    case 'email': return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(text) && text.length <= 254 ? null : 'email';
    case 'number': {
      const plain = text.replace(/\s/g, '').replace(',', '.');
      if (!/^-?\d+(\.\d+)?$/.test(plain)) return 'number';
      const number = Number(plain);
      const { min, max } = question.range ?? { min: null, max: null };
      return (min !== null && min !== undefined && number < Number(min)) || (max !== null && max !== undefined && number > Number(max)) ? 'out_of_range' : null;
    }
    case 'date': {
      const [y, m, d] = text.split('-').map(Number);
      const day = new Date(Date.UTC(y, (m ?? 0) - 1, d ?? 0));
      // a real day only (JS would roll 2026-02-30 over to March - the API refuses it)
      if (!/^\d{4}-\d{2}-\d{2}$/.test(text) || day.getUTCFullYear() !== y || day.getUTCMonth() !== m - 1 || day.getUTCDate() !== d) return 'date';
      const { min, max } = question.range ?? { min: null, max: null };
      return (min && text < min) || (max && text > max) ? 'out_of_range' : null;
    }
    case 'scale': {
      const number = Number(value);
      return question.scale && Number.isInteger(number) && number >= question.scale.min && number <= question.scale.max ? null : 'invalid';
    }
    default: {
      const picked = Array.isArray(value) ? value : [value];
      if (picked.includes(OTHER)) {
        const own = (other ?? '').trim();
        if (!own) return 'other_required';
        if (own.length > MAX_OTHER) return 'too_long';
      }
      return null;
    }
  }
}

/**
 * @description The body of a response: only the answers of the sections on the path (the others
 *   were not shown), the texts trimmed, a number with a dot, "Other…" with its text.
 * @param sections All sections.
 * @param answers The answers.
 */
export function responseBody(sections: PublicSurveySection[], answers: SurveyAnswers): { answers: Record<number, AnswerValue>; other: Record<number, string> } {
  const out: Record<number, AnswerValue> = {};
  const other: Record<number, string> = {};
  for (const index of pathOf(sections, answers)) {
    for (const question of sections[index].questions) {
      const value = answers.values[question.id];
      if (isEmpty(value)) continue;
      out[question.id] = typeof value === 'string'
        ? (question.type === 'number' ? value.replace(/\s/g, '').replace(',', '.') : value.trim())
        : value;
      const picked = Array.isArray(value) ? value : [value];
      if (picked.includes(OTHER)) other[question.id] = (answers.other[question.id] ?? '').trim();
    }
  }
  return { answers: out, other };
}

/**
 * @description The texts key of a refused response: the captcha, too many requests, closed, the
 *   answers (422), the network, otherwise generic.
 * @param err The error of the request.
 */
export function surveyErrorKey(err: unknown): string {
  if (publicFormErrorKey(err) === 'captcha') return 'captcha';
  const failure = err as { status?: number; error?: { error_code?: unknown; errors?: unknown } } | null | undefined;
  if (failure?.error?.error_code === 'SURVEY_CLOSED' || failure?.status === 409) return 'closed';
  if (failure?.status === 0) return 'network';
  if (failure?.status === 429) return 'too_many_requests';
  if (failure?.status === 422 && failure?.error?.errors) return 'check_fields';
  return 'generic';
}

/**
 * @description The problems of the answers of a 422 answer of the API: question id → key.
 * @param err The error of the request.
 */
export function serverProblems(err: unknown): Record<number, string> {
  const errors = (err as { error?: { errors?: Record<string, unknown> } } | null)?.error?.errors ?? {};
  const out: Record<number, string> = {};
  for (const [field, messages] of Object.entries(errors)) {
    const match = /^answers\.(\d+)$/.exec(field);
    const code = Array.isArray(messages) ? messages[0] : null;
    if (match && typeof code === 'string') out[Number(match[1])] = ['required', 'invalid', 'too_long', 'other_required', 'out_of_range'].includes(code) ? code : 'invalid';
  }
  return out;
}

/** What is kept in the tab while filling in (the answers survive a reload, a lost connection…). */
export interface SurveyProgress {
  values: Record<number, AnswerValue>;
  other: Record<number, string>;
  current: number;
  history: number[];
  /** Questions whose "Other…" was chosen by typing its text (an emptied text unchooses it). */
  auto?: number[];
}

/** Prefix of the keys of sessionStorage. */
export const PROGRESS_PREFIX = 'jsw-survey:';

/**
 * @description The kept answers of a survey (null = none, unreadable or blocked storage). Only
 *   sessionStorage of this tab - gone when the tab closes; nothing leaves the device (the storage
 *   is strictly needed for the form the respondent fills in - no consent, ePrivacy art. 5(3)).
 * @param key Key of the survey (`slug:<slug>`, `link:<token>`, `preview:<slug>`).
 */
export function loadProgress(key: string | null): SurveyProgress | null {
  if (!key) return null;
  try {
    const data = JSON.parse(sessionStorage.getItem(PROGRESS_PREFIX + key) ?? 'null') as SurveyProgress | null;
    return data && typeof data === 'object' && data.values && typeof data.values === 'object' ? {
      values: data.values,
      other: data.other && typeof data.other === 'object' ? data.other : {},
      current: Number.isInteger(data.current) ? data.current : 0,
      history: Array.isArray(data.history) ? data.history.filter(Number.isInteger) : [],
      auto: Array.isArray(data.auto) ? data.auto.filter(Number.isInteger) : [],
    } : null;
  } catch {
    return null;
  }
}

/**
 * @description Keeps the answers of a survey in the tab (nothing when the storage is blocked).
 * @param key Key of the survey.
 * @param progress The answers and the part.
 */
export function saveProgress(key: string | null, progress: SurveyProgress): void {
  if (!key) return;
  try {
    sessionStorage.setItem(PROGRESS_PREFIX + key, JSON.stringify(progress));
  } catch {
    // a full or blocked storage - the form works without it
  }
}

/**
 * @description Forgets the kept answers of a survey (sent, or "Projít znovu").
 * @param key Key of the survey.
 */
export function clearProgress(key: string | null): void {
  if (!key) return;
  try {
    sessionStorage.removeItem(PROGRESS_PREFIX + key);
  } catch {
    // a blocked storage - nothing was kept
  }
}

/**
 * @description The kept answers fitted to the survey as it is now: only its questions, the part
 *   and the way back only within its sections (a changed survey never breaks the form).
 * @param sections The sections.
 * @param progress The kept answers.
 */
export function fitProgress(sections: PublicSurveySection[], progress: SurveyProgress): SurveyProgress {
  const ids = new Set(sections.flatMap(section => section.questions.map(question => question.id)));
  const keep = <T>(record: Record<number, T>) => Object.fromEntries(Object.entries(record).filter(([id]) => ids.has(Number(id)))) as Record<number, T>;
  const inside = (index: number) => index >= 0 && index < sections.length;
  const current = inside(progress.current) ? progress.current : 0;
  return {
    values: keep(progress.values), other: keep(progress.other), current,
    history: current ? progress.history.filter(index => inside(index) && index < current) : [],
    auto: (progress.auto ?? []).filter(id => ids.has(id)),
  };
}

/**
 * @description Whether the path of a survey never branches (no jump of a choice, no "after the
 *   section") - only then the progress can say "Part 2 of 3".
 * @param sections The sections.
 */
export function isLinear(sections: PublicSurveySection[]): boolean {
  return sections.every(section => section.next === null && section.questions.every(question => question.options.every(option => option.go_to === null)));
}
