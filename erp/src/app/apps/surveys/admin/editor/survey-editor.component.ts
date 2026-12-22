/**
 * @file survey-editor.component.ts
 * @path src/app/apps/surveys/admin/editor/survey-editor.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The editor of one survey (/admin/surveys/surveys/:id) - a form builder on one page:
 *   - the texts (title, description, thank-you message) per language of the surveys (a language
 *     bar like the other texts of the admin: flag, code, the number of the texts missing);
 *   - the publication: visibility (public address / secret link only), the address, the closing
 *     date, the links to copy, the state (publish, close, open again), duplicate, delete;
 *   - the sections with their questions (nine types; choices with "Other…"; a scale with its
 *     labels), "after this section" and the jumps of a choice (only to a LATER section or the end);
 *     moving, copying and removing the rows;
 *   - the texts of one language as a JSON file (export → translate → import into another language).
 *   The eye opens the preview - the real public page with the current (also unsaved) form.
 *   A published or closed survey shows its questions read-only (they never change - the answers
 *   keep their meaning); only the visibility and the closing date are saved. Everything is saved at
 *   once by the save bar; leaving with unsaved changes asks first. A locked survey is dimmed with
 *   a lock and offers "Duplikovat a upravit"; the questions move by their arrows or by dragging
 *   their handle (also into another section); a number / date question has its range; a required
 *   e-mail question warns (the answers stop being anonymous); publishing a survey that asks for an
 *   e-mail checks that the privacy policy is published.
 * @dependencies
 * - DataHandler: surveys/surveys/:id (GET / PUT / DELETE), …/publish, …/close, …/reopen,
 *   …/duplicate, …/link, …/texts (POST); languages/surveys (cached by ResourceCacheService);
 *   public/legal/gdpr (whether the privacy policy is published - 404 = not yet).
 * - HttpClient: the JSON file of the texts as a download (a blob - DataHandler unwraps `data`).
 * - ConfirmDialogService / AlertDialogService: questions and results.
 * - unsavedTextsGuard (route): `confirmLeave()` before leaving with unsaved changes.
 * - surveys.models.ts: the shapes, the payload and the checks.
 * @note The API checks everything again (SurveyStructure); the page checks first so the person
 *   sees the mistakes at their fields in their language.
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, HostListener, OnInit, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import { GenericTableService } from '../../../../core/services/generic-table.service';
import { ResourceCacheService } from '../../../../core/services/resource-cache.service';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { LeaveConfirmable } from '../../../../admin/components/translation-editor/unsaved-texts.guard';
import { StickyBarDirective } from '../../../../shared/directives/sticky-bar.directive';
import { RecordAuthorshipComponent } from '../../../../admin/components/record-history/record-authorship.component';
import { RowButtonBuilderComponent } from '../../../../admin/components/builders/row-button-builder/row-button-builder.component';
import { RowButton, RowButtonItems, RowButtonLanguage, languageRowButtons } from '../../../../admin/components/builders/row-button-builder/row-button';
import { environment } from '../../../../../environments/environment';
import { SurveyPreviewModalComponent } from '../preview/survey-preview-modal.component';
import {
  DraftProblem, END, I18n, JumpTarget, LIMITS, MAX, OptionDraft, PRIMARY_LANG, QUESTION_TYPES, QuestionDraft, QuestionType,
  SectionDraft, Survey, SurveyDraft, apiProblems, canJump, changeType, copyQuestion, draftProblems, fromLocalInput, hasChoices,
  hasRange, jumpTargets, missingTexts, moveItem, newOption, newQuestion, newSection, pickText, pluralText, repairJumps,
  sectionsPayload, slugOf, toDraft, toLocalInput, trimText, cleanTexts,
} from '../surveys.models';

/** Languages of the bar while the languages of the surveys cannot be loaded. */
const FALLBACK_LANGUAGES: RowButtonLanguage[] = [{ code: PRIMARY_LANG, name: 'Čeština', active: true }];

/** Starts of a scale (SurveyStructure::SCALE_MIN). */
export const SCALE_STARTS: readonly number[] = [0, 1];

/** Ends of a scale (2-10). */
export const SCALE_ENDS: readonly number[] = [2, 3, 4, 5, 6, 7, 8, 9, 10];

