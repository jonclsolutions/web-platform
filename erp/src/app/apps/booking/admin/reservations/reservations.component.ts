/**
 * @file reservations.component.ts
 * @path src/app/apps/booking/admin/reservations/reservations.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page Reservations (/admin/booking/reservations, permission
 *   `booking-reservations-view`): the reservations of all events in the views Upcoming (default,
 *   from the nearest), Today, All and Cancelled, with filters and export. A row opens the record
 *   (edit form of the contact, the notes and the attendance, or the detail); with
 *   `booking-reservations-manage` also a new reservation, cancelling one reservation and
 *   cancelling a whole day of an event. The envelope in the header switches the own e-mails of
 *   new reservations (off by default); a reservation made or changed anywhere reloads the shown
 *   list quietly (instant updates `booking.reservations.changed`, a burst once).
 * @dependencies
 * - BaseDataComponent: list, filters, paging, record popup (`?record=ID`), export.
 * - reservations.config.ts: views, columns, filters, form, buttons, display values.
 * - ReservationDialogComponent / CancelDialogComponent: the popups of a new reservation and of
 *   cancelling.
 * - MyBookingMailService: the envelope (own e-mails of new reservations).
 * - AdminRealtimeService: instant updates of the list.
 * @note The view is the list preset of the API (`preset=upcoming|today|unresolved|cancelled`, none = all) - a
 *   link may open it (`?preset=today`, e.g. from the calendar); the tabs show it, so the bar of
 *   the link preset is not shown. `?event_id=` (the link "Rezervace této události" of an event)
 *   filters the list by the event and leaves the address.
 */

import { ChangeDetectionStrategy, Component, OnInit, inject } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { debounceTime, filter, merge } from 'rxjs';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { RowButtonBuilderComponent } from '../../../../admin/components/builders/row-button-builder/row-button-builder.component';
import { RowButton } from '../../../../admin/components/builders/row-button-builder/row-button';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { activeFilterCount } from '../../../../admin/components/builders/filter-form-builder/filter-conditions';
import { ReservationDialogComponent } from '../reservation-dialog/reservation-dialog.component';
import { CancelDialogComponent } from '../cancel-dialog/cancel-dialog.component';
import { IconComponent } from '../../../../shared/components/icon/icon.component';
import { AdminRealtimeService } from '../../../../core/realtime/admin-realtime.service';
import { MyBookingMailService } from './my-booking-mail.service';
import { BookingEvent, BookingReservation, isCancelled } from '../booking.models';
import * as Config from './reservations.config';

/** @description Signal of the reservations (BookingSignals). */
export const RESERVATIONS_SIGNAL = 'booking.reservations.changed';
/** @description A burst of signals reloads the list once (ms). */
export const RESERVATIONS_SIGNAL_DEBOUNCE_MS = 1500;

