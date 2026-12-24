/**
 * @file withdrawals.component.ts
 * @path src/app/apps/shop/admin/withdrawals/withdrawals.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Withdrawals from the contract sent by consumers on the storefront: the list (newest
 *   first), the detail with the last day of the refund and settling them with an internal note.
 * @note `?preset=open` (link of the calendar) shows the ones to settle.
 * @dependencies BaseDataComponent (list, filters, record popup), withdrawals.config.ts,
 *   API shop/withdrawals (permissions shop-orders-view / -update)
 */

import { ChangeDetectionStrategy, Component } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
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
  protected override readonly linkPresets = ['open'];
  override apiEndpoint = 'shop/withdrawals';
  override filters: Core.FilterParams = { sort_by: 'created_at', sort_direction: 'desc' };

  tableCaption = '';
  columns: Core.ColumnDefinition[] = [];
  /** Actions of the page (labels follow the language and the open filters). */
  toolbarButtons: Core.Button[] = [];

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

  /**
   * @description Saves the state and the note of a withdrawal - nothing else of the row is sent.
   * @param form Values of the form (with the id).
   */
  override handleFormSubmitted(form: Partial<Withdrawal>): void {
    if (!form.id) return;
    this.updateData(form.id, { status: form.status, note: form.note || null })
      .pipe(Core.finalize(() => { this.showCreateForm = false; this.cd.markForCheck(); }))
      .subscribe({
        next: () => {
          this.alertDialogService.open(this.i18n.getValue('shared.success'), this.t('crud_updated_message'), 'success');
          this.refreshData();
        }
      });
  }
}
