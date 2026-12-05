/**
 * @file events.component.ts
 * @path src/app/apps/booking/admin/events/events.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page Reservation events (/admin/booking/events, permission `booking-events-manage`):
 *   the list of the events with their state, visibility, mode, capacity and upcoming reservations.
 *   A row (or its button) opens the settings of the event on a page of its own; "Nová událost"
 *   asks only the name and the mode and opens the settings of the new event at once. An event or
 *   a reservation changed anywhere reloads the shown list quietly (instant updates, a burst once
 *   - the column of the upcoming reservations follows).
 * @dependencies
 * - BaseDataComponent: list, filters, paging, export.
 * - events.config.ts: columns, filters, form, buttons, display values.
 * - Router: the settings of an event (/admin/booking/events/:id).
 * - AdminRealtimeService: booking.events.changed / booking.reservations.changed.
 */

import { ChangeDetectionStrategy, Component, OnInit, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { debounceTime, filter, merge } from 'rxjs';
import { AdminRealtimeService } from '../../../../core/realtime/admin-realtime.service';
import * as Core from '../../../../shared/imports/core-providers';
import { SHARED_UI_BUILDERS } from '../../../../shared/imports/shared-ui-builders';
import { BaseDataComponent } from '../../../../admin/components/base-data/base-data.component';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import * as Config from './events.config';
import { BookingEvent } from '../booking.models';

/** @description A burst of signals reloads the list once (ms). */
export const EVENTS_SIGNAL_DEBOUNCE_MS = 1500;

@Component({
  selector: 'app-booking-events',
  standalone: true,
  imports: [SHARED_UI_BUILDERS, ActionMenuBuilderComponent, PageHeaderComponent],
  templateUrl: './events.component.html',
  styleUrls: ['../../../../admin/shared-styles/page.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class EventsComponent extends BaseDataComponent<any> implements OnInit {
  /** Instant updates of the session. */
  private readonly realtime = inject(AdminRealtimeService);
  protected override translationSection = 'booking-events';

  override apiEndpoint = 'booking/events';

  /** Caption of the table (export file name). */
  tableCaption = '';

  columns: Core.ColumnDefinition[] = [];

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: Core.ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private readonly router: Core.Router,
  ) {
    super(dataHandler, cd, genericTableService);
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.tableCaption = this.t('table_header');
      this.buttons = Config.createEventButtons(this.i18n);
      this.formFields = Config.createEventFormFields(this.i18n);
      this.columns = Config.createEventColumns(this.i18n);
      this.detailsColumns = Config.createEventDetailsColumns(this.i18n) as any;
      this.filterColumns = Config.createEventFilterColumns(this.i18n);
      this.cd.markForCheck();
    });
  }

  /**
   * @description Text of the page section.
   * @param key Key in `booking-events`.
   */
  public override t(key: string): string {
    return this.i18n.getValue(`booking-events.${key}`);
  }

  /**
   * @description Display values of a list row (state, visibility, mode, capacity).
   * @param row Event of the API.
   */
  protected override mapListRow(row: any): any {
    return Config.withEventLabels(row as BookingEvent, this.i18n);
  }

  /** Rows of the export with the display values (the export loads the raw rows of the API - B3). */
  readonly exportRow = (row: any): any => this.mapListRow(row);

  /** Toolbar with the label of the filter switch by its state. */
  get toolbarButtons(): Core.Button[] {
    return Config.createEventToolbarButtons(this.i18n).map(button => button.action === 'toggleFilters'
      ? { ...button, label: this.isFilterVisible ? this.t('toolbar_hide_filters') : this.t('toolbar_filters'), isActive: this.isFilterVisible }
      : button);
  }

  /**
   * @description Runs an action of the toolbar.
   * @param action `action` of the button.
   */
  override handleToolbarAction(action: string): void {
    const actions: Record<string, () => void> = {
      create: () => this.handleCreateFormOpened(),
      toggleFilters: () => this.toggleFilters(),
      exportActiveTable: () => this.exportActiveTable(),
    };
    actions[action]?.();
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.initWithAuthCheck(this.router);
    merge(this.realtime.on('booking.*'), this.realtime.resync$.pipe(filter(reason => reason === 'reconnect'))).pipe(
      debounceTime(EVENTS_SIGNAL_DEBOUNCE_MS),
      Core.takeUntil(this.destroy$),
    ).subscribe(() => this.refreshShownQuietly());
  }

  override refreshData(): void {
    this.forceFullRefresh(this.filters);
  }

  /**
   * @description One or more events were deleted (row button, selection): their past reservations
   *   went with them - the cached pages of the reservations are stale; the list reloads.
   */
  override handleItemDeleted(): void {
    this.genericTableService.invalidateEndpoint('booking/reservations');
    super.handleItemDeleted();
  }

  /**
   * @description Opens the settings of an event (a row click or its button).
   * @param item Row of the table.
   */
  openEvent(item: any): void {
    if (item?.id) this.router.navigate(['/admin/booking/events', item.id]);
  }

  /**
   * @description Creates the event of the form (name and mode) and opens its settings - the times,
   *   the capacity and the rest are set there. The list drops its cached pages (going back shows it).
   * @param formData Values of the form.
   */
  override handleFormSubmitted(formData: any): void {
    this.postData({ name: formData.name, mode: formData.mode } as any).pipe(
      Core.finalize(() => {
        this.showCreateForm = false;
        this.cd.markForCheck();
      })
    ).subscribe({
      next: (created: any) => {
        this.genericTableService.invalidateEndpoint(this.apiEndpoint);
        if (created?.id) {
          this.router.navigate(['/admin/booking/events', created.id]);
        } else {
          this.refreshData();
        }
      },
      error: () => { /* shown by the data handler */ },
    });
  }
}
