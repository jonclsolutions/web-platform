/**
 * @file audit-log-page.component.ts
 * @path src/app/admin/components/audit-log-page/audit-log-page.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Read-only page of an audit log - one component for the log of the core and of
 *   every application. The route gives the configuration (`data.auditLog`, AuditLogPageConfig):
 *   endpoint, translation section, report permission, event types and modules. The page lists
 *   the rows with filters, opens the detail of a row, charts event types / modules and exports
 *   the table.
 * @note Logs audit (2026-11-30): the labels of the types and modules (also the common ones of the
 *   core) in the table, the filter, the detail and the export; filters of the day; a readable
 *   detail headed by the event with links "Otevřít účet" (a row about an account), "Vše od tohoto
 *   uživatele" and "Vše z této IP"; the export names its real size, loads the log by pages and
 *   offers the newest 50 000 records or all of them.
 * @note `?request=<id>` (the link of the history of a record, issue #82) shows the rows of one
 *   action - a condition of the filter builder.
 * @dependencies
 * - BaseDataComponent: loading, pagination, filters, export, graph builder state.
 * - audit-log-page.config: buttons and columns.
 * - SHARED_UI_BUILDERS, GraphBuilderComponent, PageHeaderComponent, RouterLink (the account link).
 */

import { Component, ChangeDetectionStrategy, inject } from '@angular/core';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import * as Core from '../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../base-data/base-data.component';
import { GraphBuilderComponent } from '../builders/graph-builder/graph-builder.component';
import { GraphColumnOption, graphColumnsOf } from '../../../shared/interfaces/graph-format';
import { PageHeaderComponent } from '../page-header/page-header.component';
import { LOG_REQUEST_PARAM } from '../record-history/record-history.component';
import { CONDITIONS_PARAM, decodeConditions, encodeConditions } from '../builders/filter-form-builder/filter-conditions';
import {
  AUDIT_LOG_EXPORT_LIMIT, AUDIT_LOG_EXPORT_PAGE_SIZE, AUDIT_LOG_ROUTE_DATA, AUDIT_LOG_SECTION, AuditLogPageConfig,
  auditLogAuthor, auditLogLabel, createAuditLogButtons, createAuditLogDetailsColumns, createAuditLogFilterColumns,
  createAuditLogInputDefinitions, createAuditLogTableColumns, createAuditLogToolbarButtons, toAuditLogDetailsView,
} from './audit-log-page.config';

/** @description Accounts of the core - a row about one links its page. */
const ACCOUNT_ENTITY = 'User';

/** @description Form of the id of a request (a UUID) - anything else of the address is ignored. */
const REQUEST_ID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

/**
 * @description Audit log page configured by its route.
 * @usage Route data `{ auditLog: <AuditLogPageConfig> }` (see audit-log-page.config.ts).
 */
