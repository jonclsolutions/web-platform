/**
 * @file table-builder.component.ts
 * @path src/app/admin/components/builders/table-builder/table-builder.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description A generic, highly configurable table component for displaying datasets with
 * built-in CRUD actions, multi-format export (CSV/XLSX/JSON/TXT), append-only import, and
 * localized formatting.
 * @note `openOnRowClick` (2026-11): the rows open the record popup of the page (`rowOpened`) -
 *   no row button columns; the popup takes its actions from `recordActions()` /
 *   `canEditRecord()`, so the rules of the row buttons stay in one place.
 * @note Export size (2026-11-30): the export popup names the number of records the export holds
 *   - the selected rows, or `exportTotal` (the total of the list) - never the rows of one page.
 *   With `exportPageSize` the data is loaded page by page (a large audit log; the server logs the
 *   export once) and with `exportLimit` the admin chooses the newest N records or all of them;
 *   `exportRowMap` gives the exported records the readable columns of the detail (not to a raw export).
 *
 * @dependencies
 * - EntityCrudService: CRUD calls (row delete). Exports are audited by the server: the export
 *   loads its data with `?export=<format>` (api LogDataExport) - the browser writes no log.
 * - ConfirmDialogService: Facilitates safe delete operations (single and bulk).
 * - ExportPopupBuilderComponent: Format picker popup of the data export, incl. the column choice.
 * - ImportPopupBuilderComponent: Append-only import popup (template, upload, dry-run, commit).
 * - PermissionService: Evaluates TableButtons.permission for the row buttons and the
 *   visibility of "Delete selected" in the dropdown (canBulkDelete).
 * - CurrencyPipe, DatePipe: Standard pipes for data formatting.
 * - xlsx (SheetJS): Lazy-loaded only when the XLSX export is chosen, see downloadXlsx().
 * - IconComponent: Shared SVG icon set of the row buttons.
 * - AdminLocalizationService: Static i18n of the admin UI (NOT the web / e-shop content).
 * - UserAvatarComponent: `avatar` columns (profile photo).
 */

import {
  Component, Input, Output, EventEmitter, ChangeDetectionStrategy,
  ChangeDetectorRef, OnDestroy, OnChanges, SimpleChanges, HostListener, inject, TemplateRef } from '@angular/core';
import { CommonModule, CurrencyPipe, DatePipe } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { HttpErrorResponse, HttpParams } from '@angular/common/http';
import { firstValueFrom, Subject, takeUntil } from 'rxjs';

import { DataHandler } from '../../../../core/services/data-handler.service';
import { EntityCrudService } from '../../../../core/services/entity-crud.service';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { AuthService } from '../../../../core/auth/auth.service';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { ColumnDefinition } from '../../../../shared/interfaces/generic-form-column-definiton';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import { TableButtons } from '../../../../shared/interfaces/table-buttons';
import { InputDefinition } from '../../../../shared/interfaces/input-definiton';
import { ExportFormat } from '../../../../shared/interfaces/export-format';
import { UserAvatarComponent } from '../../user-avatar/user-avatar.component';
import { ExportPopupBuilderComponent, ExportColumnOption, ExportSelection } from '../export-popup-builder/export-popup-builder.component';
import { ImportPopupBuilderComponent } from '../import-popup-builder/import-popup-builder.component';
import { IconComponent } from '../../../../shared/components/icon/icon.component';
import { spreadsheetSafe } from '../../../../shared/utils/spreadsheet-safe';
import { adminDateFormat, adminDateKind } from '../../../shared-date/admin-date-format';
import { BadgeTone, badgeToneOf } from '../badge-tones';
import { TableCardLayout, cardLayoutOf, cardMetaNeedsLabel, columnFits, phoneQuery as phoneMediaQuery, primaryColumnOf } from '../table-cards';
import { authorCellLabel } from '../../record-history/record-history';
const DEFAULT_EXPORT_EXCLUDED_KEYS = [
  'user_password_hash',
  'user_password_salt',
  'password',
  'password_hash',
  'is_deleted',
  'deleted_at',
];

const SENSITIVE_JSON_KEYS = new Set([
  'password',
  'password_hash',
  'password_confirmation',
  'token',
  'access_token',
  'refresh_token',
  'login_token',
  'secret',
  'api_key',
  'api_secret',
  'otp',
  'code',
  'pin',
  'authorization',
]);
/**
 * @description One row of the allowed-values hint of the import - shown in
 * ImportPopupBuilderComponent on the "upload" step, so the user does not fill a CSV column
 * blindly and risk the import validation (Store*Request `in:...` rule) refusing the row for an
 * unknown value.
 */
export interface ImportEnumHint {
  key: string;
  label: string;
  options: { value: string; label: string }[];
}

