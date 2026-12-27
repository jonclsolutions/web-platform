/**
 * @file withdrawals.component.ts
 * @path src/app/apps/shop/admin/withdrawals/withdrawals.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Withdrawals from the contract sent by consumers on the storefront: the list (newest
 *   first), the detail with the last day of the refund and settling them with an internal note.
 * @note `?preset=open` (link of the calendar) shows the ones to settle, `?preset=due` (notification) those whose period for the refund ends.
 * @dependencies BaseDataComponent (list, filters, record popup), withdrawals.config.ts,
 *   API shop/withdrawals (permissions shop-orders-view / -update)
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import * as Config from './withdrawals.config';

/** A withdrawal as the API returns it (ShopWithdrawalResource). */
export interface Withdrawal {
  id: number;
  order_id: number | null;
  order_number: string;
  matched: boolean;
  name: string;
  email: string;
  /** Goods it concerns, null = the whole order. */
  scope: string | null;
  status: string;
  status_label?: string;
  note: string | null;
  refund_by: string;
  resolved_at: string | null;
  /** Number of the order it belongs to, null = none; `order_number` is what the buyer wrote. */
  linked_order?: string | null;
  /** Orders a withdrawal without one may be about (only the detail). */
  suggested_orders?: { order_number: string; name: string; created_at: string }[];
  suggested?: string;
  created_at: string;
}

/**
 * @description Page `/admin/shop/withdrawals`.
 * @usage Lazy route of the e-shop administration.
 */
@Component({
  selector: 'app-shop-withdrawals',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, ActionMenuBuilderComponent, PageHeaderComponent],
  templateUrl: './withdrawals.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class WithdrawalsComponent extends BaseDataComponent<any> implements Core.OnInit {
  protected override translationSection = 'shop-withdrawals';
  protected override readonly linkPresets = ['open', 'due'];
  override apiEndpoint = 'shop/withdrawals';
  override filters: Core.FilterParams = { sort_by: 'created_at', sort_direction: 'desc' };

  tableCaption = '';
  private readonly confirmDialog = inject(ConfirmDialogService);
  columns: Core.ColumnDefinition[] = [];
  /** Actions of the page (labels follow the language and the open filters). */
  toolbarButtons: Core.Button[] = [];
  /** Exported rows have the readable values of the table. */
  readonly exportRowMap = (row: Withdrawal) => this.mapListRow(row);

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router
  ) {
    super(dataHandler, cd, genericTableService);
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.buttons = Config.createWithdrawalButtons(this.i18n);
      this.columns = Config.createWithdrawalColumns(this.i18n);
      this.formFields = Config.createWithdrawalFormFields(this.i18n);
      this.filterColumns = Config.createWithdrawalFilterColumns(this.i18n);
      this.detailsColumns = Config.createWithdrawalDetailsColumns(this.i18n);
      this.toolbarButtons = Config.createWithdrawalToolbarButtons(this.i18n);
      this.cd.markForCheck();
    });
  }

  /** @description Text of the section of the page. */
  public override t(key: string): string {
    return this.i18n.getValue(`shop-withdrawals.${key}`);
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
    // Clickable rows: the record popup, also `?record=ID` of a link or a reload.
    this.watchRecordParam();
  }

  /** @description Runs an action of the page menu. */
  override handleToolbarAction(action: string): void {
    if (action === 'toggleFilters') this.toggleFilters();
    else if (action === 'exportActiveTable') this.exportActiveTable();
  }

  override refreshData(): void { this.forceFullRefresh(this.filters); }

  /** @description Rows get the translated state and "the whole order" for an empty scope. */
  protected override mapListRow(row: Withdrawal): Withdrawal {
    return { ...row, status_label: this.t(`status_${row.status}`), scope: row.scope ?? this.t('scope_whole') };
  }

  /** @description Heading of the opened withdrawal: the order the buyer wrote. */
  recordName(item: Withdrawal | null): string {
    return item ? this.t('record_heading').replace('{number}', item.order_number) : '';
  }

  /** @description The detail tells which orders a withdrawal without one may be about. */
  override getItemDetails(id: number | undefined): Core.Observable<any> {
    return super.getItemDetails(id).pipe(Core.map((row: Withdrawal) => ({
      ...row, suggested: (row.suggested_orders ?? []).map(order => order.name ? `${order.order_number} (${order.name})` : order.order_number).join('; '),
    })));
  }

  /**
   * @description Saves the state, the order and the note. The form stays open until the API agrees; a withdrawal settled without returned money is
   *   confirmed first.
   * @param form Values of the form.
   * @param moneyConfirmed The shop says that no money is to be returned.
   */
  override handleFormSubmitted(form: Partial<Withdrawal>, moneyConfirmed = false): void {
    if (!form.id) return;
    this.dataHandler.putQuietly<Withdrawal>(`${this.apiEndpoint}/${form.id}`, { status: form.status, note: form.note || null, ...this.changedOrder(form), ...(moneyConfirmed ? { money_confirmed: true } : {}) })
      .pipe(this.closesFormWhenSaved()).subscribe({
        next: () => {
          this.alertDialogService.open(this.i18n.getValue('shared.success'), this.t('crud_updated_message'), 'success');
          this.refreshData();
        },
        error: error => {
          if (error?.error?.error_code === 'SHOP_WITHDRAWAL_MONEY') void this.confirmMoney(form);
          else this.dataHandler.reportError(error);
        }
      });
  }

  /** @description The order the admin assigned; nothing when it stays - an order in the trash keeps its withdrawal. */
  private changedOrder(form: Partial<Withdrawal>): { linked_order?: string | null } {
    const number = form.linked_order?.trim() || null;
    return number === (this.selectedItemForEdit?.linked_order ?? null) ? {} : { linked_order: number };
  }

  /** @description Asks whether the withdrawal is settled although nothing was returned, and saves it so. */
  private async confirmMoney(form: Partial<Withdrawal>): Promise<void> {
    if (await this.confirmDialog.open(this.t('money_title'), this.t('money_message'), { confirm: this.t('money_confirm') })) this.handleFormSubmitted(form, true);
  }
}