@Component({
  selector: 'app-audit-log-page',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, GraphBuilderComponent, PageHeaderComponent, RouterLink],
  templateUrl: './audit-log-page.component.html',
  styleUrls: ['../../shared-styles/page.css', './audit-log-page.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AuditLogPageComponent extends BaseDataComponent<Record<string, unknown>> implements Core.OnInit {
  /** Route of the page (its configuration, the link of a history entry `?request=`). */
  private readonly route = inject(ActivatedRoute);

  /** Configuration of the log (route data). */
  readonly config: AuditLogPageConfig = this.route.snapshot.data[AUDIT_LOG_ROUTE_DATA];

  override apiEndpoint: string = this.config.endpoint;
  protected override translationSection: string = this.config.section;

  /** `?preset=errors` (the link of the page Applications): only the errors of the log. */
  protected override readonly linkPresets = ['errors'];

  /**
   * @description Takes the link presets of the address - also `?request=<id>` (the link of an
   *   entry of the history of a record, issue #82): the rows of that one action, as a condition of
   *   the filter builder (shown open, removable like any other) with the bar of a link above the
   *   table; the parameter leaves the address at once, so "Vymazat" + reload / Back do not bring
   *   it back (audit 2026-12-03 #8).
   */
  protected override applyLinkPreset(): void {
    super.applyLinkPreset();
    const params = this.route.snapshot?.queryParamMap;
    const request = params?.get(LOG_REQUEST_PARAM);
    if (request && REQUEST_ID.test(request)) {
      this.filters = this.filtersWithConditions([{ f: 'request_id', o: 'eq', v: request }]);
      this.isFilterVisible = true;
    }
    if (params?.has(LOG_REQUEST_PARAM)) {
      this.router.navigate([], { relativeTo: this.route, queryParams: { [LOG_REQUEST_PARAM]: null }, queryParamsHandling: 'merge', replaceUrl: true });
    }
  }

  /** @description The rows of one action are shown (a `request_id` condition - the link of a history). */
  private get requestCondition(): boolean {
    return decodeConditions(this.filters?.[CONDITIONS_PARAM]).some(condition => condition.f === 'request_id');
  }

  /**
   * @description "Zobrazit vše" of the bar: drops the condition of one action (or the preset).
   */
  override clearLinkPreset(): void {
    if (!this.requestCondition) {
      super.clearLinkPreset();
      return;
    }
    const encoded = encodeConditions(decodeConditions(this.filters?.[CONDITIONS_PARAM]).filter(condition => condition.f !== 'request_id'));
    const { [CONDITIONS_PARAM]: _dropped, ...rest } = this.filters;
    this.filters = encoded ? { ...rest, [CONDITIONS_PARAM]: encoded } : rest;
    this.currentPage = 1;
    this.refreshData();
  }

  /** Newest rows first. */
  override filters: Core.FilterParams = { sort_by: 'created_at', sort_direction: 'desc' };

  tableCaption: string = '';
  /** Line under the heading: `subtitle` of the section of the page when it has one (booking audit C10). */
  pageSubtitle = '';
  tableColumns: Core.ColumnDefinition[] = [];
  graphColumns: GraphColumnOption[] = [];
  /** Labels of the event types and modules (table, detail, export). */
  inputDefinitions: Core.InputDefinition[] = [];
  /** Heading of the open detail - the label of its event. */
  detailsHeading = '';
  readonly exportPageSize = AUDIT_LOG_EXPORT_PAGE_SIZE;
  /** The export holds the same readable columns as the detail (who, what it concerns, changes…). */
  readonly exportRowMap = (row: any) => toAuditLogDetailsView(row, this.i18n);
  readonly exportLimit = AUDIT_LOG_EXPORT_LIMIT;

  /** Rows of the table with the author for people (cached per loaded list). */
  private viewRowsSource: unknown[] | null = null;
  private viewRowsCache: Record<string, unknown>[] = [];

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router,
  ) {
    super(dataHandler, cd, genericTableService);

    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.pageText('table_header');
      this.pageSubtitle = this.i18n.findValue(`${this.config.section}.subtitle`) ?? '';
      this.buttons = createAuditLogButtons(this.i18n);
      this.tableColumns = createAuditLogTableColumns(this.i18n);
      this.filterColumns = createAuditLogFilterColumns(this.config, this.i18n);
      this.detailsColumns = createAuditLogDetailsColumns(this.config, this.i18n);
      this.inputDefinitions = createAuditLogInputDefinitions(this.config, this.i18n);
      this.viewRowsSource = null;
      this.graphColumns = graphColumnsOf(this.detailsColumns, this.filterColumns);
      this.cd.markForCheck();
    });
  }

  /**
   * @description Label of the link filter bar - the preset texts are shared by every log
   *   (section `audit-log`, e.g. `preset_errors`), not of the page's own section.
   * @returns The label, null without a preset.
   */
  override get linkFilterLabel(): string | null {
    const name = this.filters?.[BaseDataComponent.PRESET_PARAM];
    if (typeof name !== 'string' || !this.linkPresets.includes(name)) return this.requestCondition ? this.text('preset_request') : null;
    return this.text(`preset_${name}`) || name;
  }

  /**
   * @description Rows of the table: an account deleted for good shows as "Smazaný účet #5".
   */
  get viewRows(): Record<string, unknown>[] {
    if (this.viewRowsSource !== this.data) {
      this.viewRowsSource = this.data;
      this.viewRowsCache = (this.data ?? []).map(row => ({ ...row, user_plain: auditLogAuthor(row['user_plain'], this.i18n) }));
    }
    return this.viewRowsCache;
  }

  /**
   * @description Text shared by every log page.
   * @param key Key inside `audit-log`.
   */
  text(key: string): string {
    return this.i18n.getValue(`${AUDIT_LOG_SECTION}.${key}`);
  }

  /**
   * @description Text of this log page.
   * @param key Key inside the section of the page.
   */
  pageText(key: string): string {
    return this.i18n.getValue(`${this.config.section}.${key}`);
  }

  /**
   * @description Toolbar with the filter state and without the report action for a user
   *   without the report permission.
   */
  get toolbarButtons(): Core.Button[] {
    return createAuditLogToolbarButtons(this.config, this.i18n).map(btn => {
      const button = { ...btn };
      if (button.permission && !this.permissionService.hasPermission(button.permission)) {
        button.showIf = false;
      }
      if (button.action === 'toggleFilters') {
        button.label = this.isFilterVisible ? this.text('toolbar_hide_filters') : this.text('toolbar_filters');
        button.isActive = this.isFilterVisible;
      }
      return button;
    });
  }

  /**
   * @description Runs a toolbar action (filters, reports, export - the log has no other).
   * @param action Action of the button.
   */
  override handleToolbarAction(action: string): void {
    const actions: Record<string, () => void> = {
      toggleFilters: () => this.toggleFilters(),
      openGraphBuilder: () => this.openGraphBuilder(),
      exportActiveTable: () => this.exportActiveTable(),
    };
    actions[action]?.();
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
    // Clickable rows: the record popup, also `?record=ID` of a link or a reload.
    this.watchRecordParam();
  }

  override refreshData(): void {
    this.forceFullRefresh(this.filters);
  }

  /**
   * @description Loads and opens the detail of a row.
   * @param item Row of the table.
   */
  override handleViewDetails(item: { id?: number }): void {
    if (!item.id) return;
    this.getItemDetails(item.id).subscribe({
      next: details => this.showLogDetails(details),
      complete: () => this.cd.markForCheck(),
    });
  }

  /** @description A row (or `?record=ID`) opens its detail - the record is already loaded. */
  protected override openRecordView(record: any): void {
    this.showLogDetails(record);
  }

  /**
   * @description Shows the detail of a loaded row, readable and headed by its event.
   * @param row Row of the log.
   */
  showLogDetails(row: any): void {
    this.selectedItemForDetails = toAuditLogDetailsView(row, this.i18n);
    this.detailsHeading = row?.event_type ? auditLogLabel(this.config, 'event_', String(row.event_type), this.i18n) : '';
    this.showDetails = !!row;
    this.cd.markForCheck();
  }

  /** @description Closes the detail. */
  override handleCloseDetails(): void {
    this.selectedItemForDetails = null;
    this.detailsHeading = '';
    this.showDetails = false;
    this.cd.markForCheck();
  }

  /**
   * @description Id of the account the open row is about (an account of the core), when the user
   *   may open the Accounts page; null otherwise.
   */
  get detailsAccountId(): number | null {
    const row = this.selectedItemForDetails as any;
    if (!row || row.affected_entity_type !== ACCOUNT_ENTITY || row.affected_entity_id == null) return null;
    const mayOpen = this.authService.getUserRole() === 'sysadmin' || this.permissionService.hasPermission('core-administrators-view');
    return mayOpen ? Number(row.affected_entity_id) : null;
  }

  /**
   * @description "Vše od tohoto uživatele" / "Vše z této IP": closes the detail and filters the
   *   table by the value.
   * @param key `user_plain` or `origin`.
   * @param value Value of the open row.
   */
  showAllBy(key: 'user_plain' | 'origin', value: string): void {
    this.handleCloseDetails();
    // Exactly this value, as a condition of the filter builder (shown as its row).
    this.filters = this.filtersWithConditions([{ f: key, o: 'eq', v: value }]);
    this.isFilterVisible = true;
    this.currentPage = 1;
    this.refreshData();
  }
}
