/**
 * @file warehouses.component.ts
 * @path src/app/apps/shop/admin/warehouses/warehouses.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Warehouses and stores: where goods lie and where customers pick orders up. The main one cannot be deleted; a place with goods is emptied first (Stock → Move goods).
 * @dependencies BaseDataComponent, warehouses.config, ShopWarehousesService (choices of the forms), API shop/warehouses, permissions shop-stock-view, shop-warehouses-update
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { ShopWarehousesService } from '../shared/shop-warehouses.service';
import * as Config from './warehouses.config';

/**
 * @description Page `/admin/shop/warehouses`.
 * @usage Lazy route of the e-shop administration.
 */
@Component({
  selector: 'app-shop-warehouses',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, ActionMenuBuilderComponent, PageHeaderComponent],
  templateUrl: './warehouses.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class WarehousesComponent extends BaseDataComponent<any> implements Core.OnInit {
  protected override translationSection: string = Config.SECTION;
  override apiEndpoint = 'shop/warehouses';
  override filters: Core.FilterParams = { sort_by: 'sort_order', sort_direction: 'asc' };

  tableCaption = '';
  columns: Core.ColumnDefinition[] = [];
  trashColumns: Core.ColumnDefinition[] = [];
  /** Fields of the open form (a warehouse has no opening hours, phone and pickup). */
  shownFields: Core.InputDefinition[] = [];
  /** Accounts of the e-shop as options. */
  private accounts: { value: string; label: string }[] = [];
  private readonly warehouses = inject(ShopWarehousesService);

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router
  ) {
    super(dataHandler, cd, genericTableService);
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.buttons = Config.createWarehouseButtons(this.i18n);
      this.formFields = Config.createWarehouseFormFields(this.i18n);
      this.offerAccounts();
      this.showStoreFields(false);
      this.columns = Config.createWarehouseColumns(this.i18n);
      this.trashColumns = Config.createWarehouseTrashColumns(this.i18n);
      this.detailsColumns = Config.createWarehouseDetailsColumns(this.i18n);
      this.cd.markForCheck();
    });
  }

  /** @description Text of the page. */
  public override t(key: string): string {
    return this.i18n.getValue(`${Config.SECTION}.${key}`);
  }

  /** @description Toolbar by permission and view (active / trash). */
  get toolbarButtons(): Core.Button[] {
    return Config.createWarehouseToolbarButtons(this.i18n).map(button => {
      const allowed = !button.permission || this.permissionService.hasPermission(button.permission);
      return button.action === 'toggleTable'
        ? { ...button, showIf: allowed, label: this.t(this.showTrashTable ? 'toolbar_show_active' : 'toolbar_show_trash'), isActive: this.showTrashTable }
        : { ...button, showIf: allowed && !this.showTrashTable };
    });
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
    // Clickable rows: the record popup, also `?record=ID` of a link or a reload.
    this.watchRecordParam();
    if (this.permissionService.hasPermission('shop-warehouses-update')) this.loadAccounts();
  }

  /** @description Accounts that can be limited to a place. */
  private loadAccounts(): void {
    this.dataHandler.getInBackground<{ id: number; name: string }[]>('shop/warehouses/users').pipe(Core.takeUntil(this.destroy$)).subscribe({
      next: users => {
        this.accounts = (users ?? []).map(user => ({ value: String(user.id), label: user.name }));
        this.offerAccounts();
        this.cd.markForCheck();
      },
      error: error => console.error('Error loading the accounts:', error)
    });
  }

  /** @description Puts the loaded accounts into the form. */
  private offerAccounts(): void {
    const field = this.formFields.find(item => item.column_name === 'user_ids');
    if (field) field.options = this.accounts;
  }

  /** @description Readable kind of the place; the main one says so. */
  protected override mapListRow(row: any): any {
    const type = this.t(`type_${row.type}`);
    return { ...row, type_label: row.is_main ? `${type} (${this.t('main')})` : type };
  }

  /** @description A new place: a warehouse until said otherwise. */
  override handleCreateFormOpened(): void {
    this.showStoreFields(false);
    super.handleCreateFormOpened();
  }

  /** @description Opened record with or without the fields of a store. */
  override handleEditFormOpened(item: any): void {
    this.showStoreFields(item?.type === 'store');
    super.handleEditFormOpened(item);
  }

  /** @description The kind decides which fields the form has. */
  onFieldChanged(change: { columnName: string; value: any }): void {
    if (change.columnName === 'type') this.showStoreFields(change.value === 'store');
  }

  /** @description A warehouse without the hidden fields of a store never offers the pickup. */
  override handleFormSubmitted(data: any): void {
    super.handleFormSubmitted(data.type === 'store' ? data : { ...data, pickup: '0', opening_hours: null, phone: null });
  }

  /** @description Reloads the list and the choices of the other forms. */
  override refreshData(): void {
    this.warehouses.reload();
    this.forceFullRefresh(this.filters);
  }

  /** @description Fields of the form with / without the ones of a store. */
  private showStoreFields(shown: boolean): void {
    this.shownFields = this.formFields.filter(field => shown || !Config.STORE_FIELDS.includes(field.column_name));
    this.cd.markForCheck();
  }
}
