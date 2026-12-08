/**
 * @file dashboard-trends.component.spec.ts
 * @path src/app/admin/components/dashboard/dashboard-trends.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of DashboardTrendsComponent: the request of the module and the period,
 *   the nodes in their sections (count, change, total / share, tablist), the line chart of the
 *   selected node with the previous period dashed (a replaceable Chart.js double), a click /
 *   the arrow keys switching the node and the address, the period switch loading again, the
 *   filter of the log area of a metric next to the period (narrowing only the chart), the node,
 *   the period and the filter taken from the address, the
 *   summary and the note of a short retention, the empty state.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles); a fake Chart constructor.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ActivatedRoute, Router, convertToParamMap } from '@angular/router';
import { of, throwError } from 'rxjs';

import { DashboardTrendsComponent, withAlpha } from './dashboard-trends.component';
import { TrendsData } from './dashboard.models';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

/** @description Chart.js double: remembers the last chart, its data and its options. */
class FakeChart {
  static created: FakeChart[] = [];
  canvas: HTMLCanvasElement;
  data: { labels: string[]; datasets: Array<Record<string, any>> };
  options: Record<string, any>;
  update = jasmine.createSpy('update');
  destroy = jasmine.createSpy('destroy');
  constructor(ctx: CanvasRenderingContext2D, config: { data: FakeChart['data']; options: Record<string, any> }) {
    this.canvas = ctx.canvas;
    this.data = config.data;
    this.options = config.options;
    FakeChart.created.push(this);
  }
}

