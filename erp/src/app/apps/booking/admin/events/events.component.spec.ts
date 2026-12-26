/**
 * @file events.component.spec.ts
 * @path src/app/apps/booking/admin/events/events.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of EventsComponent and events.config.ts: the configuration of the page
 *   from the texts, the display values of a row, the toolbar, opening the settings of an event and
 *   creating an event (name + mode) that opens its settings.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles), Router (spy on navigate).
 */

import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { Router } from '@angular/router';
import { of, throwError } from 'rxjs';
import { EVENTS_SIGNAL_DEBOUNCE_MS, EventsComponent } from './events.component';
import { withEventLabels } from './events.config';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('EventsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<EventsComponent>;
  let component: EventsComponent;
  let navigate: jasmine.Spy;

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [EventsComponent], providers: ctx.providers }).compileComponents();
    navigate = spyOn(TestBed.inject(Router), 'navigate').and.returnValue(Promise.resolve(true));
    fixture = TestBed.createComponent(EventsComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => fixture.destroy());

  /**
   * @description The page is built from the texts of `booking-events`: the row buttons (the
   *   settings; delete only without an upcoming reservation, with its permission), the columns with
   *   the coloured state, the filters, the form of a new event.
   * @input The created page; the delete button for rows with 0 / 2 / no upcoming reservations.
   * @output caption; buttons generate_form + delete (booking-events-manage, visible for 0 and none,
   *   hidden for 2); column keys; filter keys; form name + mode (slots default).
   */
  it('builds the page configuration', () => {
    expect(component.tableCaption).toBe('booking-events.table_header');
    expect(component.buttons.map(b => b.action)).toEqual(['generate_form', 'delete']);
    const del = component.buttons[1];
    expect([del.type, del.permission, del.header_name]).toEqual(['delete_button', 'booking-events-manage', 'booking-events.btn_delete']);
    expect([{ upcoming_count: 0 }, { upcoming_count: 2 }, {}].map(row => del.visibleWhen!(row))).toEqual([true, false, true]);
    expect(component.columns.map(c => c.key)).toEqual(['name', 'status_label', 'visibility_label', 'mode_label', 'capacity_label', 'upcoming_count', 'created_by_label', 'updated_by_label']);
    // the upcoming ones a plain number (not the red count of waiting things - audit C6), on the phone card too (C15)
    expect([component.columns[5].type, component.columns[5].mobile]).toEqual(['number', 'meta']);
    expect(component.columns[1].toneKey).toBe('status');
    expect(component.filterColumns.map(c => c.key)).toEqual(['name', 'location', 'status', 'visibility', 'mode', 'created_at', 'created_by_type', 'created_by_label', 'updated_by_type', 'updated_by_label']);
    expect(component.formFields.map(f => [f.column_name, f.required])).toEqual([['name', true], ['mode', true]]);
    expect((component.formFields[1] as any).defaultValue).toBe('slots');
    expect(component.formFields[0].hint).toBe('booking-events.field_name_hint');
    // the export takes the columns of the detail with the display values (B3)
    expect(component.detailsColumns.map(c => c.key)).toEqual(['id', 'name', 'location', 'status_label', 'visibility_label', 'mode_label', 'capacity_label', 'upcoming_count', 'public_url', 'created_at']);
    expect(component.exportRow({ status: 'paused', visibility: 'link', mode: 'slots', capacity: 1 })['status_label']).toBe('booking-events.status_paused');
    expect(component.t('empty')).toBe('booking-events.empty');
  });

  /**
   * @description A deletion (row button or the selection) drops the cached pages of the
   *   reservations (their past reservations went with the events) and reloads the list.
   * @input handleItemDeleted().
   * @output invalidateEndpoint('booking/reservations'); forceFullRefresh.
   */
  it('reloads after a deletion', () => {
    const refresh = spyOn(component, 'forceFullRefresh');
    component.handleItemDeleted();
    expect(ctx.genericTable.invalidateEndpoint).toHaveBeenCalledWith('booking/reservations');
    expect(refresh).toHaveBeenCalled();
  });

  /**
   * @description A row gets the labels of its state, visibility and mode and its capacity in the
   *   unit of the event.
   * @input An active public slots event of 3 persons; a list row through mapListRow.
   * @output status / visibility / mode labels; capacity_label 'booking-events.capacity_persons'
   *   (the stub returns the key - no form found); the reservations unit in the Czech form of the
   *   number (1 / 2 / 5 - audit C4); no capacity no label.
   */
  it('labels the rows', () => {
    const row = withEventLabels({ status: 'active', visibility: 'public', mode: 'slots', capacity: 3, capacity_unit: 'persons' }, ctx.i18n as any);
    expect([row.status_label, row.visibility_label, row.mode_label, row.capacity_label]).toEqual([
      'booking-events.status_active', 'booking-events.visibility_public', 'booking-events.mode_slots', 'booking-events.capacity_persons',
    ]);
    const forms: Record<string, string> = {
      'booking-events.capacity_reservations_one': '{n} rezervace', 'booking-events.capacity_reservations_few': '{n} rezervace',
      'booking-events.capacity_reservations_other': '{n} rezervací',
    };
    ctx.i18n.findValue.and.callFake((path: string) => forms[path] ?? null);
    expect([1, 2, 5].map(capacity => (component as any).mapListRow({ capacity, capacity_unit: 'reservations' }).capacity_label)).toEqual(['1 rezervace', '2 rezervace', '5 rezervací']);
    expect(withEventLabels({ capacity_unit: 'reservations' }, ctx.i18n as any).capacity_label).toBe('');
  });

  /**
   * @description The toolbar: a new event, the filters (label by their state), the export; the
   *   actions open the form, toggle the filters and export.
   * @input toolbarButtons; filters shown; handleToolbarAction of each and an unknown one.
   * @output actions; the label 'toolbar_hide_filters'; the form open with the button
   *   'create_button'; filters toggled; export called.
   */
  it('runs the toolbar', () => {
    expect(component.toolbarButtons.map(b => b.action)).toEqual(['create', 'toggleFilters', 'exportActiveTable']);
    component.isFilterVisible = true;
    expect(component.toolbarButtons[1].label).toBe('booking-events.toolbar_hide_filters');
    component.isFilterVisible = false;
    expect(component.toolbarButtons[1].label).toBe('booking-events.toolbar_filters');
    component.handleToolbarAction('create');
    expect(component.showCreateForm).toBeTrue();
    // the form of a new event submits with "Vytvořit událost" (audit C9)
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('app-form-builder .am-btn--primary')!.textContent!.trim()).toBe('booking-events.create_button');
    const toggle = spyOn(component, 'toggleFilters');
    const exportTable = spyOn(component, 'exportActiveTable');
    component.handleToolbarAction('toggleFilters');
    component.handleToolbarAction('exportActiveTable');
    component.handleToolbarAction('unknown');
    expect(toggle).toHaveBeenCalled();
    expect(exportTable).toHaveBeenCalled();
  });

  /**
   * @description A row (or its button) opens the settings of the event; a row without id nothing.
   * @input openEvent({id: 5}); openEvent({}).
   * @output navigate(['/admin/booking/events', 5]) once.
   */
  it('opens the settings of an event', () => {
    component.openEvent({ id: 5 });
    component.openEvent({});
    expect(navigate).toHaveBeenCalledOnceWith(['/admin/booking/events', 5]);
  });

  /**
   * @description A new event sends only its name and mode, drops the cached list and opens its
   *   settings; an answer without id reloads the list; the page loads with the auth check and
   *   refreshes the whole list.
   * @input handleFormSubmitted({name, mode, other}) → {id: 9}; then → {}; ngOnInit; refreshData.
   * @output POST booking/events {name, mode}; invalidateEndpoint; navigate to 9; then refresh; form closed.
   */
  it('creates an event and opens its settings', () => {
    const post = (ctx.dataHandler as any).post;
    post.and.returnValue(of({ id: 9 }));
    component.showCreateForm = true;
    component.handleFormSubmitted({ name: 'Sauna', mode: 'duration', capacity: 5 });
    expect(post).toHaveBeenCalledWith('booking/events', { name: 'Sauna', mode: 'duration' });
    expect(ctx.genericTable.invalidateEndpoint).toHaveBeenCalledWith('booking/events');
    expect(navigate).toHaveBeenCalledWith(['/admin/booking/events', 9]);
    expect(component.showCreateForm).toBeFalse();

    const refresh = spyOn(component, 'forceFullRefresh');
    post.and.returnValue(of({}));
    component.handleFormSubmitted({ name: 'X', mode: 'slots' });
    expect(refresh).toHaveBeenCalled();

    post.and.returnValue(throwError(() => new Error('x')));
    component.showCreateForm = true;
    component.handleFormSubmitted({ name: 'X', mode: 'slots' });
    expect(component.showCreateForm).toBeTrue(); // a refused form stays open
    component.showCreateForm = false;

    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('app-table-builder')).not.toBeNull();
  });

  /**
   * @description Instant updates: a burst of signals of the events and of the reservations (the
   *   column of the upcoming reservations) reloads the shown list quietly once; a reconnection
   *   too; signals of other applications and a tab shown again do nothing.
   * @input booking.events.changed, booking.reservations.changed, portal.thread.message; resync
   *   'visible'; then resync 'reconnect'.
   * @output refreshShownQuietly ×1, then ×2.
   */
  it('reloads the list on the signals of the reservations', fakeAsync(() => {
    fixture.detectChanges();
    const refresh = spyOn(component, 'refreshShownQuietly');
    ctx.realtime.emit('booking.events.changed');
    ctx.realtime.emit('booking.reservations.changed');
    ctx.realtime.emit('portal.thread.message');
    ctx.realtime.resync('visible');
    tick(EVENTS_SIGNAL_DEBOUNCE_MS);
    expect(refresh).toHaveBeenCalledTimes(1);
    ctx.realtime.resync('reconnect');
    tick(EVENTS_SIGNAL_DEBOUNCE_MS);
    expect(refresh).toHaveBeenCalledTimes(2);
  }));
});
