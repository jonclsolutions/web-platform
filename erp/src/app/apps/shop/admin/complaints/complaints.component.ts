/**
 * @file complaints.component.ts
 * @path src/app/apps/shop/admin/complaints/complaints.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Complaints about the goods: the list with the time left, entering, the detail with the settlement.
 * @note `?preset=due` (link of the notification) shows the ones whose period ends, `?preset=open` (calendar) all to settle.
 * @dependencies BaseDataComponent, complaints.config.ts, ComplaintFormModalComponent, ComplaintModalComponent, API shop/complaints
 *   (permissions shop-orders-view / -update)
 */

import { ChangeDetectionStrategy, Component, DestroyRef, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { dayText } from '../purchase-orders/purchase-orders.models';
import { ComplaintFormModalComponent } from './complaint-form-modal/complaint-form-modal.component';
import { ComplaintClosing, ComplaintModalComponent } from './complaint-modal/complaint-modal.component';
import { Complaint, complaintState } from './complaints.models';
import * as Config from './complaints.config';

/**
 * @description Page `/admin/shop/complaints`.
 * @usage Lazy route of the e-shop administration.
 */
@Component({
  selector: 'app-shop-complaints',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, PageHeaderComponent, ComplaintFormModalComponent, ComplaintModalComponent],
  templateUrl: './complaints.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class ComplaintsComponent extends BaseDataComponent<any> implements Core.OnInit {
  protected override translationSection = 'shop-complaints';
  protected override readonly linkPresets = ['open', 'due'];
  override apiEndpoint = 'shop/complaints';
  override filters: Core.FilterParams = { sort_by: 'id', sort_direction: 'desc' };

  tableCaption = '';
  columns: Core.ColumnDefinition[] = [];
  toolbarButtons: Core.Button[] = [];
  /** Exported rows have the readable values of the table. */
  readonly exportRowMap = (row: Complaint) => this.mapListRow(row);
  /** The opened complaint. */
  opened: Complaint | null = null;
  /** The window of a new complaint is open. */
  creating = false;
  /** The opened complaint is being changed. */
  editing = false;
  private readonly destroy = inject(DestroyRef);

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router
  ) {
    super(dataHandler, cd, genericTableService);
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.columns = Config.createComplaintColumns(this.i18n);
      this.filterColumns = Config.createComplaintFilterColumns(this.i18n);
      this.detailsColumns = Config.createComplaintDetailsColumns(this.i18n);
      this.toolbarButtons = Config.createComplaintToolbarButtons(this.i18n, this.canUpdate);
      this.cd.markForCheck();
    });
  }

  /** @description Whether the admin may enter and settle complaints. */
  get canUpdate(): boolean {
    return this.permissionService.hasPermission('shop-orders-update');
  }

  /** @description Text of the section of the page. */
  public override t(key: string): string {
    return this.i18n.getValue(`shop-complaints.${key}`);
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
  }

  /** @description Runs an action of the page menu. */
  override handleToolbarAction(action: string): void {
    if (action === 'toggleFilters') this.toggleFilters();
    else if (action === 'exportActiveTable') this.exportActiveTable();
    else if (action === 'handleCreateFormOpened' && this.canUpdate) { this.creating = true; this.cd.markForCheck(); }
  }

  override refreshData(): void { this.forceFullRefresh(this.filters); }

  /** @description Rows get the state with the urgency and the days in the language of the admin. */
  protected override mapListRow(row: Complaint): Complaint {
    const state = complaintState(row);
    return {
      ...row, state, state_label: this.t(`state_${state}`), received_label: dayText(this.i18n, row.received_on), due_label: dayText(this.i18n, row.due_on),
      demand_label: this.t(`demand_${row.demand}`), resolution_label: row.resolution ? this.t(`demand_${row.resolution}`) : '',
    } as Complaint;
  }

  /** @description Loads a complaint and opens its window. */
  openComplaint(complaint: Pick<Complaint, 'id'>): void {
    this.dataHandler.get<Complaint>(`shop/complaints/${complaint.id}`).pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: full => { this.opened = full; this.cd.markForCheck(); },
      // The message is shown by the data handler.
      error: () => undefined,
    });
  }

  /** @description Closes the window of a complaint, or changes it to its form. */
  closeComplaint(closing: ComplaintClosing): void {
    if (closing.edit) this.editing = true;
    else this.opened = null;
    if (closing.changed) this.refreshData();
    this.cd.markForCheck();
  }

  /** @description Closes the form; a saved complaint is shown (its confirmation can be printed). */
  formClosed(saved: Complaint | null): void {
    const back = this.editing ? this.opened : null;
    this.creating = false;
    this.editing = false;
    this.opened = null;
    if (saved || back) this.openComplaint((saved ?? back)!);
    if (saved) this.refreshData();
    this.cd.markForCheck();
  }
}
