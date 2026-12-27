/**
 * @file base-data.component.ts
 * @path src/app/admin/components/base-data/base-data.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Abstract base class providing standardized CRUD operations, pagination, and
 * caching logic for administrative data components.
 *
 * @dependencies
 * - DataHandler: Facilitates HTTP communication.
 * - GenericTableService: Used internally by PaginatedListStore.
 * - EntityCrudService, PaginatedListStore: Extracted business logic.
 * - TableRefreshBusService: Global "Refresh all" event bus (admin header).
 * - LoadingService, AlertDialogService, AuthService, PermissionService: Core infrastructure
 *   services for UI state and access control (truly cross-cutting, so they stay here).
 * - AdminLocalizationService: Static (bundled) localization of the admin UI.
 * - Router, ActivatedRoute, Location: the record popup in the address (`?record=ID`).
 * @note Record popup (2026-11, tables with `openOnRowClick`): a click on a row opens the popup of
 *   the page for the record - the edit form (FormBuilderComponent `recordMode`: the read-only
 *   values above the form, the actions of the record left in the footer, unsaved-changes guard)
 *   when the user may edit it, otherwise the detail; pages with own popups keep their logic
 *   (`openRecordView` / `isRecordViewOpen` / `closeRecordView`). The record is loaded by its id
 *   and kept in the address (`?record=12`) - it survives a reload and can be linked; Back closes
 *   it. Actions and the edit permission come from the table (`recordActions()` /
 *   `canEditRecord()`), i.e. the same rules as the row buttons. A page turns it on with
 *   `watchRecordParam()` in `ngOnInit`.
 * @note Filters (filter audit 2026-11-30): `filters` is the ONE filter state of the page - the
 *   filter builder rebuilds itself from it and "Filtrovat" replaces it whole (`applyFilters`),
 *   "Vymazat" returns to the page's defaults (`clearFilters`, also drops `?preset`);
 *   `activeFilterCount` is the badge of the "Filtry" button.
 */

import { Directive, DoCheck, ViewChild, inject } from '@angular/core';
import { ActivatedRoute, Router } from '@angular/router';
import { Location } from '@angular/common';
import type { FormBuilderComponent } from '../builders/form-builder/form-builder.component';
import { timer } from 'rxjs';
import { filter as rxFilter, take } from 'rxjs/operators';
import * as Core from '../../../shared/imports/core-providers';
import { PaginatedListStore } from './paginated-list-store';
import { EntityCrudService } from '../../../core/services/entity-crud.service';
import { TableRefreshBusService } from '../../../core/services/table-refresh-bus.service';
import type { TableBuilderComponent } from '../builders/table-builder/table-builder.component';
import {
  CONDITIONS_PARAM, FilterCondition, activeFilterCount, decodeConditions, encodeConditions,
} from '../builders/filter-form-builder/filter-conditions';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { FormRefusalService } from '../../../core/services/form-refusal.service';

/**
 * @description Serves as a base controller for all resource management components in the admin panel.
 * @usage Extended by specific feature components (e.g., UserComponent, ProductComponent) to eliminate
 * boilerplate code for data fetching and manipulation. When a component needs only single CRUD
 * calls and NO pagination / trash (typically detail / profile pages), prefer using
 * `EntityCrudService` directly instead of extending this class.
 */
