/**
 * @file surveys-list.component.ts
 * @path src/app/apps/surveys/admin/list/surveys-list.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page Dotazníky (/admin/surveys/surveys, permission `surveys-manage` or
 *   `surveys-results-view`): the list of the surveys with their state (a published survey past its
 *   closing date is closed), visibility, the numbers of the questions and responses. A row always
 *   opens the same page: the results for an account with the results (a draft says there that
 *   the responses come after publishing and offers "Upravit otázky"), else the editor; the row
 *   buttons open either. "Nový dotazník"
 *   asks only the title and opens the editor of the new draft at once.
 * @dependencies
 * - BaseDataComponent: list, filters, paging, export.
 * - surveys-list.config.ts: columns, filters, form, buttons, display values.
 * - PermissionService: who sees the results / manages the surveys.
 * - Router: the editor (/admin/surveys/surveys/:id) and the results (…/:id/results).
 */

import { ChangeDetectionStrategy, Component, OnInit, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import * as Config from './surveys-list.config';
import { PRIMARY_LANG, Survey } from '../surveys.models';

@Component({
  selector: 'app-surveys-list',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, ActionMenuBuilderComponent, PageHeaderComponent],
  templateUrl: './surveys-list.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SurveysListComponent extends BaseDataComponent<any> implements OnInit {
  private readonly permissions = inject(PermissionService);
  protected override translationSection = 'surveys-list';

  override apiEndpoint = 'surveys/surveys';

  /** Caption of the table (export file name). */
  tableCaption = '';

  columns: Core.ColumnDefinition[] = [];

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private readonly router: Core.Router,
  ) {
    super(dataHandler, cd, genericTableService);
    this.filters = { sort_by: 'created_at', sort_direction: 'desc' };
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.buttons = Config.createSurveyButtons(this.i18n);
      this.formFields = Config.createSurveyFormFields(this.i18n);
      this.columns = Config.createSurveyColumns(this.i18n);
      this.detailsColumns = Config.createSurveyDetailsColumns(this.i18n) as any;
      this.filterColumns = Config.createSurveyFilterColumns(this.i18n);
      this.cd.markForCheck();
    });
  }

  /**
   * @description Text of the page section.
   * @param key Key in `surveys-list`.
   */
  public override t(key: string): string {
    return this.i18n.getValue(`surveys-list.${key}`);
  }

  /** Whether the user manages the surveys. */
  get canManage(): boolean {
    return this.permissions.hasPermission('surveys-manage');
  }

  /** Whether the user sees the results. */
  get canSeeResults(): boolean {
    return this.permissions.hasPermission('surveys-results-view');
  }

  /**
   * @description Display values of a list row (state, visibility).
   * @param row Survey of the API.
   */
  protected override mapListRow(row: any): any {
    return Config.withSurveyLabels(row as Survey, this.i18n);
  }

  /** Rows of the export with the display values. */
  readonly exportRow = (row: any): any => this.mapListRow(row);

  /** Toolbar with the label of the filter switch by its state. */
  get toolbarButtons(): Core.Button[] {
    return Config.createSurveyToolbarButtons(this.i18n, this.canManage).map(button => button.action === 'toggleFilters'
      ? { ...button, label: this.isFilterVisible ? this.t('toolbar_hide_filters') : this.t('toolbar_filters'), isActive: this.isFilterVisible }
      : button);
  }

  /**
   * @description Runs an action of the toolbar.
   * @param action `action` of the button.
   */
  override handleToolbarAction(action: string): void {
    const actions: Record<string, () => void> = {
      create: () => this.handleCreateFormOpened(),
      toggleFilters: () => this.toggleFilters(),
      exportActiveTable: () => this.exportActiveTable(),
    };
    actions[action]?.();
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
  }

  override refreshData(): void {
    this.forceFullRefresh(this.filters);
  }

  /**
   * @description A row click: the results (with their permission - the same page for every
   *   state, UX audit C5), otherwise the editor.
   * @param item Row of the table.
   */
  openRow(item: Survey): void {
    if (!item?.id) return;
    if (this.canSeeResults) {
      this.openResults(item);
    } else {
      this.openEditor(item);
    }
  }

  /**
   * @description Opens the editor of a survey.
   * @param item Row of the table.
   */
  openEditor(item: Survey): void {
    if (item?.id) this.router.navigate(['/admin/surveys/surveys', item.id]);
  }

  /**
   * @description Opens the results of a survey.
   * @param item Row of the table.
   */
  openResults(item: Survey): void {
    if (item?.id) this.router.navigate(['/admin/surveys/surveys', item.id, 'results']);
  }

  /**
   * @description Creates the draft of the form (its Czech title) and opens its editor. The list
   *   drops its cached pages (going back shows it).
   * @param formData Values of the form.
   */
  override handleFormSubmitted(formData: any): void {
    this.postData({ title_i18n: { [PRIMARY_LANG]: formData.title } } as any).pipe(
      Core.finalize(() => {
        this.showCreateForm = false;
        this.cd.markForCheck();
      })
    ).subscribe({
      next: (created: any) => {
        this.genericTableService.invalidateEndpoint(this.apiEndpoint);
        if (created?.id) {
          this.router.navigate(['/admin/surveys/surveys', created.id]);
        } else {
          this.refreshData();
        }
      },
      error: () => { /* shown by the data handler */ },
    });
  }
}
