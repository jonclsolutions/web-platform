/**
 * @file tickets.component.ts
 * @path src/app/apps/helpdesk/admin/tickets/tickets.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page Hlášení of the Helpdesk (/admin/helpdesk/tickets, permission
 *   `helpdesk-tickets-view`): the reports of the clients in the views open (default) / resolved / all.
 *   A row opens the detail. The envelope in the header switches the own e-mails about new reports and
 *   answers of the clients (GET / PUT helpdesk/my-mail) - off by default, only for the own account.
 * @dependencies BaseDataComponent (list, filters, paging, export), tickets.config.ts,
 *   AlertDialogService, Router.
 */

import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { RowButtonBuilderComponent } from '../../../../admin/components/builders/row-button-builder/row-button-builder.component';
import { RowButton, RowButtonItems } from '../../../../admin/components/builders/row-button-builder/row-button';
import { activeFilterCount } from '../../../../admin/components/builders/filter-form-builder/filter-conditions';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { HelpdeskTicket } from '../helpdesk.models';
import * as Config from './tickets.config';

/** Endpoint of the own e-mails. */
export const MY_MAIL_URL = 'helpdesk/my-mail';

/** The own choice of the e-mails and whether they come to the account now. */
export interface MyHelpdeskMail {
  email: boolean;
  delivered: boolean;
}

@Component({
  selector: 'app-helpdesk-tickets',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, ActionMenuBuilderComponent, RowButtonBuilderComponent, PageHeaderComponent],
  templateUrl: './tickets.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css', './tickets.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class TicketsComponent extends BaseDataComponent<any> implements OnInit {
  private readonly alert = inject(AlertDialogService);
  private readonly viewButtons = new RowButtonItems();
  protected override translationSection = 'helpdesk-tickets';
  protected override readonly linkPresets: string[] = ['open', 'resolved'];

  override apiEndpoint = 'helpdesk/tickets';

  /** Caption of the table (export file name). */
  tableCaption = '';

  columns: Core.ColumnDefinition[] = [];

  /** The own e-mails (null until loaded). */
  readonly myMail = signal<MyHelpdeskMail | null>(null);
  readonly savingMail = signal(false);

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private readonly router: Core.Router,
  ) {
    super(dataHandler, cd, genericTableService);
    this.filters = { preset: 'open', sort_by: 'created_at', sort_direction: 'desc' };
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.buttons = Config.createTicketButtons(this.i18n);
      this.columns = Config.createTicketColumns(this.i18n);
      this.detailsColumns = Config.createTicketDetailsColumns(this.i18n) as any;
      this.filterColumns = Config.createTicketFilterColumns(this.i18n);
      this.cd.markForCheck();
    });
  }

  /**
   * @description Text of the page section.
   * @param key Key in `helpdesk-tickets`.
   */
  public override t(key: string): string {
    return this.i18n.getValue(`helpdesk-tickets.${key}`);
  }

  /**
   * @description Display values of a list row.
   * @param row Report of the API.
   */
  protected override mapListRow(row: any): any {
    return Config.withTicketLabels(row as HelpdeskTicket, this.i18n);
  }

  /** Rows of the export with the display values. */
  readonly exportRow = (row: any): any => this.mapListRow(row);

  /** The active view (the preset of the filters, none = all). */
  get view(): Config.TicketView {
    const preset = this.filters?.['preset'];
    return preset === 'open' || preset === 'resolved' ? preset : 'all';
  }

  /** The tabs of the views. */
  get viewTabs(): RowButton[] {
    return this.viewButtons.update(Config.TICKET_VIEWS.map(view => ({ value: view, label: this.t(`view_${view}`) } as RowButton)));
  }

  /**
   * @description Switches the view; the other filters stay.
   * @param value The view.
   */
  selectView(value: string): void {
    const { preset: _preset, ...rest } = this.filters;
    this.filters = { ...rest, ...(value === 'all' ? {} : { preset: value }) };
    this.currentPage = 1;
    this.refreshData();
  }

  /** @description "Vymazat" keeps the view. */
  override clearFilters(): void {
    this.filters = { sort_by: 'created_at', sort_direction: 'desc', ...(this.view === 'all' ? {} : { preset: this.view }) };
    this.currentPage = 1;
    this.refreshData();
  }

  /** Number of the active filters - without the view (the tabs show it). */
  override get activeFilterCount(): number {
    const { preset: _view, ...filters } = this.filters;
    return activeFilterCount(filters);
  }

  /** The tabs show the view - no bar of the link preset above the table. */
  override get linkFilterLabel(): string | null {
    return null;
  }

  /** Toolbar with the label of the filter switch by its state. */
  get toolbarButtons(): Core.Button[] {
    return Config.createTicketToolbarButtons(this.i18n).map(button => button.action === 'toggleFilters'
      ? { ...button, label: this.isFilterVisible ? this.t('toolbar_hide_filters') : this.t('toolbar_filters'), isActive: this.isFilterVisible }
      : button);
  }

  /**
   * @description Runs an action of the toolbar.
   * @param action `action` of the button.
   */
  override handleToolbarAction(action: string): void {
    if (action === 'toggleFilters') this.toggleFilters();
    if (action === 'exportActiveTable') this.exportActiveTable();
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
    this.dataHandler.getQuietly<MyHelpdeskMail>(MY_MAIL_URL).subscribe({ next: mail => this.myMail.set(mail), error: () => undefined });
  }

  override refreshData(): void {
    this.forceFullRefresh(this.filters);
  }

  /**
   * @description Opens the detail of a report.
   * @param item Row of the table.
   */
  openRow(item: HelpdeskTicket): void {
    if (item?.id) this.router.navigate(['/admin/helpdesk/tickets', item.id]);
  }

  /** @description Turns the own e-mails over and says what they do now; a failure keeps the state. */
  flipMail(): void {
    const previous = this.myMail();
    if (!previous || this.savingMail()) return;
    const email = !previous.email;
    this.savingMail.set(true);
    this.dataHandler.putQuietly<MyHelpdeskMail>(MY_MAIL_URL, { email }).subscribe({
      next: mail => {
        this.savingMail.set(false);
        this.myMail.set(mail);
        this.alert.open(this.t('my_mail_label'), this.t(!email ? 'my_mail_off_text' : mail.delivered ? 'my_mail_on_text' : 'my_mail_not_delivered'), mail.delivered ? 'success' : 'info');
      },
      error: err => {
        this.savingMail.set(false);
        this.dataHandler.reportError(err);
      },
    });
  }
}