@Directive()
export abstract class BaseDataComponent<T extends { id?: number; deleted_at?: string | null }>
  implements Core.OnInit, Core.OnDestroy, Core.OnChanges, DoCheck {

  abstract apiEndpoint: string;

  errorMessage: string | null = null;
  protected destroy$ = new Core.Subject<void>();

  // Pure UI state toggles (unrelated to data / paging)
  isTableFullWidth = true;
  isFilterVisible = false;
  showCreateForm = false;
  showDetails = false;

  protected defaultFilters: Core.FilterParams = {
    sort_by: 'id',
    sort_direction: 'desc'
  };

  /**
   * @description Controls whether `initWithAuthCheck()` calls `this.list.loadInitial()` on mount
   * (default, standard table pages) or `this.refreshData()` directly (components with their own
   * data source outside PaginatedListStore).
   */
  protected usesPaginatedList = true;

  /**
   * @description Period of the automatic background refresh (see `initWithAuthCheck()`). Runs
   * only while the browser tab is active (`document.hidden` check), so an inactive tab does not
   * generate requests forever.
   */
  private static readonly BACKGROUND_REFRESH_INTERVAL_MS = 15 * 60 * 1000;

  public loadingService = inject(Core.LoadingService);
  public alertDialogService = inject(Core.AlertDialogService);
  public authService = inject(Core.AuthService);
  public permissionService = inject(Core.PermissionService);
  public tableRefreshBus = inject(TableRefreshBusService);
  public i18n = inject(AdminLocalizationService);
  protected readonly formRefusals = inject(FormRefusalService);

  /**
   * @description Name of the component's own section in `assets/i18n/admin/{lang}/{lang}.json`
   * (e.g. `'user-request'`). Empty default = no own section, `strings` then returns only
   * `shared`. Set by the subclass.
   */
  protected readonly translationSection: string = '';

  /**
   * @description Merged `shared` + own section (`translationSection`) - for template binding:
   * `{{ strings.confirm }}`.
   * @note Type `any` on purpose - see the same note on
   * `AdminLocalizationService.getMergedSection()`.
   */
  public get strings(): any {
    return this.i18n.getMergedSection(this.translationSection);
  }

  /**
   * @description Imperative one-off lookup by the FULL path (incl. the section) - for `.ts` code
   * that needs a ready `string` at once (e.g.
   * `this.alertDialogService.open(this.t('shared.error'), this.t('user-request.save_failed'), 'danger')`).
   */
  public t(path: string): string {
    return this.i18n.getValue(path);
  }

  private _crud?: EntityCrudService<T>;
  private _list?: PaginatedListStore<T>;

  /** Single CRUD operations for `apiEndpoint` (lazy - apiEndpoint is often set only by a
   *  property initializer of the subclass, so it must not be built in the constructor). */
  protected get crud(): EntityCrudService<T> {
    if (!this._crud) {
      this._crud = new EntityCrudService<T>(
        this.dataHandler,
        () => this.apiEndpoint,
        this.destroy$,
        () => this.cd.markForCheck()
      );
    }
    return this._crud;
  }

  /** Pagination + cache + the active / trash table pair for `apiEndpoint` (lazy). */
  protected get list(): PaginatedListStore<T> {
    if (!this._list) {
      this._list = new PaginatedListStore<T>(
        this.genericTableService,
        () => this.apiEndpoint,
        this.destroy$,
        this.cd,
        this.defaultFilters,
        row => this.mapListRow(row)
      );
    }
    return this._list;
  }

  /**
   * @description Maps one loaded table row before it is shown (active and trash table).
   *   Identity by default; pages override it to derive display columns from nested API data.
   * @param row Row as returned by the API.
   * @returns The row to display.
   */
  protected mapListRow(row: T): T {
    return row;
  }

  constructor(
    protected dataHandler: Core.DataHandler,
    protected cd: Core.ChangeDetectorRef,
    protected genericTableService: Core.GenericTableService
  ) {
    // After switching the admin language (personal-info dropdown), forces OnPush components to
    // re-evaluate the `strings` / `t()` output.
    this.i18n.translations$
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe(() => this.cd.markForCheck());
  }

  // ── Pass-through state - keeps the original public API unchanged ────────────

  get data(): T[] { return this.list.data; }
  set data(value: T[]) { this.list.data = value; }

  get trashData(): T[] { return this.list.trashData; }
  set trashData(value: T[]) { this.list.trashData = value; }

  get showTrashTable(): boolean { return this.list.showTrashTable; }
  set showTrashTable(value: boolean) { this.list.showTrashTable = value; }

  get currentPage(): number { return this.list.currentPage; }
  set currentPage(value: number) { this.list.currentPage = value; }

  get itemsPerPage(): number { return this.list.itemsPerPage; }
  set itemsPerPage(value: number) { this.list.itemsPerPage = value; }

  get totalItems(): number { return this.list.totalItems; }
  set totalItems(value: number) { this.list.totalItems = value; }

  get totalPages(): number { return this.list.totalPages; }
  set totalPages(value: number) { this.list.totalPages = value; }

  get trashCurrentPage(): number { return this.list.trashCurrentPage; }
  set trashCurrentPage(value: number) { this.list.trashCurrentPage = value; }

  get trashItemsPerPage(): number { return this.list.trashItemsPerPage; }
  set trashItemsPerPage(value: number) { this.list.trashItemsPerPage = value; }

  get trashTotalItems(): number { return this.list.trashTotalItems; }
  set trashTotalItems(value: number) { this.list.trashTotalItems = value; }

  get trashTotalPages(): number { return this.list.trashTotalPages; }
  set trashTotalPages(value: number) { this.list.trashTotalPages = value; }

  protected get currentActiveFilters(): Core.FilterParams { return this.list.currentActiveFilters; }

  /** Stream for the UI badge "Updated at HH:MM:SS" - active table. */
  get activeLastUpdatedAt$(): Core.Observable<Date | null> { return this.list.activeLastUpdatedAt.asObservable(); }

  public refreshData(): void {}

  ngOnInit(): void {}
  ngOnChanges(changes: Core.SimpleChanges): void {}

  /**
   * @description Cleans up resources by completing the destroy subject to unsubscribe from all
   * active streams (shared with `crud` / `list`, which got the same `destroy$`).
   */
  ngOnDestroy(): void {
    this.destroy$.next();
    this.destroy$.complete();
  }

  /**
   * @description Initializes component state with authentication guard logic.
   * @note The mount-time load respects the TTL cache (`list.loadInitial()`), not a hard
   * refetch. Components with `usesPaginatedList = false` call `this.refreshData()` directly
   * instead. Also wires the global "Refresh all" button and the optional periodic background
   * refresh.
   */
  protected initWithAuthCheck(router: Core.Router): void {
    // The default filters of the page (its own `filters` field) - "Vymazat" returns to them.
    this.captureFilterDefaults();
    this.applyLinkPreset();
    this.authService.isLoggedIn$
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe(loggedIn => {
        if (loggedIn) {
          if (this.usesPaginatedList) {
            this.list.loadInitial(this.filters);
          } else {
            this.refreshData();
          }
        } else {
          router.navigate(['/auth/login']);
        }
      });

    // Global "Refresh all" button in the admin header (TableRefreshBusService).
    this.tableRefreshBus.refreshAll$
      .pipe(Core.takeUntil(this.destroy$))
      .subscribe(() => this.forceFullRefresh(this.currentActiveFilters));

    // Optional periodic background refresh - only while the browser tab is active.
    // Low priority - can be removed / switched off without impact on the rest of the mechanism.
    timer(BaseDataComponent.BACKGROUND_REFRESH_INTERVAL_MS, BaseDataComponent.BACKGROUND_REFRESH_INTERVAL_MS)
      .pipe(
        Core.takeUntil(this.destroy$),
        rxFilter(() => !document.hidden)
      )
      .subscribe(() => this.forceFullRefresh(this.currentActiveFilters));
  }

  /**
   * @description Checks whether the current user holds any of the given permission key(s).
   * Supports OR syntax ('klic1|klic2'), same as the *appHasPermission directive and the
   * backend CheckPermission middleware. Intended for templates that render their own
   * inline action buttons instead of going through TableBuilderComponent's `buttons`
   * Input (which has its own `isButtonVisible()`) - e.g. EditLegalComponent's inline
   * edit/delete/add controls, or SettingsComponent's single-form Save button.
   * @param permission One permission key, or several separated by '|'.
   */
  public hasAnyPermission(permission: string): boolean {
    return permission.split('|').some(p => this.permissionService.hasPermission(p));
  }

  // ── Pagination / trash - delegates to PaginatedListStore ──────────────────────

  /**
   * @description "Hard" reload of the page data - the global "Refresh all" button, the background
   * refresh and the mutations of the table pages call it.
   * @param currentFilters Filters of the reload (paginated pages only).
   * @note Pages with their own data source (`usesPaginatedList = false`) reload through their
   * `refreshData()` - their endpoint is no paginated list and must never be read as one.
   */
  public forceFullRefresh(currentFilters: Core.FilterParams = this.defaultFilters): void {
    if (!this.usesPaginatedList) {
      this.refreshData();
      return;
    }
    this.list.forceFullRefresh(currentFilters);
  }

  /**
   * @description Quiet refresh of the shown table only (paginated pages, its current filters) -
   *   for background signals of the instant updates; pages with their own data source reload
   *   through refreshData().
   */
  public refreshShownQuietly(): void {
    if (!this.usesPaginatedList) {
      this.refreshData();
      return;
    }
    this.list.refreshShown();
  }

  onHandlePageChange(page: number, filters: Core.FilterParams = this.currentActiveFilters): void {
    this.list.onHandlePageChange(page, filters);
  }

  onHandleItemsPerPageChange(value: number, filters: Core.FilterParams = this.currentActiveFilters): void {
    this.list.onHandleItemsPerPageChange(value, filters);
  }

  toggleTable(): void {
    this.list.toggleTable();
  }

  toggleFilters(): void {
    this.isFilterVisible = !this.isFilterVisible;
  }

  // ── Shared table-page state and handlers ───────────────────────────────────

  /**
   * @description Whether the graph builder overlay of a table page is open.
   */
  showGraphBuilder = false;

  /**
   * @description Record loaded into the create/edit form; `null` = create a new record.
   */
  selectedItemForEdit: any | null = null;

  /**
   * @description Record shown in the details panel; `null` while the panel is closed.
   */
  selectedItemForDetails: any | null = null;

  /**
   * @description Active filter and sort parameters of a table page.
   * @note Pages with a different default sort override this field.
   */
  filters: Core.FilterParams = {
    sort_by: 'id',
    sort_direction: 'desc'
  };

  /**
   * @description The page's main table (`#activeTable` in the template), used by `exportActiveTable()`.
   * @note Angular inherits view queries from a `@Directive()` base class and resolves them against the
   *   template of the concrete page; pages without a `#activeTable` simply keep `undefined`.
   */
  @ViewChild('activeTable') activeTable!: TableBuilderComponent;

  /**
   * @description Opens the graph builder overlay (toolbar "graph" action).
   */
  openGraphBuilder(): void {
    this.showGraphBuilder = true;
    this.cd.markForCheck();
  }

  /**
   * @description Closes the graph builder overlay.
   */
  closeGraphBuilder(): void {
    this.showGraphBuilder = false;
    this.cd.markForCheck();
  }

  /**
   * @description Pagination handler of the table: loads the requested page with the page's current filters.
   * @param page 1-based page number
   */
  handlePageChange(page: number): void {
    this.onHandlePageChange(page, this.filters);
  }

  /**
   * @description Page-size handler of the table: reloads with the new page size and the current filters.
   * @param value number of rows per page
   */
  handleItemsPerPageChange(value: number): void {
    this.onHandleItemsPerPageChange(value, this.filters);
  }

  /**
   * @description Default filters of the page (its `filters` before the first load, i.e. its default
   *   sorting) - "Vymazat" returns to them. Captured by `initWithAuthCheck()`.
   */
  protected filterDefaults: Core.FilterParams | null = null;

  /**
   * @description "Filtrovat" of the filter builder: the submitted filters REPLACE the current ones
   *   (the builder sends the whole state - conditions, search, quick fields, sorting); empty values
   *   are dropped. A link preset (`?preset=…`, the bar above the table) stays until "Zobrazit vše" /
   *   "Vymazat", unless the builder has it as its own quick field. Reloads from page 1.
   * @param newFilters The whole filter state from FilterFormBuilderComponent.
   * @note Filter audit 2026-11-30: the old merge `{...filters, ...new}` kept a filter the user had
   *   emptied (F-02) and the form kept keys the page had dropped, so "Jen chyby" came back after
   *   "Zobrazit vše" (F-01).
   */
  applyFilters(newFilters: Core.FilterParams): void {
    const next: Core.FilterParams = {};
    for (const [key, value] of Object.entries(newFilters ?? {})) {
      if (value !== '' && value !== null && value !== undefined) next[key] = value;
    }
    // Context of the view, not a filter of the builder (the trash of a page) - kept.
    for (const key of BaseDataComponent.CONTEXT_FILTERS) {
      const value = this.filters?.[key];
      if (value !== undefined && value !== null && value !== '') next[key] = value;
    }
    const preset = this.filters?.[BaseDataComponent.PRESET_PARAM];
    if (!(BaseDataComponent.PRESET_PARAM in (newFilters ?? {})) && typeof preset === 'string' && this.linkPresets.includes(preset)) {
      next[BaseDataComponent.PRESET_PARAM] = preset;
    }
    this.filters = next;
    this.currentPage = 1;
    this.refreshData();
  }

  /**
   * @description "Vymazat": the default filters of the page (its own sorting, F-05), no link preset
   *   - also not in the address, so a reload does not bring it back (F-04); reloads from page 1.
   */
  clearFilters(): void {
    this.captureFilterDefaults();
    this.filters = { ...(this.filterDefaults ?? { sort_by: 'id', sort_direction: 'desc' }) };
    this.currentPage = 1;
    this.dropPresetFromAddress();
    this.refreshData();
  }

  /**
   * @description Remembers the default filters once - the page's own `filters` before anything was
   *   applied (a link preset is never part of them).
   */
  private captureFilterDefaults(): void {
    if (this.filterDefaults) return;
    const { [BaseDataComponent.PRESET_PARAM]: _preset, ...defaults } = this.filters ?? {};
    this.filterDefaults = defaults;
  }

  /** @description Filter keys of the view itself (not of the builder) that "Filtrovat" keeps. */
  private static readonly CONTEXT_FILTERS = ['only_trashed'];

  /**
   * @description Filters with the given conditions of the filter builder - a link of the page
   *   ("všechny události z této IP", a day of a chart, a tab) sets them so the builder shows them
   *   as rows the admin can change. Conditions of the same fields are replaced.
   * @param conditions Conditions to set.
   * @returns New filters (the caller assigns them and reloads).
   */
  protected filtersWithConditions(conditions: FilterCondition[]): Core.FilterParams {
    const fields = new Set(conditions.map(c => c.f));
    const kept = decodeConditions(this.filters?.[CONDITIONS_PARAM]).filter(c => !fields.has(c.f));
    const encoded = encodeConditions([...kept, ...conditions]);
    const { [CONDITIONS_PARAM]: _old, ...rest } = this.filters ?? {};
    return encoded ? { ...rest, [CONDITIONS_PARAM]: encoded } : rest;
  }

  /**
   * @description Number of active filters (the badge of the "Filtry" button): conditions, search,
   *   quick fields and a link preset.
   */
  get activeFilterCount(): number {
    return activeFilterCount(this.filters);
  }

  /**
   * @description Opens the form for a new record.
   */
  handleCreateFormOpened(): void {
    this.selectedItemForEdit = null;
    this.showCreateForm = true;
  }

  /**
   * @description Opens the form with a shallow copy of the row, so editing does not change the table row before saving.
   * @param item table row to edit
   */
  handleEditFormOpened(item: any): void {
    this.selectedItemForEdit = { ...item };
    this.showCreateForm = true;
  }

  /**
   * @description Closes the create/edit form without saving.
   */
  onCancelForm(): void {
    this.showCreateForm = false;
    this.selectedItemForEdit = null;
    this.cd.markForCheck();
  }

  /**
   * @description Closes the form when the record was saved. A refused form stays open with everything that was entered (FormRefusalService);
   *   when somebody else changed the record meanwhile, the list loads its present version.
   * @param more What else ends with the form.
   */
  protected closesFormWhenSaved<R>(more?: () => void): Core.MonoTypeOperatorFunction<R> {
    return Core.tap<R>({
      next: () => {
        this.showCreateForm = false;
        more?.();
        this.cd.markForCheck();
      },
      error: (error: Core.HttpErrorResponse) => {
        this.formRefusals.refused(error);
        if (error?.error?.error_code === 'RECORD_CHANGED') this.refreshData(); // opened again, the record is the present one
      },
    });
  }

  /**
   * @description Saves the form: PUT when the record has an id, POST otherwise; closes the form and reloads on success, a refused form stays open.
   * @param formData values emitted by the form builder
   * @note Errors are reported by the data handler; pages with extra steps (files, mapping, prefill) override this method.
   */
  handleFormSubmitted(formData: any): void {
    const request$ = formData.id
      ? this.updateData(formData.id, formData)
      : this.postData(formData);

    request$.pipe(this.closesFormWhenSaved()).subscribe({
      next: () => {
        this.alertDialogService.open(
          this.i18n.getValue('shared.success'),
          formData.id ? this.t('crud_updated_message') : this.t('crud_created_message'),
          'success'
        );
        this.refreshData();
      },
      // The data handler and the form have shown the reason.
      error: () => { /* the form stays open */ }
    });
  }

  /**
   * @description Loads the full record from the API and opens the details panel.
   * @param item table row; rows without id are ignored
   */
  handleViewDetails(item: any): void {
    if (!item.id) return;
    this.getItemDetails(item.id).subscribe({
      next: (details) => {
        this.selectedItemForDetails = details;
        this.showDetails = true;
        this.cd.markForCheck();
      }
    });
  }

  /**
   * @description Closes the details panel.
   */
  handleCloseDetails(): void {
    this.selectedItemForDetails = null;
    this.showDetails = false;
  }

  /**
   * @description Reloads the table after a row was moved to the trash.
   */
  handleItemDeleted(): void { this.refreshData(); }

  // ── Record popup (clickable rows, `?record=ID`) ────────────────────────────

  /** Name of the query parameter of the open record. */
  static readonly RECORD_PARAM = 'record';

  /** Query parameter of a list preset of a link (`?preset=open`, e.g. from the calendar). */
  static readonly PRESET_PARAM = 'preset';

  /**
   * List presets the page accepts from a link - the API list filters by the same name
   * (`preset=…`, the same query scope as the counter that linked it). The label is the key
   * `preset_<name>` of the page section. An unknown preset of the address is ignored.
   */
  protected readonly linkPresets: string[] = [];

  /**
   * @description Takes the list preset of the address into the filters (before the first load).
   *   Called by `initWithAuthCheck()`.
   */
  protected applyLinkPreset(): void {
    const name = this.recordRoute?.snapshot?.queryParamMap?.get(BaseDataComponent.PRESET_PARAM);
    if (name && this.linkPresets.includes(name)) {
      this.filters = { ...this.filters, [BaseDataComponent.PRESET_PARAM]: name };
    }
  }

  /** @returns Name of the active link preset (the bar above the table), null without one. */
  get linkFilterLabel(): string | null {
    const name = this.filters?.[BaseDataComponent.PRESET_PARAM];
    if (typeof name !== 'string' || !this.linkPresets.includes(name)) return null;
    const label = this.strings?.[`preset_${name}`];
    return typeof label === 'string' && label ? label : name;
  }

  /**
   * @description "Show all" of the link filter bar: drops the preset (filters and address) and
   *   reloads the whole list from page 1.
   */
  clearLinkPreset(): void {
    const { [BaseDataComponent.PRESET_PARAM]: _dropped, ...rest } = this.filters ?? {};
    this.filters = rest;
    this.currentPage = 1;
    this.dropPresetFromAddress();
    this.refreshData();
  }

  /**
   * @description Removes `?preset=…` from the address (when it is there), so a reload or Back does
   *   not apply the link preset again.
   */
  private dropPresetFromAddress(): void {
    if (!this.recordRoute?.snapshot?.queryParamMap?.has(BaseDataComponent.PRESET_PARAM)) return;
    this.recordRouter.navigate([], {
      relativeTo: this.recordRoute,
      queryParams: { [BaseDataComponent.PRESET_PARAM]: null },
      queryParamsHandling: 'merge',
      replaceUrl: true,
    });
  }

  /** No record actions (one shared empty array - stable for change detection). */
  private static readonly NO_RECORD_ACTIONS: Core.TableButtons[] = [];

  /** Record opened by a row click or by the address (loaded from the API); null = none. */
  recordItem: any | null = null;
  /** The popup of the open record has been shown - its closing then closes the record. */
  private recordViewShown = false;
  /** The open record was put into the history by a row click - closing goes Back. */
  private recordPushed = false;
  /** Last computed record actions - the same array while the record and the buttons stay. */
  private recordActionsCache: { item: any; buttons: Core.TableButtons[]; value: Core.TableButtons[] } | null = null;

  /**
   * Actions the popup of the record itself is, so they are not offered as its actions (a page
   * whose popup is only the detail - security events with a separate triage - keeps 'edit').
   */
  protected recordPopupActions: readonly string[] = ['details', 'edit'];

  private readonly recordRouter = inject(Router);
  private readonly recordRoute = inject(ActivatedRoute);
  private readonly recordLocation = inject(Location);

  /** The edit form of the open record (`#recordForm` in the template) - unsaved changes. */
  @ViewChild('recordForm') recordForm?: FormBuilderComponent;

  /**
   * @description The record popup edits the record (edit permission of the table: the edit row
   *   button, its permission and `visibleWhen`); otherwise the detail is shown.
   */
  get recordEditable(): boolean {
    return !!this.recordItem && !!this.activeTable?.canEditRecord(this.recordItem);
  }

  /**
   * @description Actions of the open record, left in the footer of its popup (the row buttons the
   *   user may use, e.g. Delete). Derived from the CURRENT buttons of the table - a popup opened
   *   by a link before the texts loaded gets the translated labels as soon as the buttons are
   *   rebuilt; the same array is returned while nothing changed (stable for change detection).
   */
  get recordActions(): Core.TableButtons[] {
    const table = this.activeTable;
    if (!this.recordItem || !table) return BaseDataComponent.NO_RECORD_ACTIONS;
    const cache = this.recordActionsCache;
    if (cache && cache.item === this.recordItem && cache.buttons === table.buttons) return cache.value;
    const value = table.recordActions(this.recordItem, table.buttons, this.recordPopupActions);
    this.recordActionsCache = { item: this.recordItem, buttons: table.buttons, value };
    return value;
  }

  /**
   * @description Turns the record popup on: follows `?record=ID` - opens the record of a link or
   *   a reload, closes the popup when Back removes the parameter (asking first about unsaved
   *   changes). Called by the page in `ngOnInit`.
   */
  protected watchRecordParam(): void {
    // A route without query parameters (a minimal test double) has nothing to follow.
    const params$ = this.recordRoute?.queryParamMap;
    if (!params$) return;
    params$.pipe(Core.takeUntil(this.destroy$)).subscribe(params => {
      const id = params.get(BaseDataComponent.RECORD_PARAM);
      if (id && String(this.recordItem?.id ?? '') !== id) {
        this.loadRecord(id);
      } else if (!id && this.recordItem) {
        this.onRecordParamRemoved();
      }
    });
  }

  /**
   * @description Row click: opens the record through the address (a new history entry, so Back
   *   closes the popup instead of leaving the page).
   * @param item Table row.
   */
  openRecord(item: any): void {
    if (item?.id === undefined || item?.id === null) return;
    this.recordPushed = true;
    this.recordRouter.navigate([], {
      relativeTo: this.recordRoute,
      queryParams: { [BaseDataComponent.RECORD_PARAM]: item.id },
      queryParamsHandling: 'merge',
    });
  }

  /**
   * @description Loads the record from the API (also records outside the current page of the
   *   table) and opens its popup; a missing / forbidden record leaves the address (the API error
   *   is shown by the data handler).
   * @param id Id from the address.
   */
  private loadRecord(id: string): void {
    this.getItemDetails(Number(id)).subscribe({
      next: record => {
        if (!record) { this.clearRecordParam(); return; }
        this.recordItem = record;
        this.recordViewShown = false;
        const opening = this.openRecordView(record);
        this.cd.markForCheck();
        // An opening that waits (e.g. the own password before editing a sysadmin account) and
        // ends without a popup (cancelled) closes the record - the address keeps no dead ?record.
        if (opening instanceof Promise) {
          opening.then(() => {
            if (this.recordItem === record && !this.recordViewShown && !this.isRecordViewOpen()) this.closeRecord();
          });
        }
      },
      error: () => this.clearRecordParam(),
    });
  }

  /**
   * @description Opens the popup of the page for the record: the edit form when the user may
   *   edit it (one popup = edit + detail: the read-only values above the form), otherwise the
   *   detail. Pages with their own popups keep their own logic (their `handleEditFormOpened` /
   *   `handleViewDetails`); a page whose popup is different overrides this.
   * @param record Loaded record.
   * @returns What the opening handler returned - a Promise when it waits (an edit opening that
   *   first asks for the own password), so a cancelled opening can close the record.
   */
  protected openRecordView(record: any): void | Promise<unknown> {
    if (this.recordEditable) {
      return this.handleEditFormOpened(record) as void | Promise<unknown>;
    }
    this.handleViewDetails(record);
  }

  /**
   * @description Whether the popup of the open record is shown (the closing of the popup is
   *   noticed by this - every way of closing: cancel, save, close, Escape). Pages with their own
   *   popups override it.
   */
  protected isRecordViewOpen(): boolean {
    return this.showCreateForm || this.showDetails;
  }

  /**
   * @description Closes the popup of the record without saving (Back in the browser, a deleted
   *   record). Pages with their own popups override it.
   */
  protected closeRecordView(): void {
    if (this.showCreateForm) this.onCancelForm();
    if (this.showDetails) this.handleCloseDetails();
    this.cd.markForCheck();
  }

  /**
   * @description Notices the closing of the popup of the open record (cancel, save, close,
   *   Escape - also in the own popups of a page) and closes the record: the address loses
   *   `?record`. Remembers the default filters of the page on the first check.
   */
  ngDoCheck(): void {
    // The page's default filters, at the latest on the first check (pages that load on their own).
    this.captureFilterDefaults();
    if (!this.recordItem) return;
    if (this.isRecordViewOpen()) {
      this.recordViewShown = true;
    } else if (this.recordViewShown) {
      this.closeRecord();
    }
  }

  /**
   * @description Closes the open record after its popup closed: goes Back when the row click
   *   added the history entry, otherwise only removes the parameter (a link or a reload).
   */
  closeRecord(): void {
    const pushed = this.recordPushed;
    this.recordItem = null;
    this.recordPushed = false;
    this.recordViewShown = false;
    this.cd.markForCheck();
    if (pushed) {
      this.recordLocation.back();
    } else {
      this.clearRecordParam();
    }
  }

  /** @description Removes `?record` from the address without a new history entry. */
  private clearRecordParam(): void {
    this.recordRouter.navigate([], {
      relativeTo: this.recordRoute,
      queryParams: { [BaseDataComponent.RECORD_PARAM]: null },
      queryParamsHandling: 'merge',
      replaceUrl: true,
    });
  }

  /**
   * @description Back removed `?record` while the popup is open: closes it - with unsaved changes
   *   only after the question; "keep editing" puts the parameter back.
   */
  private onRecordParamRemoved(): void {
    const id = this.recordItem?.id;
    const close = () => {
      this.recordItem = null;
      this.recordPushed = false;
      this.recordViewShown = false;
      this.closeRecordView();
    };
    const form = this.recordForm;
    if (!form?.isDirty) { close(); return; }
    form.confirmDiscard().then(discard => {
      if (discard) { close(); return; }
      this.recordPushed = true;
      this.recordRouter.navigate([], {
        relativeTo: this.recordRoute,
        queryParams: { [BaseDataComponent.RECORD_PARAM]: id },
        queryParamsHandling: 'merge',
      });
    });
  }

  /**
   * @description An action of the record popup: runs the same action as the row button of the
   *   table (Delete asks and deletes there - the popup then closes; other actions open their own
   *   popup over it, e.g. Reset password, Variants).
   * @param action `action` of the button.
   */
  onRecordAction(action: string): void {
    const table = this.activeTable;
    const item = this.recordItem;
    if (!item || !table) return;
    if (action === 'delete') {
      table.itemDeleted.pipe(
        rxFilter((deleted: any) => deleted?.id == item.id),
        take(1),
        Core.takeUntil(this.destroy$),
      ).subscribe(() => this.closeRecordView());
    }
    table.handleAction(item, action);
  }

  /**
   * @description Reloads the table after a row was restored from the trash.
   */
  handleItemRestored(): void { this.refreshData(); }

  /**
   * @description Exports the main table to CSV (toolbar "export" action); does nothing before the table is rendered.
   */
  exportActiveTable(): void {
    if (this.activeTable) this.activeTable.exportToCSV();
  }

  // ── Shared table configuration defaults ────────────────────────────────────

  /**
   * @description Row action buttons of the main table. Empty by default; set by the page.
   */
  buttons: Core.TableButtons[] = [];

  /**
   * @description Columns offered in the filter panel. Empty by default; set by the page.
   */
  filterColumns: Core.FilterColumns[] = [];

  /**
   * @description Columns shown in the details popup. Empty by default; set by the page.
   */
  detailsColumns: Core.ItemDetailsColumns[] = [];

  /**
   * @description Field definitions of the create/edit form. Empty by default; set by the page.
   */
  formFields: Core.InputDefinition[] = [];

  /**
   * @description Dispatches a toolbar button action name to the matching handler; unknown names are ignored.
   * @param action Action name emitted by the toolbar.
   */
  handleToolbarAction(action: string): void {
    const actions: { [key: string]: () => void } = {
      toggleFilters: () => this.toggleFilters(),
      handleCreateFormOpened: () => this.handleCreateFormOpened(),
      exportActiveTable: () => this.exportActiveTable(),
      triggerImport: () => this.activeTable?.importData(),
      openGraphBuilder: () => this.openGraphBuilder(),
      toggleTable: () => this.toggleTable()
    };
    if (actions[action]) actions[action]();
  }

  loadData(): void {
    if (!this.apiEndpoint) {
      this.errorMessage = this.t('base-data.api_endpoint_undefined');
      return;
    }
    this.crud.getCollection().subscribe(responseData => { this.data = responseData; });
  }

  // ── Single CRUD operations - delegates to EntityCrudService ─────────────────

  getItemDetails(id: number | undefined): Core.Observable<T> {
    return this.crud.getOne(id);
  }

  postData(data: T): Core.Observable<T> {
    return this.crud.create(data);
  }

  /**
   * @description Changes a record. The version the form was opened with goes along, so the API can refuse to overwrite a change made meanwhile.
   */
  updateData(id: number | undefined, data: T): Core.Observable<T> {
    const opened = this.selectedItemForEdit?.id === id ? this.selectedItemForEdit?.edit_version : undefined;
    if (opened && data instanceof FormData) data.set('edit_version', opened);
    return this.crud.update(id, opened && !(data instanceof FormData) ? { ...data, edit_version: opened } : data);
  }

  deleteData(id: number | undefined, forceDelete?: boolean | undefined, params?: any): Core.Observable<void> {
    return this.crud.remove(id, { forceDelete, params });
  }

  uploadData<U>(formData: FormData, targetUrl?: string): Core.Observable<U> {
    return this.crud.upload<U>(formData, targetUrl);
  }

  loadAllData(filters?: Core.FilterParams): Core.Observable<T[]> {
    if (!this.apiEndpoint) {
      return Core.throwError(() => new Error(this.t('base-data.api_endpoint_undefined')));
    }
    return this.crud.loadAll(filters);
  }
}
