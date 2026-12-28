/**
 * @file projects.component.ts
 * @path src/app/apps/helpdesk/admin/projects/projects.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page Projekty of the Helpdesk (/admin/helpdesk/projects, permission
 *   `helpdesk-projects-view`): the projects of the clients with their state, kind, the way of
 *   reporting and the number of contacts. A row opens the detail; "Nový projekt" (with
 *   `helpdesk-projects-manage`) the form, a saved project its detail with the support code.
 * @dependencies BaseDataComponent (list, filters, paging, export), projects.config.ts,
 *   ProjectFormComponent, PermissionService, Router.
 */

import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import { ProjectFormComponent } from '../project-form/project-form.component';
import { HelpdeskProject } from '../helpdesk.models';
import * as Config from './projects.config';

@Component({
  selector: 'app-helpdesk-projects',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, ActionMenuBuilderComponent, PageHeaderComponent, ProjectFormComponent],
  templateUrl: './projects.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ProjectsComponent extends BaseDataComponent<any> implements OnInit {
  private readonly permissions = inject(PermissionService);
  protected override translationSection = 'helpdesk-projects';

  override apiEndpoint = 'helpdesk/projects';

  /** Caption of the table (export file name). */
  tableCaption = '';

  columns: Core.ColumnDefinition[] = [];

  /** The window of a new project is open. */
  readonly adding = signal(false);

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
      this.buttons = Config.createProjectButtons(this.i18n);
      this.columns = Config.createProjectColumns(this.i18n);
      this.detailsColumns = Config.createProjectDetailsColumns(this.i18n) as any;
      this.filterColumns = Config.createProjectFilterColumns(this.i18n);
      this.cd.markForCheck();
    });
  }

  /**
   * @description Text of the page section.
   * @param key Key in `helpdesk-projects`.
   */
  public override t(key: string): string {
    return this.i18n.getValue(`helpdesk-projects.${key}`);
  }

  /**
   * @description Display values of a list row (state, kind, way of reporting).
   * @param row Project of the API.
   */
  protected override mapListRow(row: any): any {
    return Config.withProjectLabels(row as HelpdeskProject, this.i18n);
  }

  /** Rows of the export with the display values. */
  readonly exportRow = (row: any): any => this.mapListRow(row);

  /** Toolbar with the label of the filter switch by its state. */
  get toolbarButtons(): Core.Button[] {
    return Config.createProjectToolbarButtons(this.i18n, this.permissions.hasPermission('helpdesk-projects-manage')).map(button => button.action === 'toggleFilters'
      ? { ...button, label: this.isFilterVisible ? this.t('toolbar_hide_filters') : this.t('toolbar_filters'), isActive: this.isFilterVisible }
      : button);
  }

  /**
   * @description Runs an action of the toolbar.
   * @param action `action` of the button.
   */
  override handleToolbarAction(action: string): void {
    const actions: Record<string, () => void> = {
      create: () => this.adding.set(true),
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
   * @description Opens the detail of a project.
   * @param item Row of the table.
   */
  openRow(item: HelpdeskProject): void {
    if (item?.id) this.router.navigate(['/admin/helpdesk/projects', item.id]);
  }

  /**
   * @description A new project was saved: its detail (the list drops its cached pages).
   * @param project The project.
   */
  onCreated(project: HelpdeskProject): void {
    this.adding.set(false);
    this.genericTableService.invalidateEndpoint(this.apiEndpoint);
    this.openRow(project);
  }
}
