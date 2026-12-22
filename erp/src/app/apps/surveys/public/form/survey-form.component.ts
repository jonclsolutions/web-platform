/**
 * @file survey-form.component.ts
 * @path src/app/apps/surveys/public/form/survey-form.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The form of one survey, part by part like a form builder: the title and the
 *   introduction, one section at a time (its title, description and questions), the progress,
 *   Back / Next - the next part follows the jumps of the answers (only forward), the last part has
 *   Send. Every type of question: a short answer, a paragraph, an e-mail, a number, a date, a
 *   linear scale (buttons from - to with their labels), a single choice and checkboxes (with
 *   "Other…" and its own text), a drop-down (also with "Other…"). The answers of a part are checked
 *   before going on (the same rules as the API, which checks again); a problem is told at its
 *   question and the first one gets the focus. The page around sends the answers (`send`) and may
 *   mark the problems of the API (`serverProblems`). The captcha is part of the form (not in the
 *   preview). The answers and the part are kept in the tab (`storageKey`, sessionStorage) - a
 *   reload, a lost connection or a failed captcha never loses them; a non-required single choice /
 *   scale can be cleared; a long text shows its counter near the limit; a number / date shows its
 *   range; inside a frame every move tells the parent page to scroll to the frame.
 * @note Shared by the survey page and the preview of the administration (`preview` - nothing is
 *   sent; the page shows the thank-you instead).
 * @dependencies surveys-public.models.ts, CaptchaComponent.
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, ElementRef, EventEmitter, Input, OnChanges, Output, SimpleChanges, ViewChild, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { CaptchaComponent } from '../../../../shared/components/captcha/captcha.component';
import { reportEmbedNavigation } from '../../../../shared/utils/embed-height';
import { SURVEY_EMBEDDED } from '../surveys-public.service';
import {
  AnswerValue, MAX_LONG, MAX_OTHER, MAX_SHORT, OTHER, PublicSurvey, PublicSurveyQuestion, PublicSurveySection, SurveyAnswers,
  answerProblem, clearProgress, fillText, fitProgress, formatMoment, isLinear, loadProgress, localeOf, nextIndex, pathOf,
  responseBody, saveProgress,
} from '../surveys-public.models';

/** What the form sends: the body of a response without the captcha. */
export interface SurveyFormSubmission {
  answers: Record<number, AnswerValue>;
  other: Record<number, string>;
}

