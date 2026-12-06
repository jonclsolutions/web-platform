/**
 * @file reservations.component.spec.ts
 * @path src/app/apps/booking/admin/reservations/reservations.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ReservationsComponent and reservations.config.ts: the configuration
 *   from the texts, the display values of a reservation, the views (default upcoming), the
 *   toolbar by permission, the events of the filter and the popups, the record popup / detail,
 *   the popups of a new reservation and of cancelling and saving the edit form.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles).
 */

import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { Router, convertToParamMap } from '@angular/router';
import { of, throwError } from 'rxjs';
import { RESERVATIONS_SIGNAL_DEBOUNCE_MS, ReservationsComponent } from './reservations.component';
import { withReservationLabels } from './reservations.config';
import { BookingReservation } from '../booking.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ReservationsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ReservationsComponent>;
  let component: ReservationsComponent;

  const reservation = (extra: Partial<BookingReservation> = {}): BookingReservation => ({
    id: 7, event_id: 2, event: { id: 2, name: 'Sauna', capacity_unit: 'persons' }, starts_at: '2026-12-07T08:00:00.000000Z',
    ends_at: '2026-12-07T09:00:00.000000Z', persons: 2, name: 'Eva', email: 'eva@x.cz', phone: '+420 777', note: null,
    status: 'confirmed', source: 'public', cancelled_at: null, cancel_reason: null, admin_note: null, outside_schedule: false,
    ...extra,
  });

  async function create(granted: string[] | 'all' = 'all'): Promise<void> {
    ctx = createAdminTestContext({ granted });
    (ctx.dataHandler as any).getCollection.and.returnValue(of([
      { id: 1, name: 'Old', status: 'archived' }, { id: 2, name: 'Sauna', status: 'active', capacity_unit: 'persons' },
    ]));
    await TestBed.configureTestingModule({ imports: [ReservationsComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(ReservationsComponent);
    component = fixture.componentInstance;
  }

  afterEach(() => fixture?.destroy());

  /**
   * @description The page is built from the texts: buttons (detail; edit and cancel only for a
   *   reservation that is not cancelled), columns, details, filters, the form; the default view is
   *   Upcoming from the nearest; the events come into the filter (archived last) and the popups.
   * @input The created page; ngOnInit.
   * @output actions, permissions, visibleWhen; keys; filters {preset upcoming, starts_at asc};
   *   events [Sauna, Old], bookable [Sauna]; filter options of the event.
   */
  it('builds the page and loads the events', async () => {
    await create();
    expect(component.buttons.map(b => [b.action, b.permission])).toEqual([
      ['details', undefined], ['edit', 'booking-reservations-manage'], ['generate_form', 'booking-reservations-manage'],
    ]);
    expect(component.buttons[1].visibleWhen!({ status: 'confirmed' })).toBeTrue();
    expect(component.buttons[1].visibleWhen!({ status: 'cancelled_admin' })).toBeFalse();
    // cancel: only an upcoming confirmed reservation (B5)
    expect(component.buttons[2].visibleWhen!({ status: 'cancelled_admin', starts_at: '2999-01-01T09:00:00Z' })).toBeFalse();
    expect(component.buttons[2].visibleWhen!({ status: 'attended', starts_at: '2999-01-01T09:00:00Z' })).toBeFalse();
    expect(component.buttons[2].visibleWhen!({ status: 'confirmed', starts_at: '2000-01-01T09:00:00Z' })).toBeFalse();
    expect(component.buttons[2].visibleWhen!({ status: 'confirmed', starts_at: '2999-01-01T09:00:00Z' })).toBeTrue();
    expect(component.columns.map(c => c.key)).toEqual(['when_label', 'event_name', 'name', 'contact_label', 'persons_label', 'status_label', 'source_label', 'created_by_label', 'updated_by_label']);
    // the time never cut (audit C3); Osob hidden until an event counts persons (audit C5)
    expect(component.columns[0].width).toBe('fit');
    expect(component.columns[4].hidden).toBeTrue();
    expect(component.detailsColumns.filter((c: any) => c.hideEmpty).map(c => c.key)).toEqual(['persons_label', 'outside_label']);
    // the detail (and the export) with the contact and the notes (B3, B4)
    expect(component.detailsColumns.map(c => c.key)).toEqual(['event_name', 'when_label', 'name', 'email', 'phone', 'note', 'admin_note', 'persons_label', 'status_label', 'outside_label', 'source_label', 'lang_label', 'cancelled_label', 'consent_label', 'created_at']);
    expect(component.exportRow(reservation())['when_label']).toContain('2026');
    expect(component.formFields.map(f => f.column_name)).toEqual(['status', 'name', 'email', 'phone', 'note', 'admin_note']);
    expect(component.viewTabs.map(t => t.value)).toEqual(['upcoming', 'today', 'unresolved', 'all', 'cancelled']);
    expect(component.viewTabs.map(t => t.title)).toEqual([undefined, undefined, 'booking-reservations.view_unresolved_hint', undefined, undefined]);
    expect(component.filters).toEqual(jasmine.objectContaining({ preset: 'upcoming', sort_by: 'starts_at', sort_direction: 'asc' }));
    expect(component.view).toBe('upcoming');
    expect(component.linkFilterLabel).toBeNull();

    component.ngOnInit();
    expect((ctx.dataHandler as any).getCollection).toHaveBeenCalledWith('booking/events', { no_pagination: 1, sort_by: 'name', sort_direction: 'asc' });
    expect(component.events.map(e => e.name)).toEqual(['Sauna', 'Old']);
    expect(component.bookableEvents.map(e => e.name)).toEqual(['Sauna']);
    expect(component.columns[4].hidden).toBeFalse();
    expect((component.filterColumns[0] as any).options).toEqual([{ value: '2', label: 'Sauna' }, { value: '1', label: 'Old' }]);
    (ctx.dataHandler as any).getCollection.and.returnValue(of(null));
    component.loadEvents();
    expect(component.columns[4].hidden).toBeTrue();
    expect(component.events).toEqual([]);
    (ctx.dataHandler as any).getCollection.and.returnValue(throwError(() => new Error('x')));
    component.loadEvents();
    expect(component.events).toEqual([]);
  });

  /**
   * @description Display values (an anonymised reservation: the name "Anonymizováno", no edit):
   *   the time, the event, the contact, the state (outside the
   *   schedule: a warning tone and a mark), the source, the cancellation and the consent.
   * @input A confirmed reservation outside the schedule; a cancelled one with a reason; one
   *   without event and phone.
   * @output the labels and tones.
   */
  it('labels the reservations', async () => {
    await create();
    const i18n = ctx.i18n as any;
    const outside = withReservationLabels(reservation({ outside_schedule: true }), i18n);
    expect(outside['status_tone']).toBe('confirmed_outside');
    expect(outside['status_label']).toBe('booking-reservations.status_confirmed · booking-reservations.outside_short');
    expect(outside['outside_label']).toBe('booking-reservations.outside_yes');
    expect([outside['event_name'], outside['contact_label'], outside['source_label'], outside['cancelled_label']])
      .toEqual(['Sauna', 'eva@x.cz · +420 777', 'booking-reservations.source_public', '']);
    expect(String(outside['when_label'])).toContain('2026');
    expect(outside['consent_label']).toBe('shared.consent_not_recorded');

    const cancelled = withReservationLabels(reservation({ status: 'cancelled_admin', outside_schedule: true, cancelled_at: '2026-12-05T10:00:00Z', cancel_reason: 'Nemoc' }), i18n);
    expect([cancelled['status_tone'], cancelled['outside_label']]).toEqual(['cancelled_admin', '']);
    expect(String(cancelled['cancelled_label'])).toContain('\nNemoc');
    const silent = withReservationLabels(reservation({ status: 'cancelled_client', cancelled_at: '2026-12-05T10:00:00Z', cancel_reason: null }), i18n);
    expect(String(silent['cancelled_label'])).not.toContain('\n');

    const bare = withReservationLabels(reservation({ event: undefined, phone: null, status: 'attended', outside_schedule: true }), i18n);
    expect([bare['event_name'], bare['contact_label'], bare['status_tone'], bare['persons_label']]).toEqual(['', 'eva@x.cz', 'attended', '']);
    expect(outside['persons_label']).toBe('2');
    expect((component as any).mapListRow(reservation())['status_tone']).toBe('confirmed');
    // the retention erased the personal data: the name says so, nothing to edit
    expect(outside['name']).toBe('Eva');
    expect(withReservationLabels(reservation({ name: '', anonymized_at: '2027-12-08T03:45:00Z' }), i18n)['name']).toBe('booking-reservations.anonymized');
    expect(component.buttons[1].visibleWhen!({ status: 'attended', anonymized_at: '2027-12-08T03:45:00Z' })).toBeFalse();
  });

  /**
   * @description A view of a link gets its order: cancelled from the newest, today from the
   *   nearest; `?event_id=` of an event (its link "Rezervace této události") filters the list and
   *   leaves the address; a wrong id is ignored.
   * @input ?preset=cancelled; then ?preset=today&event_id=4; then ?event_id=x.
   * @output {preset cancelled, desc}; {preset today, asc, event_id 4} + the parameter removed; no event_id.
   */
  it('orders a view of a link', async () => {
    await create();
    const navigate = spyOn(TestBed.inject(Router), 'navigate').and.returnValue(Promise.resolve(true));
    const link = (params: Record<string, string>) => {
      const route = { snapshot: { queryParamMap: convertToParamMap(params) } };
      (component as any).recordRoute = route;
      (component as any).linkRoute = route;
    };
    link({ preset: 'cancelled' });
    (component as any).applyLinkPreset();
    expect(component.filters).toEqual(jasmine.objectContaining({ preset: 'cancelled', sort_by: 'starts_at', sort_direction: 'desc' }));
    expect(navigate).not.toHaveBeenCalled();
    link({ preset: 'today', event_id: '4' });
    (component as any).applyLinkPreset();
    expect(component.filters).toEqual(jasmine.objectContaining({ preset: 'today', sort_direction: 'asc', event_id: 4 }));
    expect(navigate.calls.mostRecent().args[1]).toEqual(jasmine.objectContaining({ queryParams: { event_id: null }, replaceUrl: true }));
    link({ event_id: 'x' });
    component.filters = {};
    (component as any).applyLinkPreset();
    expect(component.filters['event_id']).toBeUndefined();
  });

  /**
   * @description The views: each sets its preset and order and keeps the other filters; All has no
   *   preset; an unknown view orders from the newest; the active view follows the preset.
   * @input filters {event_id: 2}; selectView today / all / unresolved (newest first) / cancelled / 'x'.
   * @output the filters and view after each; a refresh of the list.
   */
  it('switches the views', async () => {
    await create();
    const refresh = spyOn(component, 'forceFullRefresh');
    component.filters = { ...component.filters, event_id: 2 };
    component.selectView('today');
    expect(component.filters).toEqual({ event_id: 2, sort_by: 'starts_at', sort_direction: 'asc', preset: 'today' });
    expect(component.view).toBe('today');
    component.selectView('all');
    expect(component.filters).toEqual({ event_id: 2, sort_by: 'starts_at', sort_direction: 'desc' });
    expect(component.view).toBe('all');
    expect(component.filteredEventId).toBe(2);
    component.selectView('unresolved');
    expect(component.filters).toEqual({ event_id: 2, sort_by: 'starts_at', sort_direction: 'desc', preset: 'unresolved' });
    expect(component.view).toBe('unresolved');
    component.selectView('cancelled');
    expect(component.view).toBe('cancelled');
    component.selectView('x');
    expect(component.filters['sort_direction']).toBe('desc');
    component.filters = {};
    expect(component.view).toBe('all');
    expect(component.filteredEventId).toBeNull();
    expect(refresh).toHaveBeenCalledTimes(5);
  });

  /**
   * @description The toolbar: with the manage permission a new reservation and cancelling a day;
   *   without it only filters and export. The actions open the popups and toggle the filters.
   * @input all permissions; handleToolbarAction of each; then only view.
   * @output actions; showCreateDialog; cancelDay; toggleFilters / export called; the hide label.
   */
  it('runs the toolbar by permission', async () => {
    await create();
    expect(component.toolbarButtons.map(b => [b.action, b.showIf])).toEqual([
      ['create', true], ['cancelDay', true], ['toggleFilters', undefined], ['exportActiveTable', true],
    ]);
    component.handleToolbarAction('create');
    expect(component.showCreateDialog).toBeTrue();
    component.cancelTarget = reservation();
    component.handleToolbarAction('cancelDay');
    expect(component.cancelDay).toBeTrue();
    expect(component.cancelTarget).toBeNull();
    const toggle = spyOn(component, 'toggleFilters');
    const exportTable = spyOn(component, 'exportActiveTable');
    component.handleToolbarAction('toggleFilters');
    component.handleToolbarAction('exportActiveTable');
    component.handleToolbarAction('nothing');
    expect([toggle.calls.count(), exportTable.calls.count()]).toEqual([1, 1]);
    component.isFilterVisible = true;
    expect(component.toolbarButtons[2].label).toBe('booking-reservations.toolbar_hide_filters');
    component.isFilterVisible = false;
    expect(component.toolbarButtons[2].label).toBe('booking-reservations.toolbar_filters');
    ctx.permissions.granted = new Set(['booking-reservations-view']);
    expect(component.canManage).toBeFalse();
    expect(component.toolbarButtons.slice(0, 2).map(b => b.showIf)).toEqual([false, false]);
  });

  /**
   * @description The detail gets the display values; the record popup too; its heading names
   *   the visitor; a row without id opens nothing.
   * @input handleViewDetails({id: 7}) → the reservation; {}; null answer; openRecordView.
   * @output selectedItemForDetails labelled; showDetails; the heading; nothing for {}.
   */
  it('opens the detail and the record', async () => {
    await create();
    (ctx.dataHandler as any).getOne.and.returnValue(of(reservation()));
    spyOn(component as any, 'getItemDetails').and.callFake(() => of(reservation()));
    component.handleViewDetails({ id: 7 });
    expect(component.showDetails).toBeTrue();
    expect(component.selectedItemForDetails['event_name']).toBe('Sauna');
    expect(component.recordHeading(component.selectedItemForDetails)).toBe('booking-reservations.record_heading');
    expect(component.recordHeading(null)).toBe('');
    expect(component.recordHeading({ id: 1 })).toBe('booking-reservations.record_heading');
    component.showDetails = false;
    component.handleViewDetails({});
    expect(component.showDetails).toBeFalse();
    (component as any).getItemDetails.and.returnValue(of(null));
    component.handleViewDetails({ id: 7 });
    expect(component.selectedItemForDetails).toBeNull();
    (component as any).getItemDetails.and.returnValue(throwError(() => new Error('x')));
    component.showDetails = false;
    component.handleViewDetails({ id: 7 });
    expect(component.showDetails).toBeFalse();

    const handled = spyOn(component, 'handleViewDetails');
    (component as any).openRecordView(reservation());
    expect(handled.calls.mostRecent().args[0]['event_name']).toBe('Sauna');
  });

  /**
   * @description Cancelling: the row button opens the popup of one reservation (not of a cancelled
   *   one); the closing reloads only after a change and closes the record popup.
   * @input openCancel(confirmed); openCancel(cancelled); onCancelClosed(false); (true) with an open record.
   * @output cancelTarget; unchanged; no refresh; refresh + closeRecordView + the cached pages of the events dropped.
   */
  it('cancels from a row', async () => {
    await create();
    const refresh = spyOn(component, 'forceFullRefresh');
    component.openCancel(reservation());
    expect(component.cancelTarget?.id).toBe(7);
    component.cancelTarget = null;
    component.openCancel(reservation({ status: 'cancelled_client' }));
    component.openCancel({});
    expect(component.cancelTarget).toBeNull();
    component.cancelDay = true;
    component.onCancelClosed(false);
    expect([component.cancelDay, refresh.calls.count()]).toEqual([false, 0]);
    const close = spyOn(component as any, 'closeRecordView');
    component.recordItem = reservation();
    component.onCancelClosed(true);
    expect(close).toHaveBeenCalled();
    expect(refresh).toHaveBeenCalledTimes(1);
    expect(ctx.genericTable.invalidateEndpoint).toHaveBeenCalledWith('booking/events');
    component.recordItem = null;
    component.onCancelClosed(true);
    expect(close).toHaveBeenCalledTimes(1);
  });

  /**
   * @description The popup of a new reservation: closing without a reservation does nothing, a new
   *   one is reported and reloads the list.
   * @input onCreateClosed(false); onCreateClosed(true).
   * @output closed; success alert + refresh once + the cached pages of the events dropped.
   */
  it('reloads after a new reservation', async () => {
    await create();
    const refresh = spyOn(component, 'forceFullRefresh');
    component.showCreateDialog = true;
    component.onCreateClosed(false);
    expect([component.showCreateDialog, refresh.calls.count()]).toEqual([false, 0]);
    component.onCreateClosed(true);
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'booking-reservations.created_message', 'success');
    expect(refresh).toHaveBeenCalledTimes(1);
    // the column Nadcházející of the events list is stale
    expect(ctx.genericTable.invalidateEndpoint).toHaveBeenCalledWith('booking/events');
  });

  /**
   * @description The edit form sends only the editable fields (empty optional ones as null) and
   *   reloads; a failure only closes the form.
   * @input handleFormSubmitted({id 7, …, starts_at}) ok; then a failure.
   * @output PUT booking/reservations/7 with the fields; success alert; the cached pages of the
   *   events dropped; form closed.
   */
  it('saves the edit form', async () => {
    await create();
    const put = (ctx.dataHandler as any).put;
    put.and.returnValue(of({}));
    const refresh = spyOn(component, 'forceFullRefresh');
    component.showCreateForm = true;
    component.handleFormSubmitted({ id: 7, name: 'Eva', email: 'eva@x.cz', phone: '', note: '', admin_note: 'VIP', status: 'attended', starts_at: 'x' });
    expect(put).toHaveBeenCalledWith('booking/reservations/7', { name: 'Eva', email: 'eva@x.cz', phone: null, note: null, admin_note: 'VIP', status: 'attended' });
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'booking-reservations.updated_message', 'success');
    expect(refresh).toHaveBeenCalled();
    expect(ctx.genericTable.invalidateEndpoint).toHaveBeenCalledWith('booking/events');
    expect(component.showCreateForm).toBeFalse();
    put.and.returnValue(throwError(() => new Error('x')));
    component.showCreateForm = true;
    component.handleFormSubmitted({ id: 7, name: 'Eva', email: 'eva@x.cz', phone: '1', note: 'n', admin_note: '', status: 'confirmed' });
    expect(component.showCreateForm).toBeFalse();
  });

  /**
   * @description The page renders the tabs of the views (stretched on a phone, a gap above the
   *   table), the table and the popups; the filter button does not count the view.
   * @input render; the toolbar actions create and cancelDay.
   * @output tabs with the stretch class and margin 16px; filter count 0, 1 with an event; the
   *   reservation dialog; the cancel dialog.
   */
  it('renders the tabs and the popups', async () => {
    await create();
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const tabs = el.querySelector('app-row-button-builder.rs-views') as HTMLElement;
    expect(tabs).not.toBeNull();
    // full width on a phone, a gap above the table
    expect(tabs.querySelector('.rbb--stretch')).not.toBeNull();
    expect(getComputedStyle(tabs).marginBottom).toBe('16px');
    // the view is not a filter of the filter button; a real filter is
    expect(component.activeFilterCount).toBe(0);
    component.filters = { ...component.filters, event_id: 2 };
    expect(component.activeFilterCount).toBe(1);
    component.handleToolbarAction('create');
    component.handleToolbarAction('cancelDay');
    fixture.detectChanges();
    expect(el.querySelector('app-booking-reservation-dialog')).not.toBeNull();
    expect(el.querySelector('app-booking-cancel-dialog')).not.toBeNull();
  });

  /**
   * @description The envelope of the own e-mails in the header: off by default (muted), a click
   *   switches it on (green dot, aria-pressed) through the API; none while the choice is unknown.
   * @input GET my-notifications {email false}; click; PUT answers {email true, delivered true}; no
   *   choice loaded.
   * @output .rs-mail-toggle without is-on → PUT {email: true} → is-on, aria-pressed true; no
   *   button without a choice.
   */
  it('switches the own e-mails from the header', async () => {
    await create();
    (ctx.dataHandler as any).getQuietly.and.returnValue(of({ email: false, delivered: false }));
    (ctx.dataHandler as any).putQuietly.and.returnValue(of({ email: true, delivered: true }));
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const button = el.querySelector('.rs-mail-toggle') as HTMLButtonElement;
    expect(button.classList).not.toContain('is-on');
    expect(button.getAttribute('aria-pressed')).toBe('false');
    expect(button.getAttribute('title')).toBe('booking-reservations.my_mail_label: booking-reservations.my_mail_off');

    button.click();
    fixture.detectChanges();
    expect((ctx.dataHandler as any).putQuietly).toHaveBeenCalledWith('booking/my-notifications', { email: true });
    expect(button.classList).toContain('is-on');
    expect(button.getAttribute('aria-pressed')).toBe('true');

    // a choice that could not be loaded: no envelope
    component.myMail.state.set(null);
    fixture.detectChanges();
    expect(el.querySelector('.rs-mail-toggle')).toBeNull();
  });

  /**
   * @description Instant updates: a burst of signals of the reservations (and a reconnection)
   *   reloads the shown list quietly once and drops the cached list of the events; other signals
   *   and a tab shown again do nothing.
   * @input Two booking.reservations.changed, booking.events.changed; resync 'visible'; resync
   *   'reconnect'; ticks of the debounce.
   * @output refreshShownQuietly ×1 after the burst, ×2 after the reconnection; the events
   *   endpoint invalidated.
   */
  it('reloads the list on the signals of the reservations', fakeAsync(() => {
    create();
    tick();
    fixture.detectChanges();
    const refresh = spyOn(component, 'refreshShownQuietly');
    ctx.realtime.emit('booking.reservations.changed');
    ctx.realtime.emit('booking.reservations.changed');
    ctx.realtime.emit('booking.events.changed');
    ctx.realtime.resync('visible');
    tick(RESERVATIONS_SIGNAL_DEBOUNCE_MS);
    expect(refresh).toHaveBeenCalledTimes(1);
    expect((ctx.genericTable as any).invalidateEndpoint).toHaveBeenCalledWith('booking/events');

    ctx.realtime.resync('reconnect');
    tick(RESERVATIONS_SIGNAL_DEBOUNCE_MS);
    expect(refresh).toHaveBeenCalledTimes(2);
  }));
});
