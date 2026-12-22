/**
 * @file survey-results.component.ts
 * @path src/app/apps/surveys/admin/results/survey-results.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The results of one survey (/admin/surveys/surveys/:id/results, permission
 *   `surveys-results-view` - an account that only manages the surveys is sent to the editor), two
 *   tabs:
 *   - Souhrn: every question with its chart - bars of the choices (with "Jiné…" and its latest
 *     texts), the spread and average of a scale, the average / lowest / highest number, the first /
 *     last date, the latest texts; it follows the filters of the table;
 *   - Odpovědi: the shared table of the responses (one column per question, the filter builder,
 *     sorting, paging, the export of the table, the graph report of the chosen columns) - a row
 *     button and the selection delete responses (permission `surveys-results-delete`).
 *   The toolbar also downloads the CSV of the server (all responses of the filters, UTF-8 for
 *   Excel; also with every checkbox choice in its own 1 / 0 column) and deletes all responses. A
 *   bar of a choice is a filter "who answered X" of the summary and the table (a chip with ×); the
 *   language filter offers the languages of the surveys; the texts are grouped with their counts;
 *   the title is in the language of the administration; a draft says the responses come after
 *   publishing (with "Upravit otázky"). The table, its export and the graph report get the answers
 *   in the language of the administration (`lang`); with a filter the header says "42 z 397" and
 *   "Smazat všechny odpovědi" always names the total (it never follows the filters).
 * @dependencies
 * - BaseDataComponent: the table of `surveys/surveys/:id/responses`.
 * - DataHandler: the survey (surveys/surveys/:id), the summary (…/results/summary), delete all.
 * - HttpClient: the CSV as a download (…/results/export).
 * - GraphBuilderComponent: the report of the chartable columns.
 */

import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { skip } from 'rxjs';
import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { ActivatedRoute, RouterLink } from '@angular/router';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { GraphBuilderComponent } from '../../../../admin/components/builders/graph-builder/graph-builder.component';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import { GraphColumnOption, graphColumnsOf } from '../../../../shared/interfaces/graph-format';
import { activeFilterCount } from '../../../../admin/components/builders/filter-form-builder/filter-conditions';
import { environment } from '../../../../../environments/environment';
import { PRIMARY_LANG, QuestionSummary, Survey, SurveySummary, TextCount, hasChoices, pickText, pluralText } from '../surveys.models';
import { createResultColumns, createResultDetailsColumns, createResultFilterColumns, createResultTableButtons, createResultToolbarButtons, percentOf, withResponseLabels } from './survey-results.config';

/** The tabs of the page. */
export type ResultsTab = 'summary' | 'responses';