@Component({
  selector: 'app-table-builder',
  standalone: true,
  imports: [CommonModule, FormsModule, ExportPopupBuilderComponent, ImportPopupBuilderComponent, IconComponent, UserAvatarComponent],
  templateUrl: './table-builder.component.html',
  styleUrls: ['../table-style.css', '../../../shared-styles/badge.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class TableBuilderComponent implements OnDestroy, OnChanges {
  @Input() data: any[] = [];
  @Input('columns') columnDefinitions: ColumnDefinition[] = [];
  @Input() inputDefinitions: InputDefinition[] = [];
  @Input() tableCaption?: string;
  @Input() apiEndpoint: string = '';
  @Input() uploadsBaseUrl: string = '';
  @Input() buttons: TableButtons[] = [];
  @Input() isAdminTable: boolean = false;
  @Input() isFullWidth: boolean = true;
  @Input() currentFilters: any = {};
  /** Number of all records of the list (its pagination) - the export popup names it. */
  @Input() exportTotal: number | null = null;
  /** Rows of one page of an export loaded by pages (null = the whole list at once). */
  @Input() exportPageSize: number | null = null;
  /** Largest export offered by default (the newest records) - more only on purpose. */
  @Input() exportLimit: number | null = null;
  /**
   * Prepares a loaded record for the export (the same view as its detail - e.g. the readable
   * columns of a log row); null = the records as the API sends them.
   */
  @Input() exportRowMap: ((row: any) => any) | null = null;

  @Input() excludeFromExport: string[] = [];

  @Input() detailsColumns: { key: string; displayName: string; type?: string; format?: string; importable?: boolean }[] = [];

  @Input() lastUpdatedAt: Date | null = null;
  /**
   * Footer content of the page (its paging), shown on the right of the one-row table footer:
   * `<ng-template #tablePager><app-pagination-buttons-builder layout="inline" …>` + `[footer]="tablePager"`.
   */
  @Input() footer: TemplateRef<unknown> | null = null;

  /**
   * @description Offers "Delete selected" in the bulk-actions dropdown (still only with an active
   * `delete_button` the user has the permission of). OPT-IN: set it only on a table whose API
   * resource has `POST {apiEndpoint}/bulk-delete` (a controller `bulkDestroy()`) - by default the
   * action is hidden, so a table without that endpoint never offers an action ending in a 404
   * (VT-14). Tables without bulk deletion on purpose (core/users - sysadmin protection; shop
   * orders, customers, products, coupons, shipping methods; security events - purge instead)
   * leave it off. Single deletion (row button) is NOT affected.
   */
  @Input() bulkDeleteEnabled: boolean = false;
  /**
   * @description Why the API may keep some of the selected records (the page knows its rule, e.g.
   *   "an open survey with responses is deleted only after closing") - added to the message of a
   *   bulk deletion that kept some ('' = only the generic message).
   */
  @Input() bulkSkipHint: string = '';
  /**
   * Rows open the record popup (2026-11): a click on a row (or Enter on a focused row) emits
   * `rowOpened`; the row button columns are not shown - their actions are in the footer of the
   * popup (`recordActions()`), with the same permission / `visibleWhen` rules. Off by default.
   */
  @Input() openOnRowClick: boolean = false;
  /**
   * Phone (≤ 640px, 2026-11): the rows are compact cards instead of the table - title, coloured
   * labels, date and up to 2 short values (table-cards.ts); a tap opens the record
   * (`openOnRowClick`). Bulk selection has its own mode ("Vybrat" above the cards). On for every
   * table; false keeps the table on a phone too.
   */
  @Input() mobileCards: boolean = true;
  /**
   * Column widths by their content (2026-11, review point 8): short columns (ID, date, label,
   * number, price, yes / no, picture) are exactly as wide as their content and never wrap; text
   * columns share the rest (by the length of their content, at least a readable minimum) and a
   * long text ends with "…" (the whole text in the record window). On for every table; false =
   * equal columns.
   */
  @Input() autoColumnWidths: boolean = true;

  /** Name of a list preset opened from a link (`?preset=…`) - the bar above the table says what the list shows. */
  @Input() linkFilterLabel: string | null = null;
  /** "Show all" of the link filter bar. */
  @Output() linkFilterCleared = new EventEmitter<void>();
  @Output() itemDeleted = new EventEmitter<any>();
  @Output() createFormOpened = new EventEmitter<void>();
  @Output() editFormOpened = new EventEmitter<any>();
  @Output() viewDetailsOpened = new EventEmitter<any>();
  @Output() generateFormOpened = new EventEmitter<any>();
  @Output() resetPasswordFormOpened = new EventEmitter<any>();
  /**
   * @description "Activation" button in the row (visible only on rows matching `visibleWhen`,
   * see administrators.config.ts) - the page wires it to POST core/users/{id}/resend-activation.
   * Same pattern as the other *Opened events - TableBuilderComponent only forwards it, no
   * business logic.
   */
  @Output() resendActivationOpened = new EventEmitter<any>();
  /**
   * @description "Link to a new password" button in the row (accounts, 2026-11-29) - the page sends
   * the account a link to set its password itself (POST core/users/{id}/send-password-reset).
   * Only forwarded, like the other *Opened events.
   */
  @Output() passwordLinkRequested = new EventEmitter<any>();
  @Output() openImagesModal = new EventEmitter<any>();
  @Output() openVariantsModal = new EventEmitter<any>();
  @Output() customerOrdersOpened = new EventEmitter<any>();
  /** Row action the table does not know - the page runs it itself. */
  @Output() customActionTriggered = new EventEmitter<{ item: any; action: string }>();
  /** Row action 'anonymize' (GDPR erasure that keeps the orders, shop customers - finding #22). */
  @Output() anonymizeRequested = new EventEmitter<any>();
  /** Row action 'export_personal_data' (GDPR access request). */
  @Output() personalDataExportRequested = new EventEmitter<any>();
  /** Row action 'merge' (more records of one person or thing). */
  @Output() mergeRequested = new EventEmitter<any>();

  /** Further actions of the bulk menu, e.g. a change of the state (the page does them and refreshes the list). */
  @Input() bulkActions: { action: string; label: string }[] = [];
  /** An action of `bulkActions` was chosen for the selected rows. */
  @Output() bulkActionTriggered = new EventEmitter<{ action: string; ids: any[] }>();

  @Output() refreshRequested = new EventEmitter<void>();
  /** A row was opened (`openOnRowClick`) - the page opens the record popup. */
  @Output() rowOpened = new EventEmitter<any>();

  /**
   * @description Emitted after a successful import (synchronous or queued). The parent page
   * reacts like to itemDeleted / refreshRequested, typically with forceFullRefresh(), so the new
   * records show at once (unlike deletion, this component has no local copy of newly created
   * rows - they must come from the API again).
   */
  @Output() importCompleted = new EventEmitter<void>();

  showExportPopup = false;
  isExporting = false;
  /** Progress of an export loaded by pages ("Načteno 10 000 z 48 211"). */
  exportProgressText = '';
  exportSelectedOnly = false;

  /** Controls the visibility of the import popup (opened by importData()). */
  showImportPopup = false;

  selectedIds = new Set<any>();
  showBulkMenu = false;
  bulkDeleting = false;

  public alertDialogService = inject(AlertDialogService);
  public authService = inject(AuthService);
  public permissionService = inject(PermissionService);

  public readonly i18n = inject(AdminLocalizationService);
  public get strings(): any { return this.i18n.getMergedSection('table-builder'); }
  public t(key: string): string { return this.i18n.getValue(`table-builder.${key}`); }

  /**
   * @description A message of a bulk deletion with the reason of the page why records were kept.
   * @param message The generic message.
   * @returns The message, then the hint as its own paragraph (when the page gives one).
   */
  private withSkipHint(message: string): string {
    return this.bulkSkipHint ? `${message}\n\n${this.bulkSkipHint}` : message;
  }

  private processingItemIds = new Set<any>();
  private destroy$ = new Subject<void>();

  private _crud?: EntityCrudService<any>;

  private get crud(): EntityCrudService<any> {
    if (!this._crud) {
      this._crud = new EntityCrudService<any>(
        this.dataHandler, () => this.apiEndpoint, this.destroy$, () => this.cd.markForCheck()
      );
    }
    return this._crud;
  }

  /**
 * @description Derives the allowed-values hint of the import - only the columns that are
 * `importable: true` (see `detailsColumns`) AND have an `options` list on the matching
 * `InputDefinition` (enum columns like status / priority / thema). Plain text columns (no
 * `options`) are left out - they have no restriction, the legend would be empty / confusing.
 */
get importEnumHints(): ImportEnumHint[] {
  return this.detailsColumns
    .filter(col => col.importable === true)
    .map(col => {
      const fieldDef = this.inputDefinitions.find(i => i.column_name === col.key);
      if (!fieldDef?.options || fieldDef.options.length === 0) return null;
      return { key: col.key, label: col.displayName, options: fieldDef.options };
    })
    .filter((hint): hint is ImportEnumHint => hint !== null);
}

  constructor(
    private dataHandler: DataHandler,
    private cd: ChangeDetectorRef,
    private confirmDialogService: ConfirmDialogService,
  ) {
    this.i18n.translations$.pipe(takeUntil(this.destroy$)).subscribe(() => this.cd.markForCheck());
    this.isPhone = !!this.phoneQuery?.matches;
    this.phoneQuery?.addEventListener('change', this.onPhoneQueryChange);
  }

  ngOnChanges(changes: SimpleChanges): void {
    if (changes['data'] && !changes['data'].firstChange) {
      this.selectedIds.clear();
      this.showBulkMenu = false;
    }
  }

  ngOnDestroy(): void {
    this.phoneQuery?.removeEventListener('change', this.onPhoneQueryChange);
    this.destroy$.next();
    this.destroy$.complete();
  }

  // ══════════════════════════════════════════════════════════════════════
  // PHONE CARDS (`mobileCards`)
  // ══════════════════════════════════════════════════════════════════════

  /** The window is phone-sized (matchMedia, updated on a change). */
  isPhone = false;

  /** Selection mode of the cards: a tap selects instead of opening the record. */
  selectMode = false;

  private phoneQuery: MediaQueryList | null = phoneMediaQuery();

  private readonly onPhoneQueryChange = (event: MediaQueryListEvent): void => {
    this.isPhone = event.matches;
    if (!this.isPhone) this.selectMode = false;
    this.cd.markForCheck();
  };

  /** Columns of the card, cached for the current column definitions. */
  private cardLayoutCache: { columns: ColumnDefinition[]; layout: TableCardLayout } | null = null;

  /** @description The rows are shown as cards: `mobileCards` on and a phone-sized window. */
  get showCards(): boolean {
    return this.mobileCards && this.isPhone;
  }

  /** @description Which columns go where on the card (table-cards.ts), cached per column set. */
  get cardLayout(): TableCardLayout {
    const columns = this.columnDefinitions || [];
    if (this.cardLayoutCache?.columns !== columns) this.cardLayoutCache = { columns, layout: cardLayoutOf(columns) };
    return this.cardLayoutCache.layout;
  }

  /** @description A short value of a card needs its header (not an e-mail, a phone, a price …). */
  cardMetaNeedsLabel(column: ColumnDefinition): boolean {
    return cardMetaNeedsLabel(column);
  }

  /**
   * @description Title of a card - the values of the title columns joined by a space, the ID
   *   when they are empty.
   * @param item Record of the card.
   */
  cardTitle(item: any): string {
    const text = this.cardLayout.titles
      .map(column => this.getCellValue(item, column))
      .filter(value => value !== null && value !== undefined && String(value).trim() !== '')
      .join(' ');
    return text || `#${item?.id ?? ''}`;
  }

  /** @description The column is fitted to its content (`autoColumnWidths`, table-cards.ts). */
  columnFits(column: ColumnDefinition): boolean {
    return columnFits(column);
  }

  /**
   * @description The table has a text column sharing the spare width; without one (all columns
   *   short) the short columns share it themselves (`auto-widths--all-fit`).
   */
  get hasFlexColumn(): boolean {
    return (this.columnDefinitions || []).some(col => !col.hidden && !columnFits(col));
  }

  /** @description Switches the selection mode of the cards; leaving it clears the selection. */
  toggleSelectMode(): void {
    this.selectMode = !this.selectMode;
    if (!this.selectMode) this.clearSelection();
    this.cd.markForCheck();
  }

  /**
   * @description Tap on a card: in the selection mode it selects / unselects the record (a record
   *   that may not be selected stays as it is), otherwise it opens the record.
   * @param item Record of the card.
   */
  onCardClick(item: any): void {
    if (this.selectMode) {
      if (this.isSelectionDisabled(item)) return;
      if (this.selectedIds.has(item.id)) this.selectedIds.delete(item.id);
      else this.selectedIds.add(item.id);
      this.cd.markForCheck();
      return;
    }
    if (this.openOnRowClick) this.rowOpened.emit(item);
  }

  /**
   * @description Enter / Space on a focused card does what a tap does.
   * @param event Keyboard event.
   * @param item Record of the card.
   */
  onCardKeydown(event: KeyboardEvent, item: any): void {
    if (event.key !== 'Enter' && event.key !== ' ') return;
    event.preventDefault();
    this.onCardClick(item);
  }

  @HostListener('document:click')
  onDocumentClick(): void {
    if (this.showBulkMenu) {
      this.showBulkMenu = false;
      this.cd.markForCheck();
    }
  }

  /**
   * @description Tone of the coloured label of a cell (a column with `tones`), null without one
   *   (or an empty value). The value is the field `toneKey` when the cell shows its label.
   * @param item Row.
   * @param column Column.
   */
  badgeTone(item: any, column: ColumnDefinition): BadgeTone | null {
    if (!column.tones) return null;
    const value = (column.toneKey ?? column.key).split('.').reduce((obj: any, key) => obj?.[key], item);
    return badgeToneOf(column.tones, value);
  }

  /**
   * @description Pattern of a date cell (and of a date in the export): the ONE admin format -
   *   the day, or the day with time for a column with a time; a table never shows seconds
   *   (admin-date-format.ts; was 'short' = "20.11.26 22:51" next to "24. 11. 2026").
   * @param format Format of the column.
   */
  tableDateFormat(format?: string | null): string {
    const kind = adminDateKind(format, 'date');
    return adminDateFormat(this.i18n, kind === 'datetime_seconds' ? 'datetime' : kind);
  }

  getCellValue(item: any, column: ColumnDefinition): any {
    const keys = column.key.split('.');
    const value = keys.reduce((obj, key) => obj?.[key], item);

    switch (column.type) {
      case 'currency': {
        if (value === undefined || value === null || value === '') return '';
        const currency = String((column.currencyKey && item[column.currencyKey]) || column.currencyCode || 'EUR').toUpperCase();
        const locale = this.i18n.getDateLocale();  // admin language, was 'cs-CZ' (finding #50)
        try {
          return (new CurrencyPipe(locale)).transform(value, currency, 'symbol-narrow', '1.2-2');
        } catch (e) {
          return `${value} ${currency}`;
        }
      }
      case 'date':
        return value ? (new DatePipe(this.i18n.getDateLocale())).transform(value, this.tableDateFormat(column.format)) : '';
      case 'boolean':
        return (value == true || value === 'true' || value == 1)
          ? this.i18n.getValue('shared.yes')
          : this.i18n.getValue('shared.no');
      case 'image':
        // A whole address of the API stays as it is.
        return value ? (/^https?:/.test(value) ? value : `${this.uploadsBaseUrl}${value}`) : '';
      case 'avatar':
        return value || null;
      case 'author':
        // who created / changed the record (issue #82): an e-mail, or the name of the kind
        return authorCellLabel(value, this.i18n);
      default:
        const fieldDef = this.inputDefinitions.find(i => i.column_name === column.key);
        if (fieldDef?.options) {
          const option = fieldDef.options.find(opt => String(opt.value) === String(value));
          return option ? option.label : value;
        }
        return value;
    }
  }

  /**
   * @description Permission-only check (global, per logged-in user). Building block of
   * isButtonVisibleForItem() / isButtonColumnVisible() below, usable on its own as well.
   */
  isButtonVisible(button: TableButtons): boolean {
    if (!button.permission) return true;
    return button.permission.split('|').some(p => this.permissionService.hasPermission(p));
  }

  /**
   * @description Decides whether the button is shown on a SPECIFIC row - combines the
   * permission check (isButtonVisible) with the optional per-row condition
   * (`button.visibleWhen`). Without `visibleWhen` the result equals isButtonVisible(). Used when
   * rendering the <button> inside the <td> (see .html).
   */
  isButtonVisibleForItem(button: TableButtons, item: any): boolean {
    if (!this.isButtonVisible(button)) return false;
    return !button.visibleWhen || button.visibleWhen(item);
  }

  /**
   * @description Whether at least ONE row of the current page (`this.data`) needs the button -
   * decides whether the column header is rendered at all. Without `visibleWhen` (no per-row
   * condition) the column is always shown when the permission check passes, regardless of the
   * data.
   */
  hasAnyRowForButton(button: TableButtons): boolean {
    if (!button.visibleWhen) return true;
    return (this.data || []).some(item => button.visibleWhen!(item));
  }

  /**
   * @description Combined condition for rendering the WHOLE column (header and colspanValue) -
   * the permission and "does it make sense on this page of data" at once. Used by the header
   * cells of the template instead of isButtonVisible() alone.
   */
  isButtonColumnVisible(button: TableButtons): boolean {
    if (this.openOnRowClick) return false;
    return this.isButtonVisible(button) && this.hasAnyRowForButton(button);
  }

  /**
   * @description Key of the main column of a clickable row: the column marked `primary`, else
   *   the first shown text column after `id` (a photo / picture column is skipped), else the
   *   first shown one.
   */
  get primaryColumnKey(): string | null {
    return primaryColumnOf(this.columnDefinitions)?.key ?? null;
  }

  /**
   * @description Click on a row (`openOnRowClick`): opens the record unless the click belongs to
   *   a control of the row (checkbox, link, button, field) or ends a text selection inside it
   *   (copying an e-mail must not open the popup).
   * @param event Click event.
   * @param item Row record.
   */
  onRowClick(event: MouseEvent, item: any): void {
    if (!this.openOnRowClick) return;
    const target = event.target as HTMLElement | null;
    if (target?.closest('a, button, input, select, textarea, label, .checkbox-cell')) return;
    const selection = typeof window !== 'undefined' ? window.getSelection() : null;
    const row = event.currentTarget as HTMLElement | null;
    if (selection && !selection.isCollapsed && selection.toString().trim() && row && selection.anchorNode && row.contains(selection.anchorNode)) return;
    this.rowOpened.emit(item);
  }

  /**
   * @description Enter on a focused row opens it (keyboard access of `openOnRowClick`); Enter
   *   on a control inside the row keeps its own meaning.
   * @param event Keyboard event.
   * @param item Row record.
   */
  onRowKeydown(event: KeyboardEvent, item: any): void {
    if (!this.openOnRowClick || event.key !== 'Enter' || event.target !== event.currentTarget) return;
    event.preventDefault();
    this.rowOpened.emit(item);
  }

  /**
   * @description Whether the record popup of a row opens for editing: the edit row button exists
   *   and the user may use it on this record (permission + `visibleWhen`); otherwise the popup
   *   only shows the values.
   * @param item Record.
   */
  canEditRecord(item: any): boolean {
    const edit = (this.buttons || []).find(button => button.action === 'edit' && button.isActive);
    return !!edit && this.isButtonVisibleForItem(edit, item);
  }

  /**
   * @description Actions of the record popup of a row (`openOnRowClick`): the row buttons except
   *   details and edit (the popup itself is both), only those the user may use on this record -
   *   the same permission and `visibleWhen` rules as the row buttons; deleting the own account
   *   of an admin table is not offered (as the disabled row button).
   * @param item Record.
   * @param buttons Buttons (default: the buttons of this table).
   * @param excluded Actions the popup itself is (default details and edit; a page whose popup is
   *   only the detail - e.g. the security events with a separate triage - keeps 'edit' as an action).
   */
  recordActions(item: any, buttons: TableButtons[] = this.buttons, excluded: readonly string[] = ['details', 'edit']): TableButtons[] {
    return (buttons || []).filter(button => button.isActive
      && !excluded.includes(button.action)
      && this.isButtonVisibleForItem(button, item)
      && !(button.type === 'delete_button' && this.isAdminTable && item?.id == this.authService.getUserId()));
  }

  /**
   * @description Aria label of the checkbox of a specific row (contains the record ID). A method
   * instead of an inline .replace() in the template - more readable and easier to test.
   */
  rowSelectAriaLabel(id: any): string {
    return this.strings.select_row_aria.replace('{id}', String(id));
  }

  /**
   * @description Text of the bulk bar "{count} selected" - see rowSelectAriaLabel() above for why
   * a getter and not inline interpolation in the template.
   */
  get bulkCountLabel(): string {
    return this.strings.bulk_count_label.replace('{count}', String(this.selectedIds.size));
  }

  handleAction(item: any, buttonAction: string): void {
    if (this.processingItemIds.has(item.id)) {
      console.warn(`Action for item ID ${item.id} is already in progress.`);
      return;
    }

    this.processingItemIds.add(item.id);

    setTimeout(() => {
      try {
        switch (buttonAction) {
          case 'generate_form': this.generateFormOpened.emit(item); break;
          case 'details': this.viewDetailsOpened.emit(item); break;
          case 'edit': this.editFormOpened.emit(item); break;
          case 'delete': this.onDeleteAction(item); break;
          case 'password_reset': this.resetPasswordFormOpened.emit(item); break;
          case 'resend_activation': this.resendActivationOpened.emit(item); break;
          case 'password_link': this.passwordLinkRequested.emit(item); break;
          case 'custom_prod_var': this.openVariantsModal.emit(item); break;
          case 'custom_prod_img': this.openImagesModal.emit(item); break;
          case 'customer_orders': this.customerOrdersOpened.emit(item); break;
          case 'anonymize': this.anonymizeRequested.emit(item); break;
          case 'export_personal_data': this.personalDataExportRequested.emit(item); break;
          case 'merge': this.mergeRequested.emit(item); break;
          // Actions only one page has (e.g. the PDF of an invoice).
          default: this.customActionTriggered.emit({ item, action: buttonAction });
        }
        this.cd.markForCheck();
      } finally {
        setTimeout(() => { this.processingItemIds.delete(item.id); }, 500);
      }
    }, 0);
  }

  public onDeleteAction(item: any): void {
    this.confirmDialogService.open(this.t('confirm_delete_title'), this.t('confirm_delete_message'))
      .then(result => {
        if (result) {
          this.crud.remove(item.id).subscribe({
            next: () => {
              this.removeItemFromLocal(item.id);
              this.selectedIds.delete(item.id);
              this.itemDeleted.emit(item);
              this.alertDialogService.open(this.i18n.getValue('shared.success'), this.t('delete_success_message'), 'success');
            },
            error: () => {
              this.processingItemIds.delete(item.id);
            }
          });
        } else {
          this.processingItemIds.delete(item.id);
        }
      })
      .catch(() => { this.processingItemIds.delete(item.id); });
  }

  private removeItemFromLocal(id: any): void {
    const index = this.data.findIndex(d => d.id === id);
    if (index > -1) {
      this.data.splice(index, 1);
      this.cd.markForCheck();
    }
  }

  get canBulkSelect(): boolean {
    return true;
  }

  get canBulkDelete(): boolean {
    if (!this.bulkDeleteEnabled) return false;
    const deleteBtn = this.buttons?.find(b => b.type === 'delete_button' && b.isActive);
    return !!deleteBtn && this.isButtonVisible(deleteBtn);
  }

  get selectableIds(): any[] {
    return (this.data || [])
      .filter(item => !(this.isAdminTable && item.id == this.authService.getUserId()))
      .map(item => item.id);
  }

  isSelected(id: any): boolean {
    return this.selectedIds.has(id);
  }

  isSelectionDisabled(item: any): boolean {
    return this.isAdminTable && item.id == this.authService.getUserId();
  }

  toggleSelection(id: any, event: Event): void {
    const checked = (event.target as HTMLInputElement).checked;
    if (checked) {
      this.selectedIds.add(id);
    } else {
      this.selectedIds.delete(id);
    }
    this.cd.markForCheck();
  }

  get isAllOnPageSelected(): boolean {
    const ids = this.selectableIds;
    return ids.length > 0 && ids.every(id => this.selectedIds.has(id));
  }

  get isSomeOnPageSelected(): boolean {
    if (this.isAllOnPageSelected) return false;
    return this.selectableIds.some(id => this.selectedIds.has(id));
  }

  toggleSelectAllOnPage(event: Event): void {
    const checked = (event.target as HTMLInputElement).checked;
    const ids = this.selectableIds;
    if (checked) {
      ids.forEach(id => this.selectedIds.add(id));
    } else {
      ids.forEach(id => this.selectedIds.delete(id));
    }
    this.cd.markForCheck();
  }

  clearSelection(): void {
    this.selectedIds.clear();
    this.showBulkMenu = false;
    this.cd.markForCheck();
  }

  toggleBulkMenu(): void {
    this.showBulkMenu = !this.showBulkMenu;
    this.cd.markForCheck();
  }

  /**
   * @description Bulk-deletes all selected rows with ONE HTTP request to
   * `{apiEndpoint}/bulk-delete` (the controller of the table must have a `bulkDestroy()`
   * method), not N parallel single DELETE calls.
   * @note Offered only with `bulkDeleteEnabled` (tables whose resource has the endpoint); a
   * failure (e.g. a missing endpoint) is still caught in the `catch` block below and shown as an
   * error message, never a silent failure.
   */
  async onBulkDeleteClick(): Promise<void> {
    if (!this.canBulkDelete || this.selectedIds.size === 0 || this.bulkDeleting) return;
    this.showBulkMenu = false;

    const count = this.selectedIds.size;
    const confirmed = await this.confirmDialogService.open(
      this.t('confirm_bulk_delete_title'),
      this.t('confirm_bulk_delete_message').replace('{count}', String(count))
    );
    if (!confirmed) return;

    const ids = Array.from(this.selectedIds);
    this.bulkDeleting = true;
    this.cd.markForCheck();

    try {
      const res = await firstValueFrom(
        this.dataHandler.post<{ deleted_count: number; skipped_count: number; requested: number }>(
          `${this.apiEndpoint}/bulk-delete`,
          { ids }
        )
      );

      ids.forEach(id => {
        this.removeItemFromLocal(id);
        this.selectedIds.delete(id);
      });

      if (res.skipped_count === 0) {
        this.alertDialogService.open(
          this.i18n.getValue('shared.success'),
          this.t('bulk_delete_success_message').replace('{deleted}', String(res.deleted_count)),
          'success'
        );
      } else if (res.deleted_count === 0) {
        this.alertDialogService.open(
          this.t('bulk_delete_fail_title'),
          this.withSkipHint(this.t('bulk_delete_fail_message').replace('{requested}', String(res.requested))),
          'danger'
        );
      } else {
        this.alertDialogService.open(
          this.t('bulk_delete_partial_title'),
          this.withSkipHint(this.t('bulk_delete_partial_message')
            .replace('{deleted}', String(res.deleted_count))
            .replace('{requested}', String(res.requested))
            .replace('{skipped}', String(res.skipped_count))),
          'warning'
        );
      }

      this.itemDeleted.emit(ids);
    } catch (err) {
      // DataHandler.handleError() already showed a toast for this HTTP error.
      // No further action needed here.
    } finally {
      this.bulkDeleting = false;
      this.cd.markForCheck();
    }
  }

  /**
   * @description Hands an action of the page over with the selected rows; the selection stays until the list is loaded again.
   * @param action One of `bulkActions`.
   */
  onBulkActionClick(action: string): void {
    if (this.selectedIds.size === 0) return;
    this.showBulkMenu = false;
    this.bulkActionTriggered.emit({ action, ids: [...this.selectedIds] });
    this.cd.markForCheck();
  }

  onBulkExportClick(): void {
    if (this.selectedIds.size === 0) return;
    this.showBulkMenu = false;
    this.exportSelectedOnly = true;
    this.exportableColumnOptions = this.computeExportableColumnOptions();
    this.importableColumnOptions = this.computeImportableColumnOptions();
    this.showExportPopup = true;
    this.cd.markForCheck();
  }

  onRefreshClick(): void {
    this.refreshRequested.emit();
  }

  exportToCSV(): void {
    this.exportSelectedOnly = false;
    this.exportableColumnOptions = this.computeExportableColumnOptions();
    this.importableColumnOptions = this.computeImportableColumnOptions();
    this.showExportPopup = true;
    this.cd.markForCheck();
  }

  closeExportPopup(): void {
    if (this.isExporting) return;
    this.showExportPopup = false;
    this.exportSelectedOnly = false;
    this.cd.markForCheck();
  }

  exportableColumnOptions: ExportColumnOption[] = [];

  /**
   * @description Subset of `detailsColumns` marked `importable: true` - offered in the export
   * popup as a checkbox list once the admin switches on "Export in raw format". An empty array =
   * the resource has no import yet, `hasImportableColumns` is `false` and the toggle is not
   * offered at all.
   */
  importableColumnOptions: ExportColumnOption[] = [];

  /**
   * @description Whether offering "Export in raw format" makes sense for this table - only when
   * at least one column of `detailsColumns` has `importable: true`. Used as the
   * `[showRawFormatOption]` binding of the export popup.
   */
  get hasImportableColumns(): boolean {
    return this.detailsColumns.some(col => col.importable === true);
  }

  private computeExportableColumnOptions(): ExportColumnOption[] {
    return this.exportColumns.map(col => ({ key: col.key, label: col.displayName || col.key }));
  }

  /**
   * @description Columns of a readable export: the detail columns, plus the author columns of the
   *   table ("Vytvořil", "Naposledy upravil" - shown in the list, not in the detail; issue #82,
   *   audit 2026-12-03 2nd round #25).
   */
  private get exportColumns(): { key: string; displayName: string; type?: string; format?: string }[] {
    const excludedKeys = new Set([...DEFAULT_EXPORT_EXCLUDED_KEYS, ...this.excludeFromExport]);
    const detail = this.detailsColumns.filter(col => !excludedKeys.has(col.key));
    const authors = (this.columnDefinitions || [])
      .filter(col => col.type === 'author' && !detail.some(d => d.key === col.key))
      .map(col => ({ key: col.key, displayName: col.header, type: 'author' }));
    return [...detail, ...authors];
  }

  /**
   * @description Computes the column list of the RAW export - only `importable: true` columns,
   * label = the TECHNICAL column name (`col.key`), not the human label, because in raw mode the
   * file header is exactly what the import expects as the column name.
   */
  private computeImportableColumnOptions(): ExportColumnOption[] {
    return this.detailsColumns
      .filter(col => col.importable === true)
      .map(col => ({ key: col.key, label: col.key }));
  }

  /**
   * @description Data of an export, always loaded from the API with `export` (the server logs the
   *   export it serves - LogDataExport); "selected only" keeps the selected rows of that answer.
   * @param exportParam `<format>` or `raw_<format>`.
   */
  private async resolveExportData(exportParam: string, limit: number | null = null): Promise<any[]> {
    if (this.exportPageSize && !this.exportSelectedOnly) {
      return this.loadExportPages(exportParam, this.exportPageSize, limit);
    }
    const responseData = await firstValueFrom(this.loadDataAsCollection(exportParam));
    const rows = Array.isArray(responseData) ? responseData : [];
    return this.exportSelectedOnly ? rows.filter(item => this.selectedIds.has(item.id)) : rows;
  }

  /**
   * @description Loads the records of an export page by page (newest first unless the list is
   *   sorted otherwise) up to the limit; the server logs the export once, for its first page,
   *   with the number the admin asked for (`export_limit`).
   * @param exportParam Value of `export` (format of the server log).
   * @param pageSize Rows of one page.
   * @param limit Most records, null = all.
   * @returns The records.
   */
  private async loadExportPages(exportParam: string, pageSize: number, limit: number | null): Promise<any[]> {
    const rows: any[] = [];
    const params: Record<string, string> = { per_page: String(pageSize), export: exportParam };
    for (const [key, value] of Object.entries(this.currentFilters ?? {})) {
      if (value !== null && value !== undefined && value !== '' && key !== 'page' && key !== 'per_page') params[key] = String(value);
    }
    params['sort_by'] ??= 'id';
    params['sort_direction'] ??= 'desc';
    if (limit) params['export_limit'] = String(limit);

    let page = 1;
    let lastPage = 1;
    let total = 0;
    do {
      const query = new HttpParams({ fromObject: { ...params, page: String(page) } }).toString();
      const res = await firstValueFrom(this.dataHandler.getWithMeta<any[], { last_page?: number; total?: number }>(`${this.apiEndpoint}?${query}`));
      rows.push(...(Array.isArray(res?.data) ? res.data : []));
      lastPage = Number(res?.meta?.last_page) || 1;
      total = Number(res?.meta?.total) || rows.length;
      const goal = limit ? Math.min(limit, total) : total;
      this.exportProgressText = this.t('export_progress')
        .replace('{loaded}', Math.min(rows.length, goal).toLocaleString(this.i18n.getDateLocale()))
        .replace('{total}', goal.toLocaleString(this.i18n.getDateLocale()));
      this.cd.markForCheck();
      page++;
    } while (page <= lastPage && (!limit || rows.length < limit));

    return limit ? rows.slice(0, limit) : rows;
  }

  async handleExportFormatSelected(selection: ExportSelection): Promise<void> {
    if (this.isExporting) return;
    this.isExporting = true;
    this.cd.markForCheck();

    const selectedOnly = this.exportSelectedOnly;
    const { format, columnKeys, rawFormat } = selection;

    try {
      const loaded = await this.resolveExportData(rawFormat ? `raw_${format}` : format, selection.limit ?? null);
      const allData = this.exportRowMap && !rawFormat ? loaded.map(row => this.exportRowMap!(row)) : loaded;

      if (allData.length === 0) {
        this.alertDialogService.open(this.t('export_no_data_title'), this.t('export_no_data_message'), 'warning');
        return;
      }

      const rows = rawFormat
        ? this.buildRawExportRows(allData, columnKeys)
        : this.buildExportRows(allData, columnKeys);

      const baseFilename = this.tableCaption || 'export';
      // Suffix in the admin language (was the Czech '-vybrane' always, finding #50).
      const suffix = (selectedOnly ? `-${this.i18n.getValue('table-builder.export_selected_suffix')}` : '') + (rawFormat ? '-raw' : '');
      const filename = `${baseFilename}${suffix}`;

      switch (format) {
        case 'csv':  this.downloadCsv(rows, filename); break;
        case 'xlsx': await this.downloadXlsx(rows, filename); break;
        case 'json': this.downloadJson(rows, filename); break;
        case 'txt':  this.downloadTxt(rows, filename); break;
      }

    } catch (error) {
      if (!(error instanceof HttpErrorResponse)) {
        console.error('Export error:', error);
        this.alertDialogService.open(this.i18n.getValue('shared.error'), this.t('export_error_message'), 'danger');
      }
    } finally {
      this.isExporting = false;
      this.exportProgressText = '';
      this.showExportPopup = false;
      this.exportSelectedOnly = false;
      this.cd.markForCheck();
    }
  }

  /**
   * @description Maps raw records to plain header->RAW-value objects for an export compatible
   * with the import. Unlike buildExportRows():
   * - the column header is the TECHNICAL name (col.key), not the human label - it must match
   *   exactly what ImportFileParser::assertHeadersMatch() expects for the resource,
   * - values are NOT formatted (no select->label translation, no DatePipe) - the import
   *   expects the raw value in the same shape as the API returns it.
   */
  private buildRawExportRows(data: any[], selectedColumnKeys: string[] | null = null): Record<string, any>[] {
    const importableColumns = this.detailsColumns.filter(col => col.importable === true);
    const exportColumns = importableColumns.filter(
      col => selectedColumnKeys === null || selectedColumnKeys.includes(col.key)
    );

    return data.map(item => {
      const row: Record<string, any> = {};
      exportColumns.forEach(col => {
        row[col.key] = this.getRawExportValueForKey(item, col.key);
      });
      return row;
    });
  }

  /**
   * @description Returns the RAW value of the field (no formatting / label translation) -
   * supports dot paths like getExportValueForKey(). null / undefined become an empty string for
   * consistency with the other export formats, objects / arrays are serialized to a JSON string.
   */
  private getRawExportValueForKey(item: any, key: string): any {
    const keys = key.split('.');
    const value = keys.reduce((obj, k) => obj?.[k], item);
    if (value === null || value === undefined) return '';
    if (typeof value === 'object') {
      try { return JSON.stringify(value); } catch { return String(value); }
    }
    return value;
  }

  private buildExportRows(data: any[], selectedColumnKeys: string[] | null = null): Record<string, any>[] {
    const exportColumns = this.exportColumns
      .filter(col => selectedColumnKeys === null || selectedColumnKeys.includes(col.key));

    return data.map(item => {
      const row: Record<string, any> = {};
      exportColumns.forEach(col => {
        row[col.displayName || col.key] = this.getExportValueForKey(item, col);
      });
      return row;
    });
  }

  private getExportValueForKey(item: any, detailCol: { key: string; type?: string; format?: string }): any {
    const keys = detailCol.key.split('.');
    const value = keys.reduce((obj, k) => obj?.[k], item);
    if (value === null || value === undefined) return '';

    if (detailCol.type === 'author') return authorCellLabel(value, this.i18n);
    const inputDef = this.inputDefinitions.find(i => i.column_name === detailCol.key);
    if (inputDef?.type === 'checkbox') {
      return this.i18n.getValue(value === true || value === 'true' || value == 1 ? 'shared.yes' : 'shared.no');
    }
    if (inputDef?.options) {
      const option = inputDef.options.find(opt => String(opt.value) === String(value));
      if (option) return option.label;
    }

    if (detailCol.type === 'date') {
      try {
        return (new DatePipe(this.i18n.getDateLocale())).transform(value, this.tableDateFormat(detailCol.format)) ?? String(value);
      } catch {
        return String(value);
      }
    }

    if (typeof value === 'boolean' || detailCol.type === 'boolean') return this.i18n.getValue(value === true || value == 1 ? 'shared.yes' : 'shared.no');
    if (typeof value === 'object') {
      try { return JSON.stringify(this.redactSensitiveJson(value)); } catch { return String(value); }
    }
    return value;
  }

  private redactSensitiveJson(value: any): any {
    if (Array.isArray(value)) {
      return value.map(v => this.redactSensitiveJson(v));
    }
    if (value && typeof value === 'object') {
      const result: Record<string, any> = {};
      for (const [k, v] of Object.entries(value)) {
        result[k] = SENSITIVE_JSON_KEYS.has(k.toLowerCase())
          ? '••••••••'
          : this.redactSensitiveJson(v);
      }
      return result;
    }
    return value;
  }

  private getAllHeaders(rows: Record<string, any>[]): string[] {
    const headers = new Set<string>();
    rows.forEach(row => Object.keys(row).forEach(h => headers.add(h)));
    return Array.from(headers);
  }

  private triggerDownload(blob: Blob, filename: string): void {
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = filename;
    link.click();
    URL.revokeObjectURL(link.href);
  }

  private downloadCsv(rows: Record<string, any>[], filename: string): void {
    const headers = this.getAllHeaders(rows);
    let csv = headers.join(';') + '\n';
    rows.forEach(row => {
      // Formula starts neutralised (spreadsheetSafe) - the values often come from public forms.
      csv += headers.map(h => `"${spreadsheetSafe(row[h]).replace(/"/g, '""')}"`).join(';') + '\n';
    });
    this.triggerDownload(new Blob([csv], { type: 'text/csv;charset=utf-8;' }), `${filename}.csv`);
  }

  private downloadTxt(rows: Record<string, any>[], filename: string): void {
    const headers = this.getAllHeaders(rows);
    let txt = headers.join('\t') + '\n';
    rows.forEach(row => {
      txt += headers.map(h => spreadsheetSafe(row[h])).join('\t') + '\n';
    });
    this.triggerDownload(new Blob([txt], { type: 'text/plain;charset=utf-8;' }), `${filename}.txt`);
  }

  private downloadJson(rows: Record<string, any>[], filename: string): void {
    const json = JSON.stringify(rows, null, 2);
    this.triggerDownload(new Blob([json], { type: 'application/json;charset=utf-8;' }), `${filename}.json`);
  }

  private async downloadXlsx(rows: Record<string, any>[], filename: string): Promise<void> {
    const XLSX = await import('xlsx');
    const headers = this.getAllHeaders(rows);
    const worksheet = XLSX.utils.json_to_sheet(rows, { header: headers });
    const workbook = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(workbook, worksheet, 'Export');
    XLSX.writeFile(workbook, `${filename}.xlsx`);
  }

  private loadDataAsCollection(exportParam: string) {
    const params = { ...this.currentFilters, no_pagination: 'true', export: exportParam };
    if (!params.sort_by) params.sort_by = 'id';
    if (!params.sort_direction) params.sort_direction = 'desc';
    return this.dataHandler.getCollection<any>(this.apiEndpoint, params);
  }

  // ── Import (append-only) ─────────────────────────────────────────────────

  /**
   * @description Opens the import popup. Unlike the export nothing has to be precomputed - the
   * popup handles the template and the validation itself through the core/import/* endpoints
   * with resource = this.apiEndpoint. Called from outside through ViewChild (the page "Actions"
   * dropdown, action `triggerImport`). No own button in the internal toolbar.
   */
  importData(): void {
    this.showImportPopup = true;
    this.cd.markForCheck();
  }

  closeImportPopup(): void {
    this.showImportPopup = false;
    this.cd.markForCheck();
  }

  /**
   * @description After an import (also queued) only passes the event up - unlike deletion this
   * component has no local copy of the newly created records, the parent page must reload the
   * data from the API.
   */
  onImportCompleted(): void {
    this.importCompleted.emit();
  }

  get colspanValue(): number {
    const checkboxColumn = this.canBulkSelect ? 1 : 0;
    return checkboxColumn + this.columnDefinitions.length + (this.buttons?.filter(b => b.isActive && this.isButtonColumnVisible(b)).length || 0);
  }
}