describe('DashboardTrendsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<DashboardTrendsComponent>;
  let component: DashboardTrendsComponent;
  let navigate: jasmine.Spy;

  /** @description An answer of the API for a period. */
  function answer(range: '1m' | '3m' | '6m' | 'all' = '3m', area: string | null = null): TrendsData {
    const base = { total: null, kept_days: null, ratio: null, filter: null, filtered: null };
    // the whole history: by month from the first month with a record, nothing to compare with
    const all = range === 'all';
    return {
      module: 'core', today: '2026-12-07', range, days: all ? 646 : 91, bucket: all ? 'month' : 'week', compare: !all,
      from: all ? '2025-03-01' : '2026-09-08', to: '2026-12-07',
      previous_from: all ? null : '2026-06-09', previous_to: all ? null : '2026-09-07',
      labels: all ? ['2025-03-01', '2025-04-01', '2025-05-01'] : ['2026-09-08', '2026-09-15', '2026-09-22'],
      metrics: [
        { ...base, key: 'logins', group: 'access', tone: 'neutral', current: [4, 5, 3], previous: [3, 3, 4], current_sum: 12, previous_sum: 10 },
        { ...base, key: 'failed_logins', group: 'access', tone: 'up_bad', current: [1, 0, 4], previous: [1, 1, 0], current_sum: 5, previous_sum: 2 },
        {
          ...base, key: 'log_entries', group: 'data', tone: 'neutral', current: [9, 9, 9], previous: [8, 8, 8], current_sum: 27, previous_sum: 24,
          filter: { key: 'log_module', options: ['Auth', 'Role'], value: area },
          filtered: area ? { current: [1, 2, 0], previous: [0, 1, 0], current_sum: 3, previous_sum: 1 } : null,
        },
        { ...base, key: 'accounts', group: 'people', tone: 'neutral', current: [0, 1, 0], previous: [0, 0, 0], current_sum: 1, previous_sum: 0, total: 24 },
        { ...base, key: 'security_events', group: 'people', tone: 'up_bad', current: [2, 1, 0], previous: [1, 1, 1], current_sum: 3, previous_sum: 3, kept_days: 90, ratio: 64 },
      ],
    };
  }

  /** @description Creates the component with an address query. */
  async function create(query: Record<string, string> = {}): Promise<void> {
    ctx = createAdminTestContext();
    // the section of the core has its own labels of the metrics, sections and the area filter
    ctx.i18n.findValue.and.callFake((path: string) => (/^core-dashboard\.(group_|attention_|filter_log_module$|trend_(?!.*_ratio$))/.test(path) ? path : null));
    FakeChart.created = [];
    await TestBed.configureTestingModule({
      imports: [DashboardTrendsComponent],
      providers: [...ctx.providers, { provide: ActivatedRoute, useValue: { snapshot: { queryParamMap: convertToParamMap(query) } } }],
    }).compileComponents();
    navigate = spyOn(TestBed.inject(Router), 'navigate').and.returnValue(Promise.resolve(true));
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.callFake((url: string) =>
      of(answer((/range=(\w+)/.exec(url)?.[1] ?? '3m') as '3m', /filter_log_module=(\w+)/.exec(url)?.[1] ?? null)));
    fixture = TestBed.createComponent(DashboardTrendsComponent);
    component = fixture.componentInstance;
    component.chartLoader = () => Promise.resolve(FakeChart as any);
    fixture.componentRef.setInput('module', 'core');
    fixture.componentRef.setInput('section', 'core-dashboard');
    fixture.detectChanges();
    await fixture.whenStable();
  }

  /** @description Text contents of the elements of a selector. */
  function texts(selector: string): string[] {
    return Array.from(fixture.nativeElement.querySelectorAll(selector) as NodeListOf<HTMLElement>).map(el => el.textContent!.trim());
  }

  /**
   * @description The default period (3 months) is asked for; every metric is a tab with its count,
   *   change (↑ 20 %, a bad rise in red, "nové", "beze změny") and total; the first one is
   *   selected and drawn: this period and the previous one.
   * @input No address query; the answer of 4 metrics.
   * @output request …module=core&range=3m; section labels group_access, group_data, group_people;
   *   labels of the section; values 12, 5, 27, 1, 3; deltas "↑ 20 %", "↑ 150 %", "↑ 13 %",
   *   delta_new, delta_unavailable (security events kept 90 days < 2 × 91); no filter select for
   *   the sign-ins;
   *   failed_logins delta class bad; total_label on accounts and the share text on
   *   security_events; aria-selected on logins; one line chart: this period [4, 5, 3] solid, the
   *   previous one [3, 3, 4] dashed; loaded emitted.
   */
  it('shows the nodes and draws the first metric', async () => {
    await create();
    const loaded = jasmine.createSpy('loaded');
    component.loaded.subscribe(loaded);

    expect(ctx.dataHandler.getInBackground).toHaveBeenCalledWith('core/dashboard/trends?module=core&range=3m');
    expect(texts('.dtr-group-label')).toEqual(['core-dashboard.group_access', 'core-dashboard.group_data', 'core-dashboard.group_people']);
    expect(texts('.dtr-node-label')).toEqual(['core-dashboard.trend_logins', 'core-dashboard.trend_failed_logins', 'core-dashboard.trend_log_entries', 'core-dashboard.trend_accounts', 'core-dashboard.trend_security_events']);
    expect(texts('.dtr-node-value')).toEqual(['12', '5', '27', '1', '3']);
    expect(texts('.dtr-delta')).toEqual(['↑ 20 %', '↑ 150 %', '↑ 13 %', 'dashboard.delta_new', 'dashboard.delta_unavailable']);
    expect(fixture.nativeElement.querySelector('.dtr-select')).toBeNull();
    expect(fixture.nativeElement.querySelectorAll('.dtr-delta')[1].classList).toContain('dtr-delta--bad');
    expect(texts('.dtr-total')).toEqual(['dashboard.total_label', '64 %']);
    expect(fixture.nativeElement.querySelector('[role="tab"][aria-selected="true"]').id).toBe('dtr-tab-logins');
    expect(FakeChart.created.length).toBe(1);
    expect(FakeChart.created[0].data.datasets.map(d => [d['type'], d['data'], d['borderDash'] ?? null])).toEqual([['line', [4, 5, 3], null], ['line', [3, 3, 4], [5, 5]]]);

    component.load();
    await fixture.whenStable();
    expect(loaded).toHaveBeenCalled();
  });

  /**
   * @description A click on a node puts its metric into the same chart and into the address;
   *   ArrowRight moves to the next node, End to the last one (with the focus).
   * @input Click on failed_logins; ArrowRight; End.
   * @output chart data [1, 0, 4] updated (no new chart); navigate with metric failed_logins,
   *   range 3m (replaceUrl); then log_entries, then security_events selected and focused.
   */
  it('switches the node by a click and by the arrow keys', async () => {
    await create();
    (fixture.nativeElement.querySelector('#dtr-tab-failed_logins') as HTMLButtonElement).click();
    await fixture.whenStable();

    expect(FakeChart.created.length).toBe(1);
    expect(FakeChart.created[0].update).toHaveBeenCalled();
    expect(FakeChart.created[0].data.datasets[0]['data']).toEqual([1, 0, 4]);
    expect(navigate).toHaveBeenCalledWith([], jasmine.objectContaining({ queryParams: { metric: 'failed_logins', range: '3m', filter_log_module: null }, replaceUrl: true }));

    const tab = fixture.nativeElement.querySelector('#dtr-tab-failed_logins') as HTMLButtonElement;
    tab.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
    expect(component.selected!.key).toBe('log_entries');
    tab.dispatchEvent(new KeyboardEvent('keydown', { key: 'End', bubbles: true }));
    fixture.detectChanges();
    expect(component.selected!.key).toBe('security_events');
    expect(document.activeElement?.id).toBe('dtr-tab-security_events');
  });

  /**
   * @description The period switch asks for the data of the new period and keeps it in the
   *   address; the node and the period of the address are taken at the start.
   * @input Click on "6 měsíců"; then a new component with ?metric=accounts&range=1m.
   * @output request …&range=6m and navigate with range 6m; the second: request …&range=1m,
   *   accounts selected, aria-pressed on 1m.
   */
  it('switches the period and reads the address', async () => {
    await create();
    const buttons = fixture.nativeElement.querySelectorAll('.dtr-range') as NodeListOf<HTMLButtonElement>;
    buttons[2].click();
    expect(ctx.dataHandler.getInBackground).toHaveBeenCalledWith('core/dashboard/trends?module=core&range=6m');
    expect(navigate).toHaveBeenCalledWith([], jasmine.objectContaining({ queryParams: { metric: 'logins', range: '6m', filter_log_module: null } }));

    TestBed.resetTestingModule();
    await create({ metric: 'accounts', range: '1m' });
    expect(ctx.dataHandler.getInBackground).toHaveBeenCalledWith('core/dashboard/trends?module=core&range=1m');
    expect(component.selected!.key).toBe('accounts');
    expect(fixture.nativeElement.querySelector('.dtr-range[aria-pressed="true"]').textContent.trim()).toBe('dashboard.range_1m');
  });

  /**
   * @description The whole history ("Celé období"): asked for with range=all, by month with the
   *   years, no comparison anywhere - no change in the nodes, no previous line, no "compared"
   *   note - and a metric kept shorter than the history says the chart starts later.
   * @input Click the fourth period button; select security_events (kept 90 days < 646).
   * @output request …&range=all, aria-pressed on range_all; .dtr-delta all empty; the chart one
   *   dataset with the labels as months (monthName), title with bucket_month, period with the
   *   years (fullDate); tooltipTitle(0) = the long month; legend one item; summary
   *   chart_summary_single; security_events: note kept_days_note_all.
   */
  it('shows the whole history by month without a comparison', async () => {
    await create();
    (fixture.nativeElement.querySelectorAll('.dtr-range') as NodeListOf<HTMLButtonElement>)[3].click();
    fixture.detectChanges();
    await fixture.whenStable();
    expect(ctx.dataHandler.getInBackground).toHaveBeenCalledWith('core/dashboard/trends?module=core&range=all');
    expect(fixture.nativeElement.querySelector('.dtr-range[aria-pressed="true"]').textContent.trim()).toBe('dashboard.range_all');
    expect(texts('.dtr-delta').every(text => text === '')).toBeTrue();
    const chart = FakeChart.created[FakeChart.created.length - 1];
    expect(chart.data.datasets.length).toBe(1);
    expect(chart.data.labels).toEqual(['2025-03-01', '2025-04-01', '2025-05-01'].map(day => component.monthName(day)));
    expect(component.chartTitle).toContain('dashboard.bucket_month');
    expect(component.periodText).toBe(`${component.fullDate('2025-03-01')} – ${component.fullDate('2026-12-07')}`);
    expect(component.periodText).toContain('2025');
    expect(component.tooltipTitle(0)).toBe(component.monthName('2025-03-01', true));
    expect(fixture.nativeElement.querySelectorAll('.dtr-legend-item').length).toBe(1);
    expect(component.summary).toBe('dashboard.chart_summary_single');
    expect(fixture.nativeElement.querySelector('.dtr-note')).toBeNull();

    component.select('security_events');
    fixture.detectChanges();
    await fixture.whenStable();
    expect(fixture.nativeElement.querySelector('.dtr-note').textContent.trim()).toBe('dashboard.kept_days_note_all');
  });

  /**
   * @description The chart has a text summary; a metric kept shorter than the two periods shows
   *   the note; the tooltip of a week says "týden od".
   * @input Default; select security_events (kept_days 90 < 2 × 91).
   * @output summary = dashboard.chart_summary (placeholders replaced) on the canvas aria-label;
   *   no note for logins; security_events (kept 90 < 2 × 91 days - no comparison): note
   *   dashboard.kept_days_note, only this period in the chart and the legend, summary
   *   chart_summary_single, no "compared with the previous period" under the title; tooltipTitle(0) = dashboard.week_of.
   */
  it('describes the chart and warns about a short retention', async () => {
    await create();
    expect(fixture.nativeElement.querySelector('canvas').getAttribute('aria-label')).toBe('dashboard.chart_summary');
    expect(fixture.nativeElement.querySelector('.dtr-note')).toBeNull();

    component.select('security_events');
    fixture.detectChanges();
    await fixture.whenStable();
    expect(fixture.nativeElement.querySelector('.dtr-note').textContent.trim()).toBe('dashboard.kept_days_note');
    expect(FakeChart.created[0].data.datasets.length).toBe(1);
    expect(fixture.nativeElement.querySelectorAll('.dtr-legend-item').length).toBe(1);
    expect(component.summary).toBe('dashboard.chart_summary_single');
    expect(fixture.nativeElement.querySelector('.dtr-panel-sub').textContent).not.toContain('dashboard.compared_previous');
    expect(component.tooltipTitle(0)).toBe('dashboard.week_of');
  });

  /**
   * @description The filter is with the period in the head of the chart and only for a metric
   *   that has one: its values labelled like the log page; a choice asks again with
   *   `filter_log_module` (kept in the address), the chart draws the chosen part, the head says
   *   "Role: 3 z 27" and the node keeps the whole count; a metric without a filter shows the
   *   period only; "Vše" drops the filter; a filter of the address is used at the start.
   * @input log config; select log_entries; choose Role; select logins; back to log_entries and
   *   "Vše"; a new component with ?filter_log_module=Auth.
   * @output select options filter_all, module_auth, module_role next to the period buttons;
   *   request …&filter_log_module=Role; chart [1, 2, 0]; summary dashboard.filter_summary; title
   *   with module_role; node 27; logins: no select; then filter_log_module null in the address;
   *   the new one asks with Auth.
   */
  it('filters the chart of a metric by the log area next to the period', async () => {
    await create();
    fixture.componentRef.setInput('log', { endpoint: 'core/logs', section: 'core-logs', reportPermission: '', eventTypes: [], modules: [] });
    component.select('log_entries');
    fixture.detectChanges();
    const controls = fixture.nativeElement.querySelector('.dtr-panel-head .dtr-controls') as HTMLElement;
    const select = controls.querySelector('.dtr-select') as HTMLSelectElement;
    expect(controls.querySelectorAll('.dtr-range').length).toBe(4);
    expect(Array.from(select.options).map(o => o.textContent!.trim())).toEqual(['dashboard.filter_all', 'core-logs.module_auth', 'core-logs.module_role']);

    select.value = 'Role';
    select.dispatchEvent(new Event('change'));
    fixture.detectChanges();
    await fixture.whenStable();
    expect(ctx.dataHandler.getInBackground).toHaveBeenCalledWith('core/dashboard/trends?module=core&range=3m&filter_log_module=Role');
    expect(navigate).toHaveBeenCalledWith([], jasmine.objectContaining({ queryParams: jasmine.objectContaining({ filter_log_module: 'Role' }) }));
    expect(FakeChart.created[FakeChart.created.length - 1].data.datasets[0]['data']).toEqual([1, 2, 0]);
    expect(fixture.nativeElement.querySelector('.dtr-part').textContent.trim()).toBe('dashboard.filter_summary');
    expect(component.chartTitle).toContain('core-logs.module_role');
    expect(fixture.nativeElement.querySelector('#dtr-tab-log_entries .dtr-node-value').textContent.trim()).toBe('27');

    component.select('logins');
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.dtr-select')).toBeNull();

    component.select('log_entries');
    component.setFilter('log_module', '');
    expect(navigate).toHaveBeenCalledWith([], jasmine.objectContaining({ queryParams: jasmine.objectContaining({ filter_log_module: null }) }));

    TestBed.resetTestingModule();
    await create({ filter_log_module: 'Auth' });
    expect(ctx.dataHandler.getInBackground).toHaveBeenCalledWith('core/dashboard/trends?module=core&range=3m&filter_log_module=Auth');
  });

  /**
   * @description A reload of the dashboard (`reload`) is quiet: the chart is not dimmed and
   *   changes without animation; a failed reload keeps the chart, says the figures may be older
   *   and tells the dashboard (loaded false); another input (the log) loads nothing.
   * @input reload 1 (answer), reload 2 (failure), log set.
   * @output loading false, update('none'), loaded true; then .dtr-stale data_stale and loaded
   *   false; no request for the log.
   */
  it('reloads quietly and tells about a failed reload', async () => {
    await create();
    const loaded: boolean[] = [];
    component.loaded.subscribe(ok => loaded.push(ok));
    fixture.componentRef.setInput('reload', 1);
    expect(component.loading).toBeFalse();
    fixture.detectChanges();
    await fixture.whenStable();
    expect(FakeChart.created[0].update).toHaveBeenCalledWith('none');

    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(throwError(() => new Error('offline')));
    fixture.componentRef.setInput('reload', 2);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.dtr-stale').textContent.trim()).toBe('dashboard.data_stale');
    expect(loaded).toEqual([true, false]);

    const calls = (ctx.dataHandler.getInBackground as jasmine.Spy).calls.count();
    fixture.componentRef.setInput('log', { endpoint: 'core/logs', section: 'core-logs', reportPermission: '', eventTypes: [], modules: [] });
    fixture.detectChanges();
    expect((ctx.dataHandler.getInBackground as jasmine.Spy).calls.count()).toBe(calls);
  });

  /**
   * @description The area under the line takes the colour of the token with transparency; a
   *   value that is not #rrggbb stays as it is.
   * @input withAlpha('#18181b', 0.08); withAlpha('rgb(1, 2, 3)', 0.5).
   * @output 'rgba(24, 24, 27, 0.08)'; 'rgb(1, 2, 3)'.
   */
  it('makes the area colour from the token', () => {
    expect(withAlpha('#18181b', 0.08)).toBe('rgba(24, 24, 27, 0.08)');
    expect(withAlpha('rgb(1, 2, 3)', 0.5)).toBe('rgb(1, 2, 3)');
  });

  /**
   * @description No metric for the user = an explanation instead of the nodes and no chart.
   * @input API answers metrics [].
   * @output p.dtr-empty dashboard.trends_empty; no tab; no chart.
   */
  it('explains an empty dashboard', async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [DashboardTrendsComponent], providers: ctx.providers }).compileComponents();
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(of({ ...answer(), metrics: [] }));
    FakeChart.created = [];
    fixture = TestBed.createComponent(DashboardTrendsComponent);
    fixture.componentInstance.chartLoader = () => Promise.resolve(FakeChart as any);
    fixture.componentRef.setInput('module', 'core');
    fixture.componentRef.setInput('section', 'core-dashboard');
    fixture.detectChanges();
    await fixture.whenStable();

    expect(fixture.nativeElement.querySelector('.dtr-empty').textContent.trim()).toBe('dashboard.trends_empty');
    expect(fixture.nativeElement.querySelector('[role="tab"]')).toBeNull();
    expect(FakeChart.created.length).toBe(0);
  });
  /**
   * @description A money metric (the e-shop) shows its values as amounts - the node, the axis,
   *   the tooltip and the summary; its label falls back to the shared one when the section of
   *   the dashboard has none.
   * @input Section shop-dashboard (no own labels); revenue 300.5 EUR vs 80 (money).
   * @output node value = the amount 301 €; label dashboard.trend_revenue; axisLabel(1000),
   *   tooltipLabel('X', 100.5), the tick and the tooltip callbacks of the chart in EUR; without a
   *   metric the axis shows a plain number.
   */
  it('shows money metrics as amounts', async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [DashboardTrendsComponent], providers: ctx.providers }).compileComponents();
    const revenue = {
      key: 'revenue', group: 'sales', tone: 'up_good' as const, unit: 'money' as const, currency: 'EUR', current: [100.5, 0, 200], previous: [80, 0, 0],
      current_sum: 300.5, previous_sum: 80, total: null, kept_days: null, ratio: null, filter: null, filtered: null,
    };
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(of({ ...answer(), module: 'shop', metrics: [revenue] }));
    FakeChart.created = [];
    fixture = TestBed.createComponent(DashboardTrendsComponent);
    component = fixture.componentInstance;
    component.chartLoader = () => Promise.resolve(FakeChart as any);
    fixture.componentRef.setInput('module', 'shop');
    fixture.componentRef.setInput('section', 'shop-dashboard');
    fixture.detectChanges();
    await fixture.whenStable();

    const eur = (value: number) => new Intl.NumberFormat('cs-CZ', { style: 'currency', currency: 'EUR', maximumFractionDigits: 0 }).format(value);
    expect(texts('.dtr-node-value')).toEqual([eur(300.5)]);
    expect(texts('.dtr-node-label')).toEqual(['dashboard.trend_revenue']);
    expect(component.axisLabel(1000)).toBe(eur(1000));
    expect(component.tooltipLabel('X', 100.5)).toBe(`X: ${eur(100.5)}`);
    expect(component.formatValue(revenue, 80)).toBe(eur(80));
    expect(FakeChart.created[0].data.datasets[0]['data']).toEqual([100.5, 0, 200]);
    // the axis and the tooltip of the chart itself (Chart.js calls them)
    const options = FakeChart.created[0].options;
    expect(options['scales'].y.ticks.callback(5000)).toBe(eur(5000));
    expect(options['plugins'].tooltip.callbacks.label({ dataset: { label: 'Toto období' }, parsed: { y: 120 } })).toBe(`Toto období: ${eur(120)}`);
    expect(options['plugins'].tooltip.callbacks.label({ dataset: {}, parsed: { y: 1 } })).toBe(`: ${eur(1)}`);
    // without a metric a plain number
    component.data = null;
    expect(component.axisLabel(1500)).toBe(new Intl.NumberFormat('cs-CZ').format(1500));
  });
  /**
   * @description A section of four and more nodes takes the whole row; on a phone the nodes of a
   *   section are in up to three columns (four in two rows of two).
   * @input phoneColumns() of sections with 1-6 metrics; the answer of the core (sections of 2, 1
   *   and 2 nodes).
   * @output 1, 2, 3, 2, 3, 3; no .dtr-group--wide in the core answer, each section with its
   *   number of nodes (--dtr-n 2, 1, 2 - its share of a row); one wide with four metrics.
   */
  it('lays out wide sections', async () => {
    await create();
    const group = (count: number) => ({ key: 'g', metrics: Array.from({ length: count }, () => answer().metrics[0]) });
    expect([1, 2, 3, 4, 5, 6].map(n => component.phoneColumns(group(n)))).toEqual([1, 2, 3, 2, 3, 3]);
    expect(fixture.nativeElement.querySelector('.dtr-group--wide')).toBeNull();
    expect(Array.from(fixture.nativeElement.querySelectorAll('.dtr-group') as NodeListOf<HTMLElement>).map(el => el.style.getPropertyValue('--dtr-n'))).toEqual(['2', '1', '2']);

    const data = answer();
    data.metrics = data.metrics.map(m => ({ ...m, group: 'sales' }));
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(of(data));
    component.load();
    fixture.detectChanges();
    await fixture.whenStable();
    expect(fixture.nativeElement.querySelectorAll('.dtr-group--wide').length).toBe(1);
  });
});
