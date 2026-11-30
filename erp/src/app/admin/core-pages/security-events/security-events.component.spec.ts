/**
 * @file security-events.component.spec.ts
 * @path src/app/admin/core-pages/security-events/security-events.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of SecurityEventsComponent – the security events page: severity chart
 *   of 7 / 14 / 30 local days (data, bar segments, day filter, tooltip side, dates), retention
 *   setting (a shorter one only with the delete permission, after the number of deleted records)
 *   and purge, the triage modal (allowed states, similar events, note limit, false-positive
 *   confirmation), the detail (explanation, links, readable values) and the page tabs (Události /
 *   Přehled in the address, overview loaded on its first opening).
 * @dependencies
 * - src/testing/admin-test-helpers.ts (all admin doubles)
 */

import { ComponentFixture, TestBed, fakeAsync, discardPeriodicTasks } from '@angular/core/testing';
import { BehaviorSubject, of, throwError } from 'rxjs';
import { ActivatedRoute, convertToParamMap, ParamMap, Router } from '@angular/router';

import { SecurityEventsComponent } from './security-events.component';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('SecurityEventsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<SecurityEventsComponent>;
  let component: SecurityEventsComponent;

  /** Today in the local calendar (the days of the chart). */
  const today = () => SecurityEventsComponent.localDayKey(new Date());
  /** DataHandler.get answers per URL: stats and settings. */
  const answer = (stats: any[] = [], retention: any = { id: 1, retention_days: 30 }) => {
    (ctx.dataHandler as any).get.and.callFake((url: string) =>
      url.startsWith('core/security_events/stats') ? of(stats) : of(retention));  // get() returns the payload (finding #6)
  };

  /** Query parameters of the page address (`?tab=overview`). */
  let query$: BehaviorSubject<ParamMap>;

  beforeEach(async () => {
    ctx = createAdminTestContext();
    query$ = new BehaviorSubject<ParamMap>(convertToParamMap({ tab: 'overview' }));
    await TestBed.configureTestingModule({
      imports: [SecurityEventsComponent],
      providers: [...ctx.providers, { provide: ActivatedRoute, useValue: { queryParamMap: query$.asObservable() } }],
    }).compileComponents();
    fixture = TestBed.createComponent(SecurityEventsComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => fixture.destroy());

  /**
   * @description Events are sorted by last occurrence, newest first (also after clearing filters).
   * @input  new component; clearFilters()
   * @output filters { sort_by: 'last_seen_at', sort_direction: 'desc' }
   */
  it('sorts by last occurrence', () => {
    expect(component.filters).toEqual({ sort_by: 'last_seen_at', sort_direction: 'desc' });
    component.ngDoCheck(); // the first check of Angular remembers the defaults of the page
    component.filters = { name: 'x' };
    component.clearFilters();
    expect(component.filters).toEqual({ sort_by: 'last_seen_at', sort_direction: 'desc' });
  });

  /**
   * @description Opening the overview tab (address ?tab=overview) loads the 14-day stats and the
   *   retention setting.
   * @input  ngOnInit() with ?tab=overview; stats [{ today, critical, 3 }, { today, info, 2 }]; retention 30
   * @output get('core/security_events/stats?days=14'); 14 chart days; today total 5 (critical 3, info 2); chartMaxTotal 5; retentionDays 30
   */
  it('loads stats and settings on init', fakeAsync(() => {
    answer([{ day: today(), severity: 'critical', total: 3 }, { day: today(), severity: 'info', total: 2 }]);
    component.ngOnInit();
    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('core/security_events/stats?days=14');
    expect(component.chartDays.length).toBe(14);
    const last = component.chartDays[13];
    expect(last).toEqual({ day: today(), info: 2, warning: 0, critical: 3, total: 5 });
    expect(component.chartMaxTotal).toBe(5);
    expect(component.retentionDays).toBe(30);
    expect(component.statsLoading).toBeFalse();
    expect(component.settingsLoading).toBeFalse();
    discardPeriodicTasks();
  }));

  /**
   * @description Rows outside the 14-day window are ignored; a failed stats call shows an empty chart.
   * @input  stats row for '2000-01-01'; then stats request failing
   * @output all totals 0; after failure chartDays []
   */
  it('ignores old rows and survives a stats error', fakeAsync(() => {
    answer([{ day: '2000-01-01', severity: 'info', total: 9 }]);
    component.ngOnInit();
    expect(component.chartDays.every(d => d.total === 0)).toBeTrue();
    (ctx.dataHandler as any).get.and.returnValue(throwError(() => new Error('x')));
    (component as any).loadStats();
    expect(component.chartDays).toEqual([]);
    discardPeriodicTasks();
  }));

  /**
   * @description Small severities keep a minimum visible share (14 %) of the bar.
   * @input  today: info 98, critical 2 (max total 100)
   * @output segment heights sum to 100 %; critical exactly 14 %
   */
  it('gives small segments a minimum visible height', fakeAsync(() => {
    answer([{ day: today(), severity: 'info', total: 98 }, { day: today(), severity: 'critical', total: 2 }]);
    component.ngOnInit();
    const seg = component.chartSegments[13];
    expect(seg.critical).toBeCloseTo(14, 5);
    expect(seg.info + seg.warning + seg.critical).toBeCloseTo(100, 5);
    discardPeriodicTasks();
  }));

  /**
   * @description Page tabs: without a parameter the events tab opens and nothing of the overview
   *   loads; switching goes through the address (events = no parameter); the overview loads once
   *   (a second opening and Back do not reload); a chart day opens the events tab.
   * @input  ?tab absent; switchTab('overview'); address ?tab=overview twice; switchTab('events');
   *   filterByChartDay('2026-03-04') while in the overview.
   * @output activeTab 'events', no get(); navigate queryParams {tab:'overview'}; activeTab
   *   'overview', stats requested once; navigate {tab:null}; navigate {tab:null} again.
   */
  it('switches between the events and the overview tab', fakeAsync(() => {
    answer();
    query$.next(convertToParamMap({}));
    const navigate = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
    component.ngOnInit();
    expect(component.activeTab).toBe('events');
    expect((ctx.dataHandler as any).get).not.toHaveBeenCalledWith('core/security_events/stats?days=14');
    expect(component.tabItems.map(t => t.value)).toEqual(['events', 'overview']);

    component.switchTab('overview');
    expect(navigate.calls.mostRecent().args[1]).toEqual(jasmine.objectContaining({ queryParams: { tab: 'overview' }, queryParamsHandling: 'merge' }));
    query$.next(convertToParamMap({ tab: 'overview' }));
    query$.next(convertToParamMap({ tab: 'overview' }));
    expect(component.activeTab).toBe('overview');
    const statsCalls = (ctx.dataHandler as any).get.calls.allArgs().filter((a: any[]) => a[0] === 'core/security_events/stats?days=14');
    expect(statsCalls.length).toBe(1);

    component.switchTab('events');
    expect(navigate.calls.mostRecent().args[1]).toEqual(jasmine.objectContaining({ queryParams: { tab: null } }));
    navigate.calls.reset();
    component.filterByChartDay('2026-03-04');
    expect(navigate).toHaveBeenCalledWith([], jasmine.objectContaining({ queryParams: { tab: null } }));
    discardPeriodicTasks();
  }));

  /**
   * @description Clicking a chart day filters the table to that day.
   * @input  filterByChartDay('2026-03-04')
   * @output the condition "last seen = 2026-03-04" of the filter builder; filters panel open; page 1; reload
   */
  it('filters the table by a chart day', () => {
    component.filterByChartDay('2026-03-04');
    expect(JSON.parse(component.filters['conditions'] as string)).toEqual([{ f: 'last_seen_at', o: 'eq', v: '2026-03-04' }]);
    expect(component.isFilterVisible).toBeTrue();
    expect(component.currentPage).toBe(1);
    expect(ctx.genericTable.invalidateEndpoint).toHaveBeenCalledWith('core/security_events');
  });

  /**
   * @description The tooltip opens to the side that keeps it inside the window.
   * @input  column centred at x=20, at the middle and at window width - 20
   * @output 'left', 'center', 'right'; hoveredChartIndex set, cleared on leave
   */
  it('places the chart tooltip inside the window', () => {
    const at = (x: number) => ({ currentTarget: { getBoundingClientRect: () => ({ left: x - 5, width: 10 }) } } as any);
    component.onChartColumnEnter(at(20), 0);
    expect(component.tooltipHorizontal).toBe('left');
    component.onChartColumnEnter(at(window.innerWidth / 2), 1);
    expect(component.tooltipHorizontal).toBe('center');
    component.onChartColumnEnter(at(window.innerWidth - 20), 2);
    expect(component.tooltipHorizontal).toBe('right');
    expect(component.hoveredChartIndex).toBe(2);
    component.onChartColumnLeave();
    expect(component.hoveredChartIndex).toBeNull();
  });

  /**
   * @description The retention setting is cached between visits; saving sends the chosen number
   *   of days and drops the cache.
   * @input  a second page in the same session; retentionDays 60; saveRetention(); API returns
   *   { retention_days: 60 }; a third page.
   * @output one GET for the first two pages; put('core/security_settings', { retention_days: 60 });
   *   success alert; settingsSaving false; GET again for the third page
   */
  it('saves the retention period', () => {
    const settingsLoads = () => (ctx.dataHandler as any).get.calls.allArgs().filter((a: any[]) => a[0] === 'core/security_settings').length;
    answer();
    fixture.detectChanges();
    expect(settingsLoads()).toBe(1);
    TestBed.createComponent(SecurityEventsComponent).detectChanges();
    expect(settingsLoads()).toBe(1);
    (ctx.dataHandler as any).put.and.returnValue(of({ retention_days: 60 }));
    component.retentionDays = 60;
    component.saveRetention();
    expect((ctx.dataHandler as any).put).toHaveBeenCalledWith('core/security_settings', { retention_days: 60 });
    expect(ctx.alert.open).toHaveBeenCalledWith('security-events.saved_title', 'security-events.retention_updated_message', 'success');
    expect(component.settingsSaving).toBeFalse();
    TestBed.createComponent(SecurityEventsComponent).detectChanges();
    expect(settingsLoads()).toBe(2);
  });

  /**
   * @description Purging old events asks first, then deletes and reloads table and stats; the
   *   alert is the translated text with the count of the payload (finding #6 - was the English
   *   API message), the default text without a count.
   * @input  confirm → true; purgeOldEvents() with payload {deleted: 5}; again with null.
   * @output delete('core/security_events/purge'); alert 'purge_done_count_message' (5); stats reloaded;
   *   then 'purge_done_default_message'
   */
  it('purges old events after confirmation', async () => {
    answer();
    (ctx.dataHandler as any).delete.and.returnValue(of({ deleted: 5 }));
    await component.purgeOldEvents();
    expect((ctx.dataHandler as any).delete).toHaveBeenCalledWith('core/security_events/purge');
    expect(ctx.alert.open).toHaveBeenCalledWith('security-events.purge_done_title', 'security-events.purge_done_count_message', 'success');
    (ctx.dataHandler as any).delete.and.returnValue(of(null));
    await component.purgeOldEvents();
    expect(ctx.alert.open).toHaveBeenCalledWith('security-events.purge_done_title', 'security-events.purge_done_default_message', 'success');
    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('core/security_events/stats?days=14');
  });

  /**
   * @description A cancelled purge deletes nothing.
   * @input  confirm → false
   * @output delete not called
   */
  it('does not purge when cancelled', async () => {
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await component.purgeOldEvents();
    expect((ctx.dataHandler as any).delete).not.toHaveBeenCalled();
  });

  /**
   * @description Editing a row opens the triage modal with its status and notes.
   * @input  handleEditFormOpened({ id: 3, status: 'investigating', notes: 'n' }); then a row without status
   * @output triageItem set; triageStatus 'investigating', notes 'n'; default status 'new'
   */
  it('opens the triage modal', () => {
    component.handleEditFormOpened({ id: 3, status: 'investigating', notes: 'n' });
    expect(component.triageStatus).toBe('investigating');
    expect(component.triageNotes).toBe('n');
    component.handleEditFormOpened({ id: 4 });
    expect(component.triageStatus).toBe('new');
    expect(component.triageNotes).toBe('');
  });

  /**
   * @description Saving the triage updates status and notes of the event.
   * @input  triage { id: 3 }, status 'resolved', notes 'ok'; saveTriage()
   * @output putWithMeta('core/security_events/3', { status: 'resolved', notes: 'ok' }); modal closed; success alert
   */
  it('saves the triage', async () => {
    component.handleEditTriage({ id: 3 });
    component.triageStatus = 'resolved';
    component.triageNotes = 'ok';
    await component.saveTriage();
    expect((ctx.dataHandler as any).putWithMeta).toHaveBeenCalledWith('core/security_events/3', { status: 'resolved', notes: 'ok' });
    expect(component.triageItem).toBeNull();
    expect(ctx.alert.open).toHaveBeenCalledWith('security-events.saved_title', 'security-events.status_updated_message', 'success');
  });

  /**
   * @description Marking as false positive needs an extra confirmation.
   * @input  status 'false_positive'; confirm → false
   * @output confirm asked; nothing saved; modal stays open
   */
  it('asks before marking a false positive', async () => {
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    component.handleEditTriage({ id: 3 });
    component.triageStatus = 'false_positive';
    await component.saveTriage();
    expect(ctx.confirm.open).toHaveBeenCalledWith('security-events.mark_false_positive_confirm_title', 'security-events.mark_false_positive_confirm_message');
    expect((ctx.dataHandler as any).putWithMeta).not.toHaveBeenCalled();
    expect(component.triageItem).not.toBeNull();
  });

  /**
   * @description The modal cannot be closed while saving.
   * @input  triageSaving true → closeTriageModal(); false → closeTriageModal()
   * @output still open, then closed
   */
  it('keeps the triage modal open while saving', () => {
    component.handleEditTriage({ id: 3 });
    component.triageSaving = true;
    component.closeTriageModal();
    expect(component.triageItem).not.toBeNull();
    component.triageSaving = false;
    component.closeTriageModal();
    expect(component.triageItem).toBeNull();
  });

  /**
   * @description Only filter, report and export toolbar actions exist; the report needs core-security-view.
   * @input  toolbarButtons with granted []
   * @output actions toggleFilters, openGraphBuilder (showIf false), exportActiveTable
   */
  it('builds the toolbar', () => {
    ctx.permissions.granted = new Set();
    const buttons = component.toolbarButtons;
    expect(buttons.map(b => b.action)).toEqual(['toggleFilters', 'openGraphBuilder', 'exportActiveTable']);
    expect(buttons[1].showIf).toBeFalse();
  });

  /**
   * @description Chart day labels use the admin date locale.
   * @input  formatChartDayLabel('2026-03-04')
   * @output '4. 3.' (cs-CZ numeric day and month)
   */
  it('formats chart labels in the admin locale', () => {
    expect(component.formatChartDayLabel('2026-03-04')).toBe(new Date('2026-03-04T00:00:00').toLocaleDateString('cs-CZ', { day: 'numeric', month: 'numeric' }));
  });

  /**
   * @description The page renders.
   * @input  detectChanges() with empty stats
   * @output text contains 'security-events.table_header'
   */
  it('renders the page', fakeAsync(() => {
    answer();
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('security-events.table_header');
    discardPeriodicTasks();
  }));
  /**
   * @description Toolbar actions dispatch (filters, graph, export; unknown ignored); details
   *   open / close; edit and delete events go to the triage modal / reload.
   * @input handleToolbarAction each; handleViewDetails(row 5); handleCloseDetails; handleEditFormOpened; handleItemDeleted.
   * @output toggleFilters / openGraphBuilder / exportActiveTable called; details shown → hidden; triage item; refresh + stats.
   */
  it('dispatches toolbar, details and row events', () => {
    answer();
    const spies = ['toggleFilters', 'openGraphBuilder', 'exportActiveTable'].map(m => spyOn(component as any, m));
    ['toggleFilters', 'openGraphBuilder', 'exportActiveTable', 'nothing'].forEach(a => component.handleToolbarAction(a));
    spies.forEach(spy => expect(spy).toHaveBeenCalledTimes(1));

    (ctx.dataHandler as any).getOne.and.returnValue(of({ id: 5, event_type: 'login_failed' }));
    component.handleViewDetails({ id: 5 });
    expect([component.showDetails, component.selectedItemForDetails?.id]).toEqual([true, 5]);
    component.handleCloseDetails();
    expect([component.showDetails, component.selectedItemForDetails]).toEqual([false, null]);

    component.handleEditFormOpened({ id: 7, status: 'reviewed', notes: 'ok' });
    expect([component.triageItem.id, component.triageStatus, component.triageNotes]).toEqual([7, 'reviewed', 'ok']);
    const refresh = spyOn(component, 'refreshData');
    component.handleItemDeleted();
    expect(refresh).toHaveBeenCalled();
  });

  /**
   * @description Triage explanation fills the template with the row data and falls back for
   *   unknown types / missing values; no triage item → null.
   * @input Templates with every placeholder; row with ip / route / e-mail / user / occurrences; unknown type without data.
   * @output Filled text; fallback label + 'explain_unknown_*' / '?' texts; null.
   */
  it('explains the triaged event', () => {
    answer();
    ctx.i18n.getValue.and.callFake((key: string) => key.endsWith('_what') ? 'IP {ip} on {route} for {email} user {user_id} ×{occurrences}' : key);
    expect(component.triageExplanation).toBeNull();
    component.handleEditTriage({ id: 1, event_type: 'login_failed', ip_address: '1.2.3.4', route: 'api/login', context_data: { email: 'a@b.cz' }, user_id: 9, occurrences: 3 });
    expect(component.triageExplanation!.whatHappened).toBe('IP 1.2.3.4 on api/login for a@b.cz user 9 ×3');
    expect(component.triageStatus).toBe('new');

    component.handleEditTriage({ id: 2, event_type: 'unknown_type' });
    const info = component.triageExplanation!;
    expect(info.label).toBe('security-events.explain_fallback_label');
    expect(info.whatHappened).toBe('IP security-events.explain_unknown_ip on security-events.explain_unknown_endpoint for security-events.explain_unknown_account user security-events.explain_unknown ×?');
  });

  /**
   * @description Failed saves / loads stop the spinners: triage update error, retention load
   *   and save errors (value kept), purge error, response without retention keeps the value.
   * @input triage PUT error; settings GET error; PUT error; PUT {}; DELETE purge error.
   * @output triageSaving / settingsLoading / settingsSaving / purging false; retention unchanged.
   */
  it('recovers from failed settings, triage and purge requests', async () => {
    (ctx.dataHandler as any).get.and.callFake((url: string) => url.startsWith('core/security_events/stats') ? of([]) : throwError(() => new Error('x')));
    fixture.detectChanges();
    expect(component.settingsLoading).toBeFalse();

    component.handleEditTriage({ id: 1, status: 'new' });
    component.triageStatus = 'reviewed';
    (ctx.dataHandler as any).putWithMeta.and.returnValue(throwError(() => new Error('x')));
    await component.saveTriage();
    expect(component.triageSaving).toBeFalse();
    expect(component.triageItem).not.toBeNull();
    (ctx.dataHandler as any).put.and.returnValue(throwError(() => new Error('x')));

    component.retentionDays = 45;
    component.saveRetention();
    expect([component.settingsSaving, component.retentionDays]).toEqual([false, 45]);
    (ctx.dataHandler as any).put.and.returnValue(of({}));
    component.saveRetention();
    expect(component.retentionDays).toBe(45);

    ctx.confirm.open.and.resolveTo(true);
    (ctx.dataHandler as any).delete.and.returnValue(throwError(() => new Error('x')));
    await component.purgeOldEvents();
    expect(component.purging).toBeFalse();
    (ctx.dataHandler as any).delete.and.returnValue(of({}));
    await component.purgeOldEvents();
    expect(ctx.alert.open).toHaveBeenCalledWith('security-events.purge_done_title', 'security-events.purge_done_default_message', 'success');
  });

  /**
   * @description A row of an event always opens its detail (analysts read it first); the triage
   *   stays an action of the record next to Delete; the record stays open while the triage is
   *   shown and closing it closes both.
   * @input rendered page; openRecordView(event 3, already loaded); record 3 new, then reviewed;
   *   triage open; closeRecordView().
   * @output the detail of event 3 without a second load; actions edit (triage) only for a new
   *   event, edit + delete for a reviewed one; open with the triage; triage and detail closed.
   */
  it('opens an event as its detail with the triage as an action', () => {
    fixture.detectChanges();
    (component as any).openRecordView({ id: 3, event_type: 'scan_probe' });
    expect([component.showDetails, component.selectedItemForDetails.id]).toEqual([true, 3]);
    expect((ctx.dataHandler as any).getOne).not.toHaveBeenCalled();
    component.recordItem = { id: 3, status: 'new' };
    expect(component.recordActions.map(b => b.action)).toEqual(['edit']);
    component.recordItem = { id: 3, status: 'reviewed', deletable: true };
    expect(component.recordActions.map(b => b.action)).toEqual(['edit', 'delete']);
    component.triageItem = { id: 3 };
    expect((component as any).isRecordViewOpen()).toBeTrue();
    const closeTriage = spyOn(component, 'closeTriageModal').and.callThrough();
    component.showDetails = true;
    (component as any).closeRecordView();
    expect(closeTriage).toHaveBeenCalled();
    expect(component.showDetails).toBeFalse();
    expect(component.triageItem).toBeNull();
  });

  /**
   * @description The triage offers only the states the API allows: a new event the triage states
   *   without "Útok uzavřen", a confirmed attack only stays or is closed (with a hint that it is
   *   evidence), a closed attack keeps its state; the summary names the type, not its key.
   * @input handleEditTriage of a new event, a confirmed attack and a closed attack.
   * @output values new/reviewed/false_positive/confirmed_attack; confirmed_attack/attack_closed +
   *   hint triage_attack_hint; attack_closed + triage_closed_hint; triageTypeLabel event label.
   */
  it('offers the allowed states of the triage', () => {
    component.handleEditTriage({ id: 1, status: 'new', event_type: 'scan_probe' });
    expect(component.triageStatusOptions.map(o => o.value)).toEqual(['new', 'reviewed', 'false_positive', 'confirmed_attack']);
    expect(component.triageStatusHint).toBe('');
    expect(component.triageTypeLabel).toBe('security-events.event_scan_probe');
    component.handleEditTriage({ id: 2, status: 'confirmed_attack' });
    expect(component.triageStatusOptions.map(o => o.value)).toEqual(['confirmed_attack', 'attack_closed']);
    expect(component.triageStatusHint).toBe('security-events.triage_attack_hint');
    component.handleEditTriage({ id: 3, status: 'attack_closed' });
    expect(component.triageStatusOptions.map(o => o.value)).toEqual(['attack_closed']);
    expect(component.triageStatusHint).toBe('security-events.triage_closed_hint');
  });

  /**
   * @description The triage loads how many similar new events there are and offers to evaluate
   *   them the same way (not for "Nová" or the closing of an attack); the save sends the choice
   *   and names the count of the API; the open detail shows the saved event.
   * @input getWithMeta meta similar_new_count 4; status new → reviewed; the checkbox on; putWithMeta
   *   answers the reviewed event (deletable) and meta applied_to_similar 4; the detail of the event open.
   * @output get of core/security_events/7; canApplyToSimilar false for new, true for reviewed, false
   *   for attack_closed; body apply_to_similar true; alert triage_applied_similar_message; the detail
   *   and the record are the saved event; without the checkbox no apply_to_similar.
   */
  it('evaluates the similar events too', async () => {
    (ctx.dataHandler as any).getWithMeta.and.returnValue(of({ data: { id: 7 }, meta: { similar_new_count: 4 } }));
    component.recordItem = { id: 7, status: 'new' };
    component.showEventDetails({ id: 7, status: 'new', event_type: 'scan_probe' });
    component.handleEditTriage({ id: 7, status: 'new', event_type: 'scan_probe', ip_address: '1.2.3.4' });
    expect((ctx.dataHandler as any).getWithMeta).toHaveBeenCalledWith('core/security_events/7');
    expect(component.triageSimilarCount).toBe(4);
    expect(component.canApplyToSimilar).toBeFalse();
    component.triageStatus = 'attack_closed';
    expect(component.canApplyToSimilar).toBeFalse();
    component.triageStatus = 'reviewed';
    expect(component.canApplyToSimilar).toBeTrue();
    expect(component.triageApplySimilarLabel).toBe('security-events.triage_apply_similar');
    component.triageApplySimilar = true;
    const saved = { id: 7, status: 'reviewed', deletable: true, reviewed_by: { id: 1, full_name: 'Eva' } };
    (ctx.dataHandler as any).putWithMeta.and.returnValue(of({ data: saved, meta: { applied_to_similar: 4 } }));
    await component.saveTriage();
    expect((ctx.dataHandler as any).putWithMeta).toHaveBeenCalledWith('core/security_events/7', { status: 'reviewed', notes: '', apply_to_similar: true });
    expect(ctx.alert.open).toHaveBeenCalledWith('security-events.saved_title', 'security-events.triage_applied_similar_message', 'success');
    expect(component.recordItem).toBe(saved);
    expect([component.selectedItemForDetails.status, component.selectedItemForDetails.reviewed_label]).toEqual(['reviewed', 'Eva']);

    (ctx.dataHandler as any).putWithMeta.calls.reset();
    component.handleEditTriage({ id: 8, status: 'new' });
    component.triageStatus = 'reviewed';
    await component.saveTriage();
    expect((ctx.dataHandler as any).putWithMeta.calls.mostRecent().args[1]).toEqual({ status: 'reviewed', notes: '' });
  });

  /**
   * @description The note is limited to 1000 characters with a counter; the textarea has the limit.
   * @input triage open with notes 'abc'; rendered modal.
   * @output counter text of triage_notes_counter with 3 / 1000; textarea maxlength 1000.
   */
  it('limits the note of the triage', () => {
    ctx.i18n.getValue.and.callFake((key: string) => key.endsWith('triage_notes_counter') ? '{count} / {max}' : key);
    answer();
    fixture.detectChanges();
    component.handleEditTriage({ id: 1, status: 'new', notes: 'abc' });
    fixture.detectChanges();
    expect(component.triageNotesCounter).toBe('3 / 1000');
    const textarea: HTMLTextAreaElement = document.querySelector('#sec-triage-notes')!;
    expect(textarea.getAttribute('maxlength')).toBe('1000');
  });

  /**
   * @description The detail of an event: the explanation above the values, the readable account,
   *   evaluation and details; links to the account (with access to the Accounts page) and to all
   *   events of the IP, which filters the table and closes the detail.
   * @input showEventDetails of an event with user Eva (#5), reviewer Jan, context {email, attempts};
   *   granted core-administrators-view; rendered; showEventsFromIp('1.2.3.4').
   * @output user_label 'Eva (eva@x.cz)', reviewed_label 'Jan · …', context_text lines; the
   *   explanation and both links rendered; the account link to /admin/core/administrators?record=5;
   *   filters ip_address, detail closed, filter panel open, reload.
   */
  it('explains the event in its detail with links', () => {
    ctx.permissions.granted = new Set(['core-administrators-view']);
    answer();
    fixture.detectChanges();
    component.showEventDetails({
      id: 9, event_type: 'login_failed', ip_address: '1.2.3.4', user_id: 5, status: 'reviewed',
      user: { id: 5, full_name: 'Eva', user_email: 'eva@x.cz' },
      reviewed_by: { id: 1, full_name: 'Jan' }, reviewed_at: '2026-11-29T10:00:00Z',
      context_data: { email: 'eva@x.cz', attempts: 3 },
    });
    fixture.detectChanges();
    const view = component.selectedItemForDetails;
    expect(view.user_label).toBe('Eva (eva@x.cz)');
    expect(view.reviewed_label).toMatch(/^Jan · /);
    expect(view.context_text).toBe('email: eva@x.cz\nattempts: 3');
    expect(component.detailsExplanation?.label).toBe('security-events.event_login_failed');
    const links = Array.from(document.querySelectorAll('.sec-details-links .sec-link')) as HTMLElement[];
    expect(links.map(l => l.textContent!.trim())).toEqual(['security-events.link_open_account', 'security-events.link_ip_events']);
    expect(links[0].getAttribute('href')).toBe('/admin/core/administrators?record=5');
    expect(document.querySelector('.sec-details-before .sec-explanation')).not.toBeNull();

    links[1].click();
    expect(JSON.parse(component.filters['conditions'] as string)).toEqual([{ f: 'ip_address', o: 'eq', v: '1.2.3.4' }]);
    expect([component.showDetails, component.isFilterVisible, component.currentPage]).toEqual([false, true, 1]);
    expect(ctx.genericTable.invalidateEndpoint).toHaveBeenCalledWith('core/security_events');
  });

  /**
   * @description Without access to the Accounts page the detail has no account link.
   * @input no permission; an event with user_id 5.
   * @output only the link to the events of the IP.
   */
  it('hides the account link without access to the accounts', () => {
    ctx.permissions.granted = new Set();
    answer();
    fixture.detectChanges();
    component.showEventDetails({ id: 9, event_type: 'login_failed', ip_address: '1.2.3.4', user_id: 5 });
    fixture.detectChanges();
    const links = Array.from(document.querySelectorAll('.sec-details-links .sec-link')) as HTMLElement[];
    expect(links.map(l => l.textContent!.trim())).toEqual(['security-events.link_ip_events']);
  });

  /**
   * @description A shorter retention shows how many records go and saves only after the
   *   confirmation (the API then asks for the password); a cancelled confirmation or a failed
   *   count saves nothing; a longer one saves at once.
   * @input stored 90; granted core-security-delete; 30 → impact {deleted_count 12, kept_attacks 2},
   *   confirm true, then false; impact error; 180.
   * @output get impact?retention_days=30; confirm retention_impact_title with the confirm label;
   *   put {retention_days: 30} once; savedRetentionDays 30; no PUT after cancel / error; 180 without impact.
   */
  it('asks before a shorter retention', async () => {
    ctx.permissions.granted = new Set(['core-security-update', 'core-security-delete']);
    answer([], { id: 1, retention_days: 90 });
    fixture.detectChanges();
    expect(component.savedRetentionDays).toBe(90);
    (ctx.dataHandler as any).get.and.callFake((url: string) =>
      url.startsWith('core/security_settings/impact') ? of({ deleted_count: 12, kept_attacks: 2 }) : of([]));
    (ctx.dataHandler as any).put.and.returnValue(of({ retention_days: 30 }));
    ctx.i18n.getValue.and.callFake((key: string) => key.endsWith('retention_impact_message') ? '{count}/{days}/{attacks}' : key);

    ctx.confirm.open.and.resolveTo(false);
    component.retentionDays = 30;
    await component.saveRetention();
    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('core/security_settings/impact?retention_days=30');
    expect(ctx.confirm.open).toHaveBeenCalledWith('security-events.retention_impact_title', '12/30/2', { confirm: 'security-events.retention_impact_confirm' });
    expect((ctx.dataHandler as any).put).not.toHaveBeenCalled();

    ctx.confirm.open.and.resolveTo(true);
    await component.saveRetention();
    expect((ctx.dataHandler as any).put).toHaveBeenCalledOnceWith('core/security_settings', { retention_days: 30 });
    expect(component.savedRetentionDays).toBe(30);

    (ctx.dataHandler as any).put.calls.reset();
    component.savedRetentionDays = 90;
    (ctx.dataHandler as any).get.and.returnValue(throwError(() => new Error('x')));
    await component.saveRetention();
    expect((ctx.dataHandler as any).put).not.toHaveBeenCalled();

    (ctx.dataHandler as any).get.calls.reset();
    (ctx.dataHandler as any).put.and.returnValue(of({ retention_days: 180 }));
    component.retentionDays = 180;
    await component.saveRetention();
    expect((ctx.dataHandler as any).get).not.toHaveBeenCalled();
    expect((ctx.dataHandler as any).put).toHaveBeenCalledWith('core/security_settings', { retention_days: 180 });
  });

  /**
   * @description Without the delete permission a shorter period is not offered (only the stored
   *   one and longer, with a hint) and never saved; with it every period is offered, the stored
   *   one too when it is not in the list.
   * @input stored 30, granted only core-security-update; retentionDays 14 → saveRetention(); then
   *   granted core-security-delete and stored 45.
   * @output choices 30..365; hint retention_needs_delete_hint rendered; no impact GET, no PUT; then
   *   choices 7..365 with 45 in order.
   */
  it('offers a shorter retention only with the delete permission', async () => {
    ctx.permissions.granted = new Set(['core-security-update']);
    answer([], { id: 1, retention_days: 30 });
    fixture.detectChanges();
    expect(component.canShortenRetention).toBeFalse();
    expect(component.retentionChoices).toEqual([30, 60, 90, 180, 365]);
    expect(fixture.nativeElement.textContent).toContain('security-events.retention_needs_delete_hint');
    (ctx.dataHandler as any).get.calls.reset();
    component.retentionDays = 14;
    await component.saveRetention();
    expect((ctx.dataHandler as any).get).not.toHaveBeenCalled();
    expect((ctx.dataHandler as any).put).not.toHaveBeenCalled();

    ctx.permissions.granted = new Set(['core-security-update', 'core-security-delete']);
    component.savedRetentionDays = 45;
    expect(component.retentionChoices).toEqual([7, 14, 30, 45, 60, 90, 180, 365]);
  });

  /**
   * @description The retention card links the retention of the other personal data (Legal
   *   documents) for an account that may see it.
   * @input granted core-legal-config-view; rendered overview; then no permission.
   * @output a link to /admin/core/edit-legal?tab=retention; none without the permission.
   */
  it('links the retention of the legal documents', () => {
    ctx.permissions.granted = new Set(['core-legal-config-view']);
    answer();
    fixture.detectChanges();
    const link: HTMLAnchorElement | null = fixture.nativeElement.querySelector('a.sec-link[href^="/admin/core/edit-legal"]');
    expect(link?.getAttribute('href')).toBe('/admin/core/edit-legal?tab=retention');
    ctx.permissions.granted = new Set();
    expect(component.canViewLegalRetention).toBeFalse();
  });

  /**
   * @description The chart period: 7 / 14 / 30 days reload the chart (other values and the same
   *   period are ignored); with 30 days every fifth date is shown, counted from today; the days
   *   are local calendar days.
   * @input setStatsDays(30), (30), (5); showChartLabel of the last and the previous column;
   *   localDayKey(new Date(2026, 0, 2, 0, 30)).
   * @output stats?days=30 once; 30 chart days; statsDays stays 30; last shown, previous hidden;
   *   with 14 days every one shown; '2026-01-02'.
   */
  it('changes the period of the chart', fakeAsync(() => {
    answer();
    component.ngOnInit();
    (ctx.dataHandler as any).get.calls.reset();
    component.setStatsDays(30);
    component.setStatsDays(30);
    component.setStatsDays(5);
    expect((ctx.dataHandler as any).get.calls.allArgs()).toEqual([['core/security_events/stats?days=30']]);
    expect([component.statsDays, component.chartDays.length]).toEqual([30, 30]);
    expect([component.showChartLabel(29), component.showChartLabel(28), component.showChartLabel(24)]).toEqual([true, false, true]);
    component.setStatsDays(14);
    expect(component.showChartLabel(12)).toBeTrue();
    expect(component.chartRangeLabel(7)).toBe('security-events.chart_range_days');
    expect(SecurityEventsComponent.localDayKey(new Date(2026, 0, 2, 0, 30))).toBe('2026-01-02');
    discardPeriodicTasks();
  }));

  /**
   * @description The cross in the corner of the filter panel closes it (the page did not listen
   *   to the panel, so the cross did nothing).
   * @input rendered events tab with the filter panel open; click on .filter-form-close-btn.
   * @output isFilterVisible false; the panel without the class `active`.
   */
  it('closes the filter panel with its cross', () => {
    answer();
    fixture.detectChanges();
    component.toggleFilters();
    (component as any).cd.markForCheck();
    fixture.detectChanges();
    const panel: HTMLElement = fixture.nativeElement.querySelector('.filter-side-panel');
    expect(panel.classList).toContain('active');
    (panel.querySelector('.filter-form-close-btn') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(component.isFilterVisible).toBeFalse();
    expect(panel.classList).not.toContain('active');
  });
});