@Component({
  selector: 'app-survey-editor',
  standalone: true,
  imports: [FormsModule, RouterLink, PageHeaderComponent, StickyBarDirective, RecordAuthorshipComponent, RowButtonBuilderComponent, SurveyPreviewModalComponent],
  templateUrl: './survey-editor.component.html',
  styleUrls: ['./survey-editor.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SurveyEditorComponent implements OnInit, LeaveConfirmable {
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly dataHandler = inject(DataHandler);
  private readonly http = inject(HttpClient);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly alert = inject(AlertDialogService);
  private readonly confirm = inject(ConfirmDialogService);
  private readonly permissions = inject(PermissionService);
  private readonly tables = inject(GenericTableService);
  private readonly resourceCache = inject(ResourceCacheService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);
  private readonly langButtons = new RowButtonItems();

  readonly types = QUESTION_TYPES;
  readonly scaleStarts = SCALE_STARTS;
  readonly scaleEnds = SCALE_ENDS;
  readonly primaryLang = PRIMARY_LANG;
  readonly end = END;
  readonly max = MAX;
  readonly limits = LIMITS;

  surveyId = 0;
  survey: Survey | null = null;
  draft: SurveyDraft = { title: {}, description: {}, thankYou: {}, slug: '', visibility: 'link', closesAt: '', sections: [] };
  private savedPayload = '';

  loading = true;
  notFound = false;
  saving = false;
  busy = false;
  /** Problems of the last check (shown at the top and at their fields). */
  problems: DraftProblem[] = [];
  /** The window "Náhled" (the eye) is open. */
  showPreview = false;
  /** The link just copied (the button says so for a moment). */
  copied: 'public' | 'link' | null = null;
  /** The question being dragged by its handle (section / question position), null = none. */
  dragging: { section: number; question: number } | null = null;
  /** Where the dragged question would land (before this question; question = length = at the end). */
  dropAt: { section: number; question: number } | null = null;
  /** Time zone of the browser (the closing date is in it). */
  readonly timeZone = (() => {
    try {
      return Intl.DateTimeFormat().resolvedOptions().timeZone || '';
    } catch {
      return '';
    }
  })();

  languages: RowButtonLanguage[] = FALLBACK_LANGUAGES;
  /** Language of the edited texts. */
  lang = PRIMARY_LANG;
  /** Language of the export of the texts / of the import. */
  exportLang = PRIMARY_LANG;
  importLang = 'en';

  /**
   * @description Text of the page section.
   * @param key Key in `surveys-editor`.
   */
  t(key: string): string {
    return this.i18n.getValue(`surveys-editor.${key}`);
  }

  /** Whether the user manages the surveys (otherwise the page is read-only). */
  get canManage(): boolean {
    return this.permissions.hasPermission('surveys-manage');
  }

  /** Whether the user sees the results. */
  get canSeeResults(): boolean {
    return this.permissions.hasPermission('surveys-results-view');
  }

  /** The questions and texts may change (a draft of a manager). */
  get editable(): boolean {
    return !!this.survey?.is_editable && this.canManage;
  }

  /** The title of the header in the language of the administration (Czech where missing - the same name as the list and the results). */
  get headerTitle(): string {
    return this.survey ? (pickText(this.survey.title_i18n, this.i18n.getCurrentLanguage()) || this.survey.title) : '';
  }

  /** Total of the questions. */
  get questionCount(): number {
    return this.draft.sections.reduce((sum, section) => sum + section.questions.length, 0);
  }

  /** "12 otázek" in the right plural form. */
  get questionCountText(): string {
    return pluralText(this.i18n, 'surveys-editor.questions_count', this.questionCount);
  }

  /** The hint of the closing date with the time zone of the browser. */
  get closesAtHint(): string {
    const zone = this.timeZone ? ' ' + this.t('field_closes_at_zone').replace('{zone}', this.timeZone) : '';
    return this.t('field_closes_at_hint') + zone;
  }

  /** Whether the survey asks for an e-mail (publishing checks the privacy policy). */
  get asksForEmail(): boolean {
    return this.draft.sections.some(section => section.questions.some(question => question.type === 'email'));
  }

  /**
   * @description Loads the languages and the survey of the address - again whenever the id of the
   *   address changes: Angular keeps this component for another survey of the same page (Back
   *   after "Duplikovat a upravit", the search, a link), which must never show the previous one
   *   (re-audit 3 T1). Unsaved changes are asked about by the route guard before that.
   */
  ngOnInit(): void {
    this.loadLanguages();
    this.route.paramMap.pipe(takeUntilDestroyed(this.destroyRef)).subscribe(params => {
      const id = Number(params.get('id'));
      if (this.survey && id === this.surveyId) return;
      this.surveyId = id;
      this.survey = null;
      this.notFound = false;
      this.loading = true;
      this.showPreview = false;
      this.problems = [];
      this.cd.markForCheck();
      this.load();
    });
  }

  /** @description Loads the languages of the surveys (switched off ones too); a failure keeps Czech. */
  private loadLanguages(): void {
    this.resourceCache.get('surveys:languages', () => this.dataHandler.getQuietly<RowButtonLanguage[]>('languages/surveys'), 60_000).subscribe({
      next: languages => {
        const list = Array.isArray(languages) ? languages.filter(language => !!language?.code) : [];
        this.languages = list.length ? list : FALLBACK_LANGUAGES;
        if (!this.languages.some(language => language.code === this.lang)) this.lang = PRIMARY_LANG;
        this.importLang = this.languages.find(language => language.code !== PRIMARY_LANG)?.code ?? PRIMARY_LANG;
        this.cd.markForCheck();
      },
      error: () => { /* Czech only */ },
    });
  }

  /** @description The language bar: flag, code and the number of the texts missing in the language. */
  get langItems(): RowButton[] {
    return this.langButtons.update(languageRowButtons(this.languages, {
      inactiveTitle: this.i18n.getValue('shared.inactive_language_title'),
      count: code => missingTexts(this.draft, code),
      title: code => (missingTexts(this.draft, code) ? this.t('lang_missing_title') : ''),
    }));
  }

  /**
   * @description Switches the language of the edited texts.
   * @param code Language code.
   */
  switchLang(code: string): void {
    this.lang = code;
    this.cd.markForCheck();
  }

  /**
   * @description Whether a text is missing in the edited language: the Czech one written, this
   *   one empty (the respondents of the language read Czech there).
   * @param texts Texts of a field.
   */
  isMissing(texts: I18n): boolean {
    return this.lang !== PRIMARY_LANG && !!trimText(texts[PRIMARY_LANG]) && !trimText(texts[this.lang]);
  }

  /**
   * @description Placeholder of a text in another language: the Czech text (what the respondents
   *   see while it is empty), otherwise the placeholder of the field.
   * @param texts Texts of a field.
   * @param fallback Placeholder of the field.
   */
  placeholderOf(texts: I18n, fallback = ''): string {
    if (this.lang === PRIMARY_LANG) return fallback;
    return trimText(texts[PRIMARY_LANG]) || fallback;
  }

  // ── Loading and the state of the form ──────────────────────────────────────

  /** @description Loads the survey and puts it into the form. */
  load(): void {
    if (!Number.isInteger(this.surveyId) || this.surveyId <= 0) {
      this.loading = false;
      this.notFound = true;
      return;
    }
    this.dataHandler.getQuietly<Survey>(`surveys/surveys/${this.surveyId}`).subscribe({
      next: survey => {
        this.apply(survey);
        this.loading = false;
        this.cd.markForCheck();
      },
      error: (error: HttpErrorResponse) => {
        this.loading = false;
        this.notFound = error?.status === 404;
        if (!this.notFound) this.dataHandler.reportError(error);
        this.cd.markForCheck();
      },
    });
  }

  /**
   * @description Puts a survey of the API into the form and remembers it as saved.
   * @param survey The survey with its structure.
   */
  private apply(survey: Survey): void {
    this.survey = survey;
    this.draft = toDraft(survey, toLocalInput(survey.closes_at));
    this.savedPayload = JSON.stringify(this.payload());
    this.problems = [];
  }

  /** @description The body of a save (a draft: everything; otherwise the visibility and the closing). */
  payload(): Record<string, unknown> {
    const common = { visibility: this.draft.visibility, closes_at: fromLocalInput(this.draft.closesAt) };
    if (!this.survey?.is_editable) return common;
    return {
      ...common,
      slug: this.draft.slug,
      title_i18n: cleanTexts(this.draft.title),
      description_i18n: cleanTexts(this.draft.description),
      thank_you_i18n: cleanTexts(this.draft.thankYou),
      sections: sectionsPayload(this.draft),
    };
  }

  /** Unsaved changes. */
  get isDirty(): boolean {
    return !!this.survey && JSON.stringify(this.payload()) !== this.savedPayload;
  }

  // ── Problems ───────────────────────────────────────────────────────────────

  /**
   * @description The text of a problem ("Otázka 2.3: chybí znění").
   * @param problem The problem.
   */
  problemText(problem: DraftProblem): string {
    const where = problem.section !== undefined && problem.question !== undefined
      ? this.t('problem_at').replace('{at}', `${problem.section + 1}.${problem.question + 1}`) + ' '
      : '';
    return where + this.t(`problem_${problem.code}`);
  }

  /**
   * @description Whether a field has a problem.
   * @param code Code of the problem.
   * @param section Position of the section.
   * @param question Position of the question.
   * @param option Position of the choice.
   */
  hasProblem(code: DraftProblem['code'], section?: number, question?: number, option?: number): boolean {
    return this.problems.some(problem => problem.code === code && problem.section === section && problem.question === question
      && (option === undefined || problem.option === undefined || problem.option === option));
  }

  // ── Sections, questions, choices ───────────────────────────────────────────

  /**
   * @description Where a section (or a choice of it) may continue - the later sections and the end.
   * @param index Position of the section.
   */
  targetsOf(index: number): JumpTarget[] {
    return jumpTargets(this.draft, index, this.lang);
  }

  /**
   * @description Name of a target of a jump ("Oddíl 3: Detail", "Konec dotazníku").
   * @param target The target.
   */
  targetLabel(target: JumpTarget): string {
    if (target.value === END) return this.t('jump_end');
    const name = this.t('section_number').replace('{n}', String(target.number));
    return target.title ? `${name}: ${target.title}` : name;
  }

  /**
   * @description Adds an empty section at the end. The section that was the last one ended the
   *   survey by itself ("after this section: the end") - now it goes on to the new one, which the
   *   page says (its choice stays the default "the next section").
   */
  addSection(): void {
    if (this.draft.sections.length >= LIMITS.sections) return;
    const previous = this.draft.sections[this.draft.sections.length - 1];
    this.draft.sections.push(newSection());
    if (previous && previous.next === null && previous.questions.length) {
      this.alert.open(this.t('section_added_title'),
        this.t('section_added_message').replace('{n}', String(this.draft.sections.length - 1)), 'info');
    }
    this.cd.markForCheck();
  }

  /**
   * @description Moves a section; the jumps that no longer go forward are cleared (said so).
   * @param index Position.
   * @param step -1 up, 1 down.
   */
  moveSection(index: number, step: -1 | 1): void {
    if (!moveItem(this.draft.sections, index, step)) return;
    this.afterReorder();
  }

  /**
   * @description Removes a section with its questions (asks when it has some).
   * @param index Position.
   */
  async removeSection(index: number): Promise<void> {
    const section = this.draft.sections[index];
    if (!section || this.draft.sections.length <= 1) return;
    if (section.questions.length && !(await this.confirm.open(this.t('remove_section_title'), this.t('remove_section_message'), {
      confirm: this.t('remove_confirm'), cancel: this.i18n.getValue('shared.cancel'),
    }))) return;
    this.draft.sections.splice(index, 1);
    this.afterReorder();
  }

  /** @description Clears the jumps that point back after a change of the order (and says so). */
  private afterReorder(): void {
    const cleared = repairJumps(this.draft);
    if (cleared) this.alert.open(this.t('jumps_cleared_title'), this.t('jumps_cleared_message'), 'info');
    this.cd.markForCheck();
  }

  /**
   * @description Adds a question at the end of a section.
   * @param section The section.
   * @param type Type of the new question.
   */
  addQuestion(section: SectionDraft, type: QuestionType = 'short_text'): void {
    if (this.questionCount >= LIMITS.questions) return;
    section.questions.push(newQuestion(type));
    this.cd.markForCheck();
  }

  /**
   * @description Copies a question right after it.
   * @param section The section.
   * @param index Position of the question.
   */
  copyQuestion(section: SectionDraft, index: number): void {
    if (this.questionCount >= LIMITS.questions) return;
    section.questions.splice(index + 1, 0, copyQuestion(section.questions[index]));
    this.cd.markForCheck();
  }

  /**
   * @description Moves a question inside its section, or to the neighbouring section at its edge.
   * @param sectionIndex Position of the section.
   * @param index Position of the question.
   * @param step -1 up, 1 down.
   */
  moveQuestion(sectionIndex: number, index: number, step: -1 | 1): void {
    const questions = this.draft.sections[sectionIndex].questions;
    if (moveItem(questions, index, step)) {
      this.cd.markForCheck();
      return;
    }
    const neighbour = this.draft.sections[sectionIndex + step];
    if (!neighbour) return;
    const [question] = questions.splice(index, 1);
    if (step < 0) neighbour.questions.push(question); else neighbour.questions.unshift(question);
    this.afterReorder();
  }

  /**
   * @description Starts dragging a question by its handle (the whole card as the picture).
   * @param event The drag event.
   * @param section Position of the section.
   * @param question Position of the question.
   */
  dragStart(event: DragEvent, section: number, question: number): void {
    if (!this.editable) return;
    this.dragging = { section, question };
    event.dataTransfer?.setData('text/plain', `${section}.${question}`);
    if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move';
    const card = (event.target as HTMLElement | null)?.closest?.('.sv-question') as HTMLElement | null;
    if (card) event.dataTransfer?.setDragImage?.(card, 24, 24);
    this.cd.markForCheck();
  }

  /**
   * @description A dragged question over a place: before a question (its upper half) or after it.
   * @param event The drag event.
   * @param section Position of the section.
   * @param question Position of the question (the length of the section = at its end).
   */
  dragOver(event: DragEvent, section: number, question: number): void {
    if (!this.dragging) return;
    event.preventDefault();
    if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
    let at = question;
    const target = event.currentTarget as HTMLElement | null;
    if (target?.classList?.contains('sv-question')) {
      const box = target.getBoundingClientRect();
      if (event.clientY > box.top + box.height / 2) at = question + 1;
    }
    if (this.dropAt?.section !== section || this.dropAt?.question !== at) {
      this.dropAt = { section, question: at };
      this.cd.markForCheck();
    }
  }

  /**
   * @description Drops the dragged question at its place (moving into another section clears the
   *   jumps that would point back - said so).
   * @param event The drag event.
   */
  drop(event: DragEvent): void {
    event.preventDefault();
    const from = this.dragging;
    const to = this.dropAt;
    this.dragEnd();
    if (!from || !to) return;
    const source = this.draft.sections[from.section]?.questions;
    const target = this.draft.sections[to.section]?.questions;
    if (!source || !target) return;
    let at = to.question;
    if (from.section === to.section && at > from.question) at--;
    if (from.section === to.section && at === from.question) return;
    const [moved] = source.splice(from.question, 1);
    target.splice(Math.min(at, target.length), 0, moved);
    if (from.section !== to.section) this.afterReorder(); else this.cd.markForCheck();
  }

  /** @description The end of a drag (dropped or cancelled). */
  dragEnd(): void {
    this.dragging = null;
    this.dropAt = null;
    this.cd.markForCheck();
  }

  /**
   * @description Whether the drop mark is shown before a question.
   * @param section Position of the section.
   * @param question Position of the question.
   */
  isDropBefore(section: number, question: number): boolean {
    return !!this.dragging && this.dropAt?.section === section && this.dropAt?.question === question;
  }

  /**
   * @description Removes a question.
   * @param section The section.
   * @param index Position.
   */
  removeQuestion(section: SectionDraft, index: number): void {
    section.questions.splice(index, 1);
    this.cd.markForCheck();
  }

  /**
   * @description Changes the type of a question (choices added / jumps cleared as needed).
   * @param question The question.
   * @param type The new type.
   */
  setType(question: QuestionDraft, type: QuestionType): void {
    changeType(question, type);
    this.cd.markForCheck();
  }

  /**
   * @description Adds a choice.
   * @param question The question.
   */
  addOption(question: QuestionDraft): void {
    if (question.options.length >= LIMITS.options) return;
    question.options.push(newOption());
    this.cd.markForCheck();
  }

  /**
   * @description Moves a choice.
   * @param question The question.
   * @param index Position.
   * @param step -1 up, 1 down.
   */
  moveOption(question: QuestionDraft, index: number, step: -1 | 1): void {
    if (moveItem(question.options, index, step)) this.cd.markForCheck();
  }

  /**
   * @description Removes a choice (a choice question keeps at least one).
   * @param question The question.
   * @param index Position.
   */
  removeOption(question: QuestionDraft, index: number): void {
    if (question.options.length <= 1) return;
    question.options.splice(index, 1);
    this.cd.markForCheck();
  }

  /** @returns Whether a type has choices (template). */
  hasChoices(type: QuestionType): boolean {
    return hasChoices(type);
  }

  /** @returns Whether a type has a range (template). */
  hasRange(type: QuestionType): boolean {
    return hasRange(type);
  }

  /** @returns Whether a choice of the type may jump (template). */
  canJump(type: QuestionType): boolean {
    return canJump(type);
  }

  /** @returns Track key of a section. */
  trackSection = (_: number, section: SectionDraft) => section.key;
  /** @returns Track key of a question. */
  trackQuestion = (_: number, question: QuestionDraft) => question.uid;
  /** @returns Track key of a choice. */
  trackOption = (_: number, option: OptionDraft) => option.uid;

  /** @description A slug of the Czech title when the address is still empty (leaving the title). */
  suggestSlug(): void {
    if (!this.editable || this.draft.slug) return;
    this.draft.slug = slugOf(trimText(this.draft.title[PRIMARY_LANG]));
    this.cd.markForCheck();
  }

  /** @description The address from the Czech title again (the button "Podle názvu"). */
  slugFromTitle(): void {
    const slug = slugOf(trimText(this.draft.title[PRIMARY_LANG]));
    if (!this.editable || !slug) return;
    this.draft.slug = slug;
    this.cd.markForCheck();
  }

  // ── Saving and the state ───────────────────────────────────────────────────

  /**
   * @description Saves the form (problems of the page first; the mistakes of the API at their
   *   fields - the data handler shows the message).
   * @returns Whether it was saved.
   */
  save(): Promise<boolean> {
    if (!this.survey || this.saving) return Promise.resolve(false);
    this.problems = this.survey.is_editable ? draftProblems(this.draft, false) : [];
    if (this.problems.length) {
      this.cd.markForCheck();
      return Promise.resolve(false);
    }
    this.saving = true;
    this.cd.markForCheck();
    return new Promise(resolve => {
      this.dataHandler.put<Survey>(`surveys/surveys/${this.surveyId}`, this.payload()).subscribe({
        next: survey => {
          this.saving = false;
          this.apply(survey);
          this.tables.invalidateEndpoint('surveys/surveys');
          this.cd.markForCheck();
          resolve(true);
        },
        error: () => {
          this.saving = false;
          this.cd.markForCheck();
          resolve(false);
        },
      });
    });
  }

  /**
   * @description Publishes the draft (saved first; the problems of the page and of the API shown
   *   at their fields) after a question - its questions never change after that.
   */
  async publish(): Promise<void> {
    if (!this.survey?.is_editable || this.busy) return;
    this.problems = draftProblems(this.draft, true);
    if (this.problems.length) {
      this.cd.markForCheck();
      return;
    }
    const privacyMissing = this.asksForEmail && !(await this.privacyPublished());
    const message = this.t('publish_message') + (privacyMissing ? '\n\n' + this.t('publish_privacy_missing') : '');
    if (!(await this.confirm.open(this.t('publish_title'), message, {
      confirm: this.t('publish_confirm'), cancel: this.i18n.getValue('shared.cancel'),
    }))) return;
    if (this.isDirty && !(await this.save())) return;
    this.busy = true;
    this.dataHandler.postQuietly<Survey>(`surveys/surveys/${this.surveyId}/publish`, {}).subscribe({
      next: survey => this.afterState(survey, 'published_done'),
      error: (error: HttpErrorResponse) => {
        this.busy = false;
        if (error?.status === 422 && error.error?.error_code === 'SURVEY_INCOMPLETE') {
          this.problems = apiProblems(error.error.problems);
        } else {
          this.dataHandler.reportError(error);
        }
        this.cd.markForCheck();
      },
    });
  }

  /**
   * @description Whether the privacy policy (GDPR) is published - the respondents of a survey that
   *   asks for an e-mail must be able to read it. A failure other than "not published" (404)
   *   counts as published (the warning is a help, never a blocker).
   */
  private privacyPublished(): Promise<boolean> {
    return new Promise(resolve => {
      this.dataHandler.getQuietly<unknown>(`public/legal/gdpr?lang=${PRIMARY_LANG}`).subscribe({
        next: () => resolve(true),
        error: (error: HttpErrorResponse) => resolve(error?.status !== 404),
      });
    });
  }

  /** @description Closes the survey after a question (it stops taking answers). */
  async close(): Promise<void> {
    if (!this.survey || this.busy) return;
    if (!(await this.confirm.open(this.t('close_title'), this.t('close_message'), {
      confirm: this.t('close_confirm'), cancel: this.i18n.getValue('shared.cancel'),
    }))) return;
    this.runState('close', {}, 'closed_done');
  }

  /** @description Opens a closed survey again (a past closing date is removed - said in the question). */
  async reopen(): Promise<void> {
    if (!this.survey || this.busy) return;
    if (!(await this.confirm.open(this.t('reopen_title'), this.t('reopen_message'), {
      confirm: this.t('reopen_confirm'), cancel: this.i18n.getValue('shared.cancel'),
    }))) return;
    const closesAt = fromLocalInput(this.draft.closesAt);
    const keep = closesAt !== null && new Date(closesAt).getTime() > Date.now();
    this.runState('reopen', { closes_at: keep ? closesAt : null }, 'reopened_done');
  }

  /**
   * @description Runs a change of the state.
   * @param action close | reopen.
   * @param body Body of the request.
   * @param doneKey Text of the success.
   */
  private runState(action: 'close' | 'reopen', body: Record<string, unknown>, doneKey: string): void {
    this.busy = true;
    this.cd.markForCheck();
    this.dataHandler.post<Survey>(`surveys/surveys/${this.surveyId}/${action}`, body).subscribe({
      next: survey => this.afterState(survey, doneKey),
      error: () => {
        this.busy = false;
        this.cd.markForCheck();
      },
    });
  }

  /**
   * @description After a change of the state: the new survey in the form, the lists stale, a message.
   * @param survey The survey of the API.
   * @param doneKey Text of the success.
   */
  private afterState(survey: Survey, doneKey: string): void {
    this.busy = false;
    this.apply(survey);
    this.tables.invalidateEndpoint('surveys/surveys');
    this.alert.open(this.i18n.getValue('shared.success'), this.t(doneKey), 'success');
    this.cd.markForCheck();
  }

  /** @description A copy as a new draft (opens it). */
  async duplicate(): Promise<void> {
    if (!this.survey || this.busy) return;
    if (this.isDirty && !(await this.confirm.open(this.t('leave_title'), this.t('duplicate_unsaved'), {
      confirm: this.t('duplicate_confirm'), cancel: this.i18n.getValue('shared.cancel'),
    }))) return;
    this.busy = true;
    this.dataHandler.post<Survey>(`surveys/surveys/${this.surveyId}/duplicate`, {}).subscribe({
      next: copy => {
        this.busy = false;
        this.savedPayload = JSON.stringify(this.payload());
        this.tables.invalidateEndpoint('surveys/surveys');
        // the address of the copy loads it (ngOnInit); a short note says that this is the copy now
        this.router.navigate(['/admin/surveys/surveys', copy.id]).then(() => {
          this.alert.open(this.i18n.getValue('shared.success'), this.t('duplicated'), 'success');
        });
      },
      error: () => {
        this.busy = false;
        this.cd.markForCheck();
      },
    });
  }

  /** @description A new secret link after a question (the old one stops working). */
  async regenerateLink(): Promise<void> {
    if (!this.survey || this.busy) return;
    if (!(await this.confirm.open(this.t('link_new_title'), this.t('link_new_message'), {
      confirm: this.t('link_new_confirm'), cancel: this.i18n.getValue('shared.cancel'),
    }))) return;
    this.dataHandler.post<Survey>(`surveys/surveys/${this.surveyId}/link`, {}).subscribe({
      next: survey => {
        if (this.survey) this.survey = { ...this.survey, link_url: survey.link_url };
        this.cd.markForCheck();
      },
      error: () => { /* shown by the data handler */ },
    });
  }

  /**
   * @description Copies a link to the clipboard.
   * @param which public | link.
   */
  async copyLink(which: 'public' | 'link'): Promise<void> {
    const url = which === 'public' ? this.survey?.public_url : this.survey?.link_url;
    if (!url) return;
    try {
      await navigator.clipboard.writeText(url);
      this.copied = which;
      this.cd.markForCheck();
      setTimeout(() => { this.copied = null; this.cd.markForCheck(); }, 2000);
    } catch {
      this.alert.open(this.t('copy_failed_title'), url, 'info');
    }
  }

  /** @description Deletes the survey with its responses after a question. */
  async remove(): Promise<void> {
    if (!this.survey) return;
    const responses = this.survey.responses_count ?? 0;
    if (responses && this.survey.effective_status === 'published') {
      this.alert.open(this.t('delete_open_title'), this.t('delete_open_message'), 'info');
      return;
    }
    const message = responses
      ? pluralText(this.i18n, 'surveys-editor.delete_message_responses', responses, { name: this.survey.title })
      : this.t('delete_message').replace('{name}', this.survey.title);
    if (!(await this.confirm.open(this.t('delete_title'), message, {
      confirm: this.t('delete_confirm'), cancel: this.i18n.getValue('shared.cancel'),
    }))) return;
    this.dataHandler.delete(`surveys/surveys/${this.surveyId}`).subscribe({
      next: () => {
        this.savedPayload = JSON.stringify(this.payload());
        this.tables.invalidateEndpoint('surveys/surveys');
        this.alert.open(this.i18n.getValue('shared.success'), this.t('deleted'), 'success');
        this.router.navigate(['/admin/surveys/surveys']);
      },
      error: () => { /* shown by the data handler */ },
    });
  }

  /** @description Puts the saved values back into the form (after a question). */
  async discard(): Promise<void> {
    if (!this.survey || !this.isDirty) return;
    if (!(await this.confirm.open(this.t('discard_title'), this.t('discard_message'), {
      confirm: this.t('discard_confirm'), cancel: this.i18n.getValue('shared.cancel'),
    }))) return;
    this.apply(this.survey);
    this.cd.markForCheck();
  }

  /**
   * @description Opens / closes the preview (the eye) - the public page with the current form.
   * @param open Open it.
   */
  togglePreview(open: boolean): void {
    this.showPreview = open;
    this.cd.markForCheck();
  }

  // ── Texts of a language as JSON ────────────────────────────────────────────

  /** @description Downloads the texts of the chosen language as a JSON file (saved texts). */
  exportTexts(): void {
    if (!this.survey) return;
    const lang = this.exportLang;
    this.http.get(`${environment.base_api_url}/surveys/surveys/${this.surveyId}/texts`, { params: { lang }, responseType: 'blob' }).subscribe({
      next: blob => {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = `${this.survey?.slug || 'survey'}-${lang}.json`;
        link.click();
        URL.revokeObjectURL(link.href);
      },
      error: (error: HttpErrorResponse) => this.dataHandler.reportError(error),
    });
  }

  /**
   * @description Imports a JSON file of the texts into the chosen language of the draft (asks with
   *   unsaved changes - the import replaces the form by the saved survey).
   * @param event Change of the file input.
   */
  async importTexts(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file || !this.editable) return;
    let texts: unknown;
    try {
      texts = JSON.parse(await file.text());
    } catch {
      this.alert.open(this.t('import_failed_title'), this.t('import_not_json'), 'danger');
      return;
    }
    // the import replaces the texts of the language and saves the survey at once - asked first
    const message = this.t(this.isDirty ? 'import_confirm_message_unsaved' : 'import_confirm_message')
      .replace('{lang}', this.importLang.toUpperCase());
    if (!(await this.confirm.open(this.t('import_confirm_title'), message, {
      confirm: this.t('import_confirm'), cancel: this.i18n.getValue('shared.cancel'),
    }))) return;
    if (this.isDirty && !(await this.save())) return;
    this.dataHandler.post<{ imported: number; survey: Survey }>(`surveys/surveys/${this.surveyId}/texts`, { lang: this.importLang, texts }).subscribe({
      next: result => {
        this.apply(result.survey);
        this.lang = this.importLang;
        this.alert.open(this.i18n.getValue('shared.success'), pluralText(this.i18n, 'surveys-editor.import_done', result.imported), 'success');
        this.cd.markForCheck();
      },
      error: () => { /* shown by the data handler */ },
    });
  }

  // ── Leaving ────────────────────────────────────────────────────────────────

  /** @description Back to the list (asks about unsaved changes - the route guard). */
  goBack(): void {
    this.router.navigate(['/admin/surveys/surveys']);
  }

  /**
   * @description Leaving the page (the route guard): with unsaved changes asks first.
   * @returns true = leave; a promise of the answer of the question.
   */
  confirmLeave(): boolean | Promise<boolean> {
    if (!this.isDirty) return true;
    return this.confirm.open(this.t('leave_title'), this.t('leave_message'), {
      confirm: this.t('leave_confirm'), cancel: this.t('leave_stay'),
    });
  }

  /**
   * @description Closing / reloading the browser tab with unsaved changes - the browser asks.
   * @param event The beforeunload event.
   */
  @HostListener('window:beforeunload', ['$event'])
  onBeforeUnload(event: BeforeUnloadEvent): void {
    if (this.isDirty) event.preventDefault();
  }

  /**
   * @description Czech title of a question for the read-only view and the jump menu.
   * @param texts Texts.
   */
  textOf(texts: I18n): string {
    return pickText(texts, this.lang);
  }
}