@Component({
  selector: 'app-booking-reservations',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, ActionMenuBuilderComponent, RowButtonBuilderComponent, PageHeaderComponent, ReservationDialogComponent, CancelDialogComponent, IconComponent],
  providers: [MyBookingMailService],
  templateUrl: './reservations.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css', './reservations.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ReservationsComponent extends BaseDataComponent<any> implements OnInit {
  protected override translationSection = 'booking-reservations';

  override apiEndpoint = 'booking/reservations';

  /** The views come as list presets (a link may open one). */
  protected override readonly linkPresets: string[] = ['upcoming', 'today', 'unresolved', 'cancelled'];

  tableCaption = '';
  columns: Core.ColumnDefinition[] = [];
  /** Tabs of the views. */
  viewTabs: RowButton[] = [];

  /** Events for the choice of the filter and of the popups (not archived first). */
  events: BookingEvent[] = [];

  /** Popup of a new reservation. */
  showCreateDialog = false;
  /** Popup of cancelling: one reservation, or a whole day (`cancelDay`). */
  cancelTarget: BookingReservation | null = null;
  cancelDay = false;

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private readonly router: Core.Router,
  ) {
    super(dataHandler, cd, genericTableService);
    // The default view: the coming reservations from the nearest one.
    this.filters = { preset: 'upcoming', sort_by: 'starts_at', sort_direction: 'asc' };
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.buttons = Config.createReservationButtons(this.i18n);
      this.formFields = Config.createReservationFormFields(this.i18n);
      this.columns = Config.createReservationColumns(this.i18n, this.events);
      this.detailsColumns = Config.createReservationDetailsColumns(this.i18n) as any;
      this.filterColumns = Config.createReservationFilterColumns(this.i18n, this.events);
      // "K uzavření" explains itself in its tooltip (what it lists and what to do)
      this.viewTabs = Config.RESERVATION_VIEWS.map(value => ({
        value, label: this.t(`view_${value}`), ...(value === 'unresolved' ? { title: this.t('view_unresolved_hint') } : {}),
      }));
      this.cd.markForCheck();
    });
  }

  /**
   * @description Text of the page section.
   * @param key Key in `booking-reservations`.
   */
  public override t(key: string): string {
    return this.i18n.getValue(`booking-reservations.${key}`);
  }

  /** The user may create, edit and cancel reservations. */
  get canManage(): boolean {
    return this.permissionService.hasPermission(Config.MANAGE_PERMISSION);
  }

  /** The active view (the preset of the filters, none = all). */
  get view(): Config.ReservationView {
    const preset = String(this.filters?.['preset'] ?? '');
    return (Config.RESERVATION_VIEWS as readonly string[]).includes(preset) ? preset as Config.ReservationView : 'all';
  }

  /**
   * @description A view of a link (`?preset=cancelled`) comes with its own order (cancelled and all
   *   from the newest, the coming ones from the nearest).
   */
  protected override applyLinkPreset(): void {
    super.applyLinkPreset();
    const eventId = Number(this.linkRoute.snapshot?.queryParamMap?.get(ReservationsComponent.EVENT_PARAM));
    const byEvent = Number.isInteger(eventId) && eventId > 0;
    this.filters = { ...this.filters, ...(byEvent ? { event_id: eventId } : {}), sort_by: 'starts_at', sort_direction: Config.VIEW_SORT[this.view] };
    if (byEvent) {
      this.router.navigate([], { relativeTo: this.linkRoute, queryParams: { [ReservationsComponent.EVENT_PARAM]: null }, queryParamsHandling: 'merge', replaceUrl: true });
    }
  }

  /** Query parameter of the link of an event (its reservations). */
  static readonly EVENT_PARAM = 'event_id';

  private readonly linkRoute = inject(ActivatedRoute);
  /** Instant updates of the session. */
  private readonly realtime = inject(AdminRealtimeService);
  /** The own e-mails of new reservations (the envelope of the header). */
  readonly myMail = inject(MyBookingMailService);

  /**
   * @description Number of the filters of the filter button - without the view (the tabs show it;
   *   the default view Upcoming is not "1 filter").
   */
  override get activeFilterCount(): number {
    const { preset: _view, ...filters } = this.filters;
    return activeFilterCount(filters);
  }

  /** The tabs show the view - no bar of the link preset above the table. */
  override get linkFilterLabel(): string | null {
    return null;
  }

  /**
   * @description Display values of a list row.
   * @param row Reservation of the API.
   */
  protected override mapListRow(row: any): any {
    return Config.withReservationLabels(row, this.i18n);
  }

  /**
   * @description The record popup with the display values (a link / reload loads the raw record).
   * @param record Loaded record.
   */
  protected override openRecordView(record: any): void | Promise<unknown> {
    return super.openRecordView(Config.withReservationLabels(record, this.i18n));
  }

  /**
   * @description Detail of a reservation (no edit) with the display values.
   * @param item Table row; rows without id are ignored.
   */
  override handleViewDetails(item: any): void {
    if (!item?.id) return;
    this.getItemDetails(item.id).subscribe({
      next: details => {
        this.selectedItemForDetails = details ? Config.withReservationLabels(details as BookingReservation, this.i18n) : details;
        this.showDetails = true;
        this.cd.markForCheck();
      },
      error: () => { /* shown by the data handler */ },
    });
  }

  /**
   * @description Heading of the record popup: "Rezervace – name".
   * @param record The open record.
   */
  recordHeading(record: any): string {
    return record?.id ? this.t('record_heading').replace('{name}', record.name ?? '') : '';
  }

  /**
   * @description Switches the view: its preset and order; the other filters stay.
   * @param value The view.
   */
  selectView(value: string): void {
    const view = value as Config.ReservationView;
    const { preset: _preset, sort_by: _by, sort_direction: _direction, ...rest } = this.filters;
    this.filters = { ...rest, sort_by: 'starts_at', sort_direction: Config.VIEW_SORT[view] ?? 'desc', ...(view === 'all' ? {} : { preset: view }) };
    this.currentPage = 1;
    this.refreshData();
  }

  /** Rows of the export with the display values (the export loads the raw rows of the API - B3). */
  readonly exportRow = (row: any): any => this.mapListRow(row);

  /** Toolbar by the permission and the state of the filters. */
  get toolbarButtons(): Core.Button[] {
    return Config.createReservationToolbarButtons(this.i18n, this.canManage).map(button => button.action === 'toggleFilters'
      ? { ...button, label: this.isFilterVisible ? this.t('toolbar_hide_filters') : this.t('toolbar_filters'), isActive: this.isFilterVisible }
      : button);
  }

  /**
   * @description Runs an action of the toolbar.
   * @param action `action` of the button.
   */
  override handleToolbarAction(action: string): void {
    const actions: Record<string, () => void> = {
      create: () => { this.showCreateDialog = true; },
      cancelDay: () => { this.cancelTarget = null; this.cancelDay = true; },
      toggleFilters: () => this.toggleFilters(),
      exportActiveTable: () => this.exportActiveTable(),
    };
    actions[action]?.();
    this.cd.markForCheck();
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
    this.watchRecordParam();
    this.loadEvents();
    this.myMail.load();
    // a reservation made, changed or cancelled anywhere (a visitor, another admin, the retention)
    // or a reconnection: the shown list loads again quietly, a burst once
    merge(this.realtime.on(RESERVATIONS_SIGNAL), this.realtime.resync$.pipe(filter(reason => reason === 'reconnect'))).pipe(
      debounceTime(RESERVATIONS_SIGNAL_DEBOUNCE_MS),
      Core.takeUntil(this.destroy$),
    ).subscribe(() => {
      this.dropEventsCache();
      this.refreshShownQuietly();
    });
  }

  override refreshData(): void {
    this.forceFullRefresh(this.filters);
  }

  /**
   * @description A reservation was created, cancelled or changed: the cached pages of the events
   *   list are stale (the column Nadcházející) - its next opening loads fresh rows.
   */
  private dropEventsCache(): void {
    this.genericTableService.invalidateEndpoint('booking/events');
  }

  /** @description Loads the events (the filter and the popups); the archived ones go last. */
  loadEvents(): void {
    this.dataHandler.getCollection<BookingEvent>('booking/events', { no_pagination: 1, sort_by: 'name', sort_direction: 'asc' }).subscribe({
      next: events => {
        const list = events ?? [];
        this.events = [...list.filter(e => e.status !== 'archived'), ...list.filter(e => e.status === 'archived')];
        this.filterColumns = Config.createReservationFilterColumns(this.i18n, this.events);
        this.columns = Config.createReservationColumns(this.i18n, this.events);
        this.cd.markForCheck();
      },
      error: () => { /* shown by the data handler; the choices stay empty */ },
    });
  }

  /** Events that take new reservations (not archived). */
  get bookableEvents(): BookingEvent[] {
    return this.events.filter(event => event.status !== 'archived');
  }

  /** Event of the filter of the list (preselected in the popups), null = none. */
  get filteredEventId(): number | null {
    const id = Number(this.filters?.['event_id']);
    return Number.isInteger(id) && id > 0 ? id : null;
  }

  /**
   * @description The cancel button of a row / the record popup: the popup of cancelling.
   * @param item Row of the table.
   */
  openCancel(item: any): void {
    if (!item?.id || isCancelled(item)) return;
    this.cancelDay = false;
    this.cancelTarget = item as BookingReservation;
    this.cd.markForCheck();
  }

  /**
   * @description The popup of a new reservation closed.
   * @param created A reservation was created.
   */
  onCreateClosed(created: boolean): void {
    this.showCreateDialog = false;
    if (created) {
      this.alertDialogService.open(this.i18n.getValue('shared.success'), this.t('created_message'), 'success');
      this.dropEventsCache();
      this.refreshData();
    }
    this.cd.markForCheck();
  }

  /**
   * @description The popup of cancelling closed: after a cancellation the record popup closes and
   *   the list reloads.
   * @param changed Something was cancelled.
   */
  onCancelClosed(changed: boolean): void {
    this.cancelTarget = null;
    this.cancelDay = false;
    if (changed) {
      if (this.recordItem) this.closeRecordView();
      this.dropEventsCache();
      this.refreshData();
    }
    this.cd.markForCheck();
  }

  /**
   * @description Saves the edit form (contact, notes, attendance) - only the editable fields.
   * @param formData Values of the form.
   */
  override handleFormSubmitted(formData: any): void {
    const body = {
      name: formData.name, email: formData.email, phone: formData.phone || null, note: formData.note || null,
      admin_note: formData.admin_note || null, status: formData.status,
    };
    this.updateData(formData.id, body as any).pipe(
      Core.finalize(() => {
        this.showCreateForm = false;
        this.cd.markForCheck();
      })
    ).subscribe({
      next: () => {
        this.alertDialogService.open(this.i18n.getValue('shared.success'), this.t('updated_message'), 'success');
        this.dropEventsCache();
        this.refreshData();
      },
      error: () => { /* shown by the data handler */ },
    });
  }
}