@Component({
  selector: 'app-survey-results',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, ActionMenuBuilderComponent, GraphBuilderComponent, PageHeaderComponent, RouterLink],
  templateUrl: './survey-results.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css', './survey-results.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SurveyResultsComponent extends BaseDataComponent<any> implements OnInit {
  private readonly route = inject(ActivatedRoute);
  private readonly http = inject(HttpClient);
  private readonly permissions = inject(PermissionService);
  private readonly alert = inject(AlertDialogService);
  private readonly confirm = inject(ConfirmDialogService);
  private readonly destroyRef = inject(DestroyRef);
  protected override translationSection = 'surveys-results';

  /** Id of the survey of the address (it changes when Angular keeps the page for another survey). */
  surveyId = Number(this.route.snapshot.paramMap.get('id'));
  override apiEndpoint = `surveys/surveys/${this.surveyId}/responses`;

  survey: Survey | null = null;
  summary: SurveySummary | null = null;
  summaryLoading = true;
  notFound = false;
  tab: ResultsTab = 'summary';
  tableCaption = '';
  columns: Core.ColumnDefinition[] = [];
  graphColumns: GraphColumnOption[] = [];
  /** The filter of a clicked bar: the responses that chose one choice of one question. */
  choiceFilter: { question: number; option: string; label: string } | null = null;
  /** All responses of the survey (the summary without filters; the survey before it). */
  totalResponses = 0;
  /** Language codes of the surveys (the options of the language filter). */
  private languageCodes: string[] = [PRIMARY_LANG, 'en'];

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private readonly router: Core.Router,
  ) {
    super(dataHandler, cd, genericTableService);
    this.filters = { sort_by: 'created_at', sort_direction: 'desc', lang: this.i18n.getCurrentLanguage() } as Core.FilterParams;
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.buttons = createResultTableButtons(this.i18n);
      this.buildColumns();
      // the admin switched its language: the cells of the table follow the headers
      if (this.survey && this.filters['lang'] !== this.lang) {
        this.filters = { ...this.filters, lang: this.lang } as Core.FilterParams;
        if (this.filterDefaults) this.filterDefaults = { ...this.filterDefaults, lang: this.lang } as Core.FilterParams;
        this.refreshData();
        this.loadSummary();
      }
      this.cd.markForCheck();
    });
  }

  /**
   * @description Text of the page section.
   * @param key Key in `surveys-results`.
   */
  public override t(key: string): string {
    return this.i18n.getValue(`surveys-results.${key}`);
  }

  /** Whether the user deletes responses. */
  get canDelete(): boolean {
    return this.permissions.hasPermission('surveys-results-delete');
  }

  /** The language of the texts of the questions (the language of the administration). */
  get lang(): string {
    return this.i18n.getCurrentLanguage();
  }

  /** The title of the survey in the language of the administration (Czech where missing). */
  get title(): string {
    return this.survey ? (pickText(this.survey.title_i18n, this.lang) || this.survey.title) : '';
  }

  /**
   * @description The badge of "Filtry": the filters of the builder only (the filter of a bar has
   *   its own chip - `question` + `option` would count as two; `lang` is the language of the texts).
   */
  override get activeFilterCount(): number {
    const { question: _q, option: _o, lang: _l, ...rest } = (this.filters ?? {}) as Record<string, unknown>;
    return activeFilterCount(rest as Core.FilterParams);
  }

    /** Whether the responses are filtered (the builder or a bar). */
  get isFiltered(): boolean {
    return this.activeFilterCount > 0 || !!this.choiceFilter;
  }

  /** "12 odpovědí", filtered "42 z 397 odpovědí" ('' before the summary). */
  get responsesText(): string {
    if (!this.summary) return '';
    return this.isFiltered && this.totalResponses
      ? pluralText(this.i18n, 'surveys-results.responses_filtered', this.totalResponses, { shown: this.summary.responses })
      : pluralText(this.i18n, 'surveys-results.responses_count', this.summary.responses);
  }

  /** Endpoint of the graph report: the answers in the language of the administration. */
  get graphEndpoint(): string {
    return `${this.apiEndpoint}?lang=${encodeURIComponent(this.lang)}`;
  }

  override ngOnInit(): void {
    super.ngOnInit();
    // a manager without the results (the route lets in every account of the list): the editor
    if (!this.permissions.hasPermission('surveys-results-view')) {
      this.router.navigate(['/admin/surveys/surveys', this.surveyId], { replaceUrl: true });
      return;
    }
    if (!Number.isInteger(this.surveyId) || this.surveyId <= 0) {
      this.notFound = true;
      this.summaryLoading = false;
      return;
    }
    this.loadSurvey();
    this.initWithAuthCheck(this.router);
    this.loadSummary();
    this.loadLanguages();
    // another survey of the same page (Back, the search, a link): everything of the new one
    // (re-audit 3 T1 - the previous survey stayed under the new address)
    this.route.paramMap?.pipe(skip(1), takeUntilDestroyed(this.destroyRef)).subscribe(params => this.switchTo(Number(params.get('id'))));
  }

  /**
   * @description Shows another survey: its id, endpoint, filters (only the defaults), summary
   *   and table from the start.
   * @param id Id of the address.
   */
  private switchTo(id: number): void {
    if (id === this.surveyId) return;
    this.surveyId = id;
    this.apiEndpoint = `surveys/surveys/${id}/responses`;
    this.survey = null;
    this.summary = null;
    this.choiceFilter = null;
    this.totalResponses = 0;
    this.notFound = false;
    this.tab = 'summary';
    this.filters = { sort_by: 'created_at', sort_direction: 'desc', lang: this.lang } as Core.FilterParams;
    this.filterDefaults = { ...this.filters };
    this.currentPage = 1;
    this.cd.markForCheck();
    if (!Number.isInteger(id) || id <= 0) {
      this.notFound = true;
      this.summaryLoading = false;
      return;
    }
    this.loadSurvey();
    this.loadSummary();
    this.refreshData();
  }

  /** @description Loads the survey (its questions are the columns). */
  private loadSurvey(): void {
    this.dataHandler.getQuietly<Survey>(`surveys/surveys/${this.surveyId}`).subscribe({
      next: survey => {
        if (survey?.id !== undefined && survey.id !== this.surveyId) return;
        this.survey = survey;
        this.totalResponses = this.totalResponses || (survey.responses_count ?? 0);
        this.tableCaption = `${this.t('table_header')} – ${this.title}`;
        this.buildColumns();
        this.cd.markForCheck();
      },
      error: (error: HttpErrorResponse) => {
        this.notFound = error?.status === 404;
        if (!this.notFound) this.dataHandler.reportError(error);
        this.summaryLoading = false;
        this.cd.markForCheck();
      },
    });
  }

  /** @description The languages of the surveys for the language filter (a failure keeps cz / en). */
  private loadLanguages(): void {
    this.dataHandler.getQuietly<{ code: string }[]>('languages/surveys').subscribe({
      next: languages => {
        const codes = (Array.isArray(languages) ? languages : []).map(language => language?.code).filter((code): code is string => !!code);
        if (codes.length) this.languageCodes = codes;
        this.filterColumns = createResultFilterColumns(this.i18n, this.languageCodes);
        this.cd.markForCheck();
      },
      error: () => { /* cz / en */ },
    });
  }

  /** @description The columns of the table, the export and the graph report (by the questions). */
  private buildColumns(): void {
    const questions = (this.survey?.sections ?? []).flatMap(section => section.questions);
    this.columns = createResultColumns(this.i18n, questions, this.lang);
    this.detailsColumns = createResultDetailsColumns(this.i18n, questions, this.lang) as any;
    this.filterColumns = createResultFilterColumns(this.i18n, this.languageCodes);
    this.graphColumns = graphColumnsOf(this.detailsColumns as any);
  }

  /** @description Loads the summary of the questions (with the conditions of the table filters). */
  loadSummary(): void {
    if (this.notFound) return;
    this.summaryLoading = true;
    const params = new URLSearchParams({ lang: this.lang });
    if (this.filters['conditions']) params.set('conditions', String(this.filters['conditions']));
    if (this.filters['search']) params.set('search', String(this.filters['search']));
    if (this.choiceFilter) {
      params.set('question', String(this.choiceFilter.question));
      params.set('option', this.choiceFilter.option);
    }
    this.dataHandler.getQuietly<SurveySummary>(`surveys/surveys/${this.surveyId}/results/summary?${params}`).subscribe({
      next: summary => {
        this.summary = summary;
        if (!this.isFiltered) this.totalResponses = summary.responses;
        this.summaryLoading = false;
        this.cd.markForCheck();
      },
      error: (error: HttpErrorResponse) => {
        this.summaryLoading = false;
        if (error?.status !== 404) this.dataHandler.reportError(error);
        this.cd.markForCheck();
      },
    });
  }

  /**
   * @description Switches the tab.
   * @param tab The tab.
   */
  setTab(tab: ResultsTab): void {
    this.tab = tab;
    this.cd.markForCheck();
  }

  /** @description Applies the filters to the table and the summary (the filter of a bar stays). */
  override applyFilters(newFilters: Core.FilterParams): void {
    super.applyFilters(this.withChoice(newFilters));
    this.loadSummary();
  }

  /** @description Clears the filters of the table and the summary (the filter of a bar too). */
  override clearFilters(): void {
    this.choiceFilter = null;
    super.clearFilters();
    this.loadSummary();
  }

  /**
   * @description A click on a bar: only the responses that chose it (the summary and the table);
   *   the same bar again removes the filter.
   * @param question The summary of the question.
   * @param option Id of the choice or 'other'.
   * @param label Label of the choice.
   */
  filterByChoice(question: QuestionSummary, option: number | string, label: string): void {
    const same = this.choiceFilter?.question === question.id && this.choiceFilter?.option === String(option);
    this.choiceFilter = same ? null : { question: question.id, option: String(option), label: `${this.numberOf(question.id)} ${question.title}: ${label}` };
    const { question: _q, option: _o, ...rest } = this.filters as Record<string, unknown>;
    super.applyFilters(this.withChoice(rest as Core.FilterParams));
    this.loadSummary();
  }

  /** @description Removes the filter of a bar (the × of its chip). */
  clearChoice(): void {
    if (!this.choiceFilter) return;
    this.choiceFilter = null;
    const { question: _q, option: _o, ...rest } = this.filters as Record<string, unknown>;
    super.applyFilters(this.withChoice(rest as Core.FilterParams));
    this.loadSummary();
  }

  /**
   * @description Whether a bar is the chosen filter.
   * @param question The summary of the question.
   * @param option Id of the choice or 'other'.
   */
  isChosen(question: QuestionSummary, option: number | string): boolean {
    return this.choiceFilter?.question === question.id && this.choiceFilter?.option === String(option);
  }

  /**
   * @description The filters with the filter of a bar and the language of the texts (re-audit N3).
   * @param filters The filters.
   */
  private withChoice(filters: Core.FilterParams): Core.FilterParams {
    const context = { ...filters, lang: this.lang } as Core.FilterParams;
    return this.choiceFilter ? { ...context, question: this.choiceFilter.question, option: this.choiceFilter.option } as Core.FilterParams : context;
  }

  /**
   * @description How many answered the shown texts (to tell whether more are in the table).
   * @param texts The grouped texts.
   */
  shownAnswers(texts: TextCount[] | undefined): number {
    return (texts ?? []).reduce((sum, item) => sum + item.count, 0);
  }

  /** @description After a deleted response: the table and the summary again. */
  override handleItemDeleted(): void {
    super.handleItemDeleted();
    this.loadSummary();
  }

  override refreshData(): void {
    this.forceFullRefresh(this.filters);
  }

  /**
   * @description Display values of a row (the language as its code in capitals, the seconds).
   * @param row Row of the API.
   */
  protected override mapListRow(row: any): any {
    return withResponseLabels(row);
  }

  /** Rows of the export with the display values. */
  readonly exportRow = (row: any): any => this.mapListRow(row);

  /** Toolbar with the label of the filter switch by its state. */
  get toolbarButtons(): Core.Button[] {
    return createResultToolbarButtons(this.i18n, this.canDelete).map(button => button.action === 'toggleFilters'
      ? { ...button, label: this.isFilterVisible ? this.t('toolbar_hide_filters') : this.t('toolbar_filters'), isActive: this.isFilterVisible }
      : button);
  }

  /**
   * @description Runs an action of the toolbar.
   * @param action `action` of the button.
   */
  override handleToolbarAction(action: string): void {
    const actions: Record<string, () => void> = {
      toggleFilters: () => this.toggleFilters(),
      exportActiveTable: () => this.exportActiveTable(),
      openGraphBuilder: () => this.openGraphBuilder(),
      downloadCsv: () => this.downloadCsv(),
      downloadCsvSplit: () => this.downloadCsv(true),
      deleteAll: () => this.deleteAll(),
    };
    actions[action]?.();
  }

  /**
   * @description Downloads the CSV of the server (every response of the filters).
   * @param split Every choice of a checkbox question in its own 1 / 0 column.
   */
  downloadCsv(split = false): void {
    const params: Record<string, string> = { lang: this.lang };
    if (this.filters['conditions']) params['conditions'] = String(this.filters['conditions']);
    if (this.filters['search']) params['search'] = String(this.filters['search']);
    if (this.choiceFilter) {
      params['question'] = String(this.choiceFilter.question);
      params['option'] = this.choiceFilter.option;
    }
    if (split) params['split'] = '1';
    this.http.get(`${environment.base_api_url}/surveys/surveys/${this.surveyId}/results/export`, { params, responseType: 'blob' }).subscribe({
      next: blob => {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        // its own name for the split export - the two files never overwrite each other (audit 4 U3)
        link.download = `${this.survey?.slug || 'survey'}-responses${split ? '-choices' : ''}.csv`;
        link.click();
        URL.revokeObjectURL(link.href);
      },
      error: (error: HttpErrorResponse) => this.dataHandler.reportError(error),
    });
  }

  /**
   * @description Deletes every response after a question - the question names ALL responses of
   *   the survey and says that the filters do not apply (re-audit N1: it named the filtered count).
   */
  async deleteAll(): Promise<void> {
    const count = this.totalResponses || this.summary?.responses || this.totalItems;
    const message = pluralText(this.i18n, 'surveys-results.delete_all_message', count)
      + (this.isFiltered ? '\n\n' + this.t('delete_all_filtered_note') : '');
    if (!(await this.confirm.open(this.t('delete_all_title'), message, {
      confirm: this.t('delete_all_confirm'), cancel: this.i18n.getValue('shared.cancel'),
    }))) return;
    this.dataHandler.post<{ deleted_count: number }>(`surveys/surveys/${this.surveyId}/results/delete`, { all: true }).subscribe({
      next: result => {
        this.alert.open(this.i18n.getValue('shared.success'), pluralText(this.i18n, 'surveys-results.delete_all_done', result.deleted_count), 'success');
        this.genericTableService.invalidateEndpoint('surveys/surveys');
        this.totalResponses = 0;
        this.refreshData();
        this.loadSummary();
      },
      error: () => { /* shown by the data handler */ },
    });
  }

  /**
   * @description Share of a count in the answers of a question (0-100, rounded).
   * @param count The count.
   * @param question The summary of the question.
   */
  percent(count: number, question: QuestionSummary): number {
    return percentOf(count, this.base(question));
  }

  /**
   * @description The base of the shares: the respondents of a question (a multiple choice counts
   *   each respondent once, so its bars may add up to more than 100 %).
   * @param question The summary of the question.
   */
  base(question: QuestionSummary): number {
    return question.answered;
  }

  /** @returns Whether a question has choices (template). */
  isChoice(question: QuestionSummary): boolean {
    return hasChoices(question.type);
  }

  /**
   * @description The highest count of a scale (the height of its bars).
   * @param question The summary of a scale.
   */
  scaleTop(question: QuestionSummary): number {
    return Math.max(1, ...(question.scale?.counts ?? []).map(item => item.count));
  }

  /**
   * @description The number of a question in the survey ("2.3").
   * @param questionId The id.
   */
  numberOf(questionId: number): string {
    const sections = this.survey?.sections ?? [];
    for (let s = 0; s < sections.length; s++) {
      const q = sections[s].questions.findIndex(question => question.id === questionId);
      if (q >= 0) return `${s + 1}.${q + 1}`;
    }
    return '';
  }

  /**
   * @description Help text of a question (its texts by the language of the administration).
   * @param questionId The id.
   */
  helpOf(questionId: number): string {
    const question = (this.survey?.sections ?? []).flatMap(section => section.questions).find(item => item.id === questionId);
    return question ? pickText(question.help_i18n, this.lang) : '';
  }

  /**
   * @description A date of the API as a local date.
   * @param value `YYYY-MM-DD`.
   */
  formatDate(value: string): string {
    const [y, m, d] = value.split('-').map(Number);
    return new Date(y, (m ?? 1) - 1, d ?? 1).toLocaleDateString(this.i18n.getDateLocale());
  }
}