@Component({
  selector: 'app-survey-form',
  standalone: true,
  imports: [FormsModule, RouterLink, CaptchaComponent],
  templateUrl: './survey-form.component.html',
  styleUrls: ['../survey-theme.css', './survey-form.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SurveyFormComponent implements OnChanges {
  private readonly cd = inject(ChangeDetectorRef);
  private readonly host = inject(ElementRef<HTMLElement>);
  /** Inside a frame of another page (a move tells it to scroll to the frame). */
  private readonly embedded = inject(SURVEY_EMBEDDED);

  /** The survey (open) with its sections. */
  @Input({ required: true }) survey!: PublicSurvey;
  /** Texts `survey` of the module surveys. */
  @Input() texts: Record<string, string> | null = null;
  /** Texts `errors` of the module surveys. */
  @Input() errorTexts: Record<string, string> | null = null;
  /** The preview of the administration (no captcha, nothing sent). */
  @Input() preview = false;
  /** A response is being sent. */
  @Input() sending = false;
  /** Key of the refusal of the last sending (texts `errors`), null = none. */
  @Input() errorKey: string | null = null;
  /** Problems of the answers of the API: question id → key. */
  @Input() serverProblems: Record<number, string> = {};
  /** Key of the answers kept in the tab (null = nothing kept). */
  @Input() storageKey: string | null = null;
  /** The answers to send (the last part is complete). */
  @Output() readonly send = new EventEmitter<SurveyFormSubmission>();

  @ViewChild(CaptchaComponent) captcha?: CaptchaComponent;

  readonly maxShort = MAX_SHORT;
  readonly maxLong = MAX_LONG;
  readonly maxOther = MAX_OTHER;
  readonly other = OTHER;

  /** The answers. */
  answers: SurveyAnswers = { values: {}, other: {} };
  /** Position of the shown section. */
  current = 0;
  /** Positions of the sections before the shown one (Back). */
  private history: number[] = [];
  /** Problems of the shown part: question id → key. */
  problems: Record<number, string> = {};
  /** Questions whose "Other…" was chosen by typing its text (cleared text = unchosen again). */
  private autoOther = new Set<number>();

  /**
   * @description A survey: the kept answers of the tab (fitted to it), else a new survey starts
   *   from its first part; problems of the API are shown.
   */
  ngOnChanges(changes: SimpleChanges): void {
    if (changes['survey'] || changes['storageKey']) {
      const kept = loadProgress(this.storageKey);
      if (kept && this.survey) {
        const fitted = fitProgress(this.sections, kept);
        this.answers = { values: fitted.values, other: fitted.other };
        this.current = fitted.current;
        this.history = fitted.history;
        this.autoOther = new Set(fitted.auto ?? []);
        this.cd.markForCheck();
      } else if (changes['survey'] && !changes['survey'].firstChange && changes['survey'].previousValue?.slug !== this.survey?.slug) {
        this.restart();
      }
    }
    if (changes['serverProblems'] && Object.keys(this.serverProblems ?? {}).length) {
      this.showServerProblems();
    }
  }

  /** The sections of the survey. */
  get sections(): PublicSurveySection[] {
    return this.survey?.sections ?? [];
  }

  /** The shown section. */
  get section(): PublicSurveySection | null {
    return this.sections[this.current] ?? null;
  }

  /** Whether the shown part is the last one on the path (Send instead of Next). */
  get isLast(): boolean {
    return !this.sections.length || nextIndex(this.sections, this.current, this.answers) < 0;
  }

  /**
   * @description The progress: "Část 2 z 3" when the path never branches, else only "Část 2" (a
   *   later answer may add or skip parts - a total would change under the respondent's hands).
   */
  get progress(): string {
    const path = pathOf(this.sections, this.answers);
    const position = Math.max(0, path.indexOf(this.current)) + 1;
    return isLinear(this.sections)
      ? fillText(this.texts?.['progress'], { n: position, total: Math.max(path.length, position) })
      : fillText(this.texts?.['progress_open'], { n: position });
  }

  /** Whether something is answered (the warning before leaving the page). */
  get hasAnswers(): boolean {
    return Object.values(this.answers.values).some(value => value !== null && value !== '' && !(Array.isArray(value) && !value.length));
  }

  /** Locale of the page (the date field). */
  get locale(): string {
    return localeOf(this.survey?.lang ?? 'cz');
  }

  /** Whether the survey has a required question (the note "* povinná otázka"). */
  get hasRequired(): boolean {
    return this.sections.some(section => section.questions.some(question => question.required));
  }

  /** The note of the closing date ('' without one). */
  get closesNote(): string {
    const when = formatMoment(this.survey?.closes_at, this.survey?.lang ?? 'cz');
    return when ? fillText(this.texts?.['closes_note'], { date: when }) : '';
  }

  /**
   * @description The text of a problem of a question.
   * @param question The question.
   */
  problemText(question: PublicSurveyQuestion): string {
    const key = this.problems[question.id];
    return key ? (this.errorTexts?.[key] ?? this.errorTexts?.['invalid'] ?? '') : '';
  }

  /**
   * @description The hint of the range of a number / date question ('' = no range).
   * @param question The question.
   */
  rangeHint(question: PublicSurveyQuestion): string {
    const { min, max } = question.range ?? { min: null, max: null };
    if (min === null && max === null) return '';
    const show = (value: string | null) => value === null ? ''
      : question.type === 'date' ? this.formatDay(value) : value.replace('.', this.locale === 'cs' ? ',' : '.');
    const one = min !== null ? 'range_min' : 'range_max';
    // a date says "Nejdříve / Nejpozději" ("Nejméně 1. 1. 2020" would read oddly)
    const key = min !== null && max !== null ? 'range_between' : question.type === 'date' ? `${one}_date` : one;
    return fillText(this.texts?.[key], { min: show(min), max: show(max) });
  }

  /**
   * @description Whether a question can be cleared (a non-required single choice / scale with an
   *   answer - a radio cannot be unticked by itself).
   * @param question The question.
   */
  canClear(question: PublicSurveyQuestion): boolean {
    return !question.required && (question.type === 'single' || question.type === 'scale')
      && this.answers.values[question.id] !== null && this.answers.values[question.id] !== undefined;
  }

  /**
   * @description Clears the answer of a question (and its own text of "Other…").
   * @param question The question.
   */
  clear(question: PublicSurveyQuestion): void {
    this.autoOther.delete(question.id);
    const { [question.id]: _gone, ...other } = this.answers.other;
    this.answers = { values: { ...this.answers.values, [question.id]: null }, other };
    this.clearProblem(question);
    this.keep();
  }

  /**
   * @description The counter of a text answer near its limit ('' below 80 %).
   * @param question A short / long text question.
   */
  counter(question: PublicSurveyQuestion): string {
    const limit = question.type === 'long_text' ? MAX_LONG : MAX_SHORT;
    const length = this.textOf(question).length;
    return length >= limit * 0.8 ? `${length} / ${limit}` : '';
  }

  /**
   * @description Steps of a scale.
   * @param question A scale question.
   */
  steps(question: PublicSurveyQuestion): number[] {
    const out: number[] = [];
    for (let value = question.scale?.min ?? 1; value <= (question.scale?.max ?? 5); value++) out.push(value);
    return out;
  }

  /**
   * @description Sets the answer of a question (and clears its problem).
   * @param question The question.
   * @param value The answer.
   */
  set(question: PublicSurveyQuestion, value: AnswerValue): void {
    this.answers = { ...this.answers, values: { ...this.answers.values, [question.id]: value } };
    this.clearProblem(question);
    this.keep();
  }

  /**
   * @description Sets the own text of "Other…" (a choice question chooses "Other…" with it).
   * @param question The question.
   * @param text The text.
   */
  setOther(question: PublicSurveyQuestion, text: string): void {
    this.answers = { ...this.answers, other: { ...this.answers.other, [question.id]: text } };
    if (text.trim() && !this.isChecked(question, OTHER)) {
      if (question.type === 'multiple') this.toggle(question, OTHER); else this.set(question, OTHER);
      this.autoOther.add(question.id);
    } else if (!text.trim() && this.autoOther.has(question.id) && this.isChecked(question, OTHER) && question.type !== 'select') {
      // "Other…" chosen only by typing: an emptied text unchooses it again (no "write your own answer" error)
      this.autoOther.delete(question.id);
      if (question.type === 'multiple') this.toggle(question, OTHER); else this.set(question, null);
    }
    this.clearProblem(question);
    this.keep();
  }

  /**
   * @description Ticks / unticks a checkbox.
   * @param question A checkbox question.
   * @param value Option id or 'other'.
   */
  toggle(question: PublicSurveyQuestion, value: number | string): void {
    if (value === OTHER) this.autoOther.delete(question.id);
    const current = Array.isArray(this.answers.values[question.id]) ? [...this.answers.values[question.id] as (number | string)[]] : [];
    const index = current.indexOf(value);
    if (index >= 0) current.splice(index, 1); else current.push(value);
    this.set(question, current);
  }

  /**
   * @description Whether a value is chosen.
   * @param question The question.
   * @param value Option id, 'other' or a step of a scale.
   */
  isChecked(question: PublicSurveyQuestion, value: number | string): boolean {
    const answer = this.answers.values[question.id];
    return Array.isArray(answer) ? answer.includes(value) : answer === value;
  }

  /**
   * @description The value of a text field.
   * @param question The question.
   */
  textOf(question: PublicSurveyQuestion): string {
    const value = this.answers.values[question.id];
    return typeof value === 'string' ? value : '';
  }

  /**
   * @description The own text of "Other…" of a question ('' = none).
   * @param question The question.
   */
  otherText(question: PublicSurveyQuestion): string {
    return this.answers.other[question.id] ?? '';
  }

  /**
   * @description The chosen value of a drop-down ('' = nothing).
   * @param question A drop-down question.
   */
  selectValue(question: PublicSurveyQuestion): string {
    const value = this.answers.values[question.id];
    return value === null || value === undefined ? '' : String(value);
  }

  /**
   * @description A change of a drop-down.
   * @param question A drop-down question.
   * @param value The value of the select ('' / 'other' / an id).
   */
  choose(question: PublicSurveyQuestion, value: string): void {
    this.set(question, value === '' ? null : value === OTHER ? OTHER : Number(value));
  }

  /** @description Next part (after the check of the shown one). */
  next(): void {
    if (!this.checkPart()) return;
    const target = nextIndex(this.sections, this.current, this.answers);
    if (target < 0) return;
    this.history.push(this.current);
    this.current = target;
    this.keep();
    this.afterMove();
  }

  /** @description The previous part (the answers stay). */
  back(): void {
    const previous = this.history.pop();
    if (previous === undefined) return;
    this.current = previous;
    this.problems = {};
    this.keep();
    this.afterMove();
  }

  /** @description Sends the answers of the path (after the check of the last part). */
  submit(): void {
    if (this.sending || !this.checkPart()) return;
    this.send.emit(responseBody(this.sections, this.answers));
  }

  /** @description Back to the first part with no answers (the preview "Projít znovu"); forgets the kept ones. */
  restart(): void {
    this.answers = { values: {}, other: {} };
    this.current = 0;
    this.history = [];
    this.problems = {};
    this.autoOther.clear();
    clearProgress(this.storageKey);
    this.cd.markForCheck();
  }

  /** @description Reloads the page (the captcha failed to load - the answers are kept in the tab). */
  reloadPage(): void {
    this.keep();
    window.location.reload();
  }

  /** @description Keeps the answers (but an e-mail) and the part in the tab. */
  private keep(): void {
    // an e-mail is personal data: never kept in the tab (a shared computer), only in the form itself
    // (security audit 2026-12-22 S6) - after a reload the respondent types it again
    const emails = new Set(this.sections.flatMap(section => section.questions.filter(question => question.type === 'email').map(question => question.id)));
    const values = Object.fromEntries(Object.entries(this.answers.values).filter(([id]) => !emails.has(Number(id))));
    saveProgress(this.storageKey, {
      values, other: this.answers.other, current: this.current, history: this.history, auto: [...this.autoOther],
    });
  }

  /**
   * @description A day Y-m-d in the language of the page.
   * @param day The day.
   */
  private formatDay(day: string): string {
    const date = new Date(`${day}T12:00:00`);
    return Number.isNaN(date.getTime()) ? day : new Intl.DateTimeFormat(this.locale, { day: 'numeric', month: 'numeric', year: 'numeric' }).format(date);
  }

  /**
   * @description Checks the questions of the shown part; the first problem gets the focus.
   * @returns Whether the part is fine.
   */
  private checkPart(): boolean {
    const problems: Record<number, string> = {};
    for (const question of this.section?.questions ?? []) {
      const problem = answerProblem(question, this.answers.values[question.id], this.answers.other[question.id]);
      if (problem) problems[question.id] = problem;
    }
    this.problems = problems;
    this.cd.markForCheck();
    const first = Object.keys(problems)[0];
    if (first) this.focusSoon(`#sq-${first}`);
    return !first;
  }

  /** @description Shows the problems of the API on the part of their first question. */
  private showServerProblems(): void {
    const ids = Object.keys(this.serverProblems).map(Number);
    const position = this.sections.findIndex(section => section.questions.some(question => ids.includes(question.id)));
    if (position >= 0 && position !== this.current) {
      this.history = pathOf(this.sections, this.answers).filter(index => index < position);
      this.current = position;
    }
    this.problems = { ...this.serverProblems };
    this.cd.markForCheck();
    this.focusSoon(`#sq-${ids[0]}`);
  }

  /**
   * @description Clears the problem of a question.
   * @param question The question.
   */
  private clearProblem(question: PublicSurveyQuestion): void {
    if (this.problems[question.id]) {
      const { [question.id]: _gone, ...rest } = this.problems;
      this.problems = rest;
    }
    this.cd.markForCheck();
  }

  /** @description After a move: the top of the form in view, its heading focused. */
  private afterMove(): void {
    this.problems = {};
    this.cd.markForCheck();
    this.focusSoon('.sp-form-part', true);
    // inside a frame the page scrolls the frame into view (the top of the new part, not the middle of a long frame)
    if (this.embedded) reportEmbedNavigation(window);
  }

  /**
   * @description Moves the focus to an element after the render (brought into view).
   * @param selector Element of the form.
   * @param top Bring its top into view.
   */
  private focusSoon(selector: string, top = false): void {
    setTimeout(() => {
      const target = this.host.nativeElement.querySelector(selector) as HTMLElement | null;
      if (!target) return;
      const calm = typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches;
      target.scrollIntoView?.({ block: top ? 'start' : 'center', behavior: calm ? 'auto' : 'smooth' });
      target.focus?.({ preventScroll: true });
    });
  }
}
