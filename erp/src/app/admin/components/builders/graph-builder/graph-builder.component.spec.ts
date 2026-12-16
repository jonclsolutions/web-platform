/**
 * @file graph-builder.component.spec.ts
 * @path src/app/admin/components/builders/graph-builder/graph-builder.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of GraphBuilderComponent – the report / chart popup of the admin tables.
 *   The chart rendering itself (Chart.js on canvas) is not tested; the tests cover the data the
 *   charts are built from: request parameters (only the chosen columns; generated at once on
 *   opening for the whole period, later on request), distribution counts and "other" folding, translated values, value filters kept
 *   over a new generation, metric sum/avg trends with every bucket of the period (empty = 0),
 *   time granularity, column selection, out-of-date report, empty period, texts, PDF and audit.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (DataHandler spy, auth stub, i18n stub), ScrollLockService (spy)
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { jsPDF } from 'jspdf';  // same module instance as the component's dynamic import
import { SimpleChange } from '@angular/core';
import { of, throwError } from 'rxjs';

import { GraphBuilderComponent, shortenChartLabel } from './graph-builder.component';
import { ScrollLockService } from '../../../../core/services/scroll-lock.service';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';


describe('GraphBuilderComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<GraphBuilderComponent>;
  let component: GraphBuilderComponent;
  let scrollLock: jasmine.SpyObj<ScrollLockService>;

  const columns: any[] = [
    { key: 'status', label: 'Status', aggregation: 'count' },
    { key: 'price', label: 'Price', aggregation: 'sum' },
    { key: 'score', label: 'Score', aggregation: 'avg' }
  ];
  const rows = [
    { created_at: '2026-01-05', status: 'open', price: 10, score: 2 },
    { created_at: '2026-01-05', status: 'open', price: 5, score: 4 },
    { created_at: '2026-01-20', status: 'closed', price: 1, score: 6 },
    { created_at: '2026-01-20', status: '', price: 'x', score: 8 }
  ];

  const setColumns = (cols = columns) => {
    component.columns = cols;
    component.ngOnChanges({ columns: new SimpleChange(undefined, cols, true) });
  };
  const generate = async (data: any[] = rows) => {
    (ctx.dataHandler as any).getCollection.and.returnValue(of(data));
    await component.generateReport();
  };
  const section = (kind: string, key?: string): any =>
    component.reportSections.find(s => s.kind === kind && (!key || (s.section as any).columnKey === key))?.section;

  beforeEach(async () => {
    ctx = createAdminTestContext();
    scrollLock = jasmine.createSpyObj<ScrollLockService>('ScrollLockService', ['lock', 'unlock']);
    await TestBed.configureTestingModule({
      imports: [GraphBuilderComponent],
      providers: [...ctx.providers, { provide: ScrollLockService, useValue: scrollLock }]
    }).compileComponents();
    fixture = TestBed.createComponent(GraphBuilderComponent);
    component = fixture.componentInstance;
    component.apiEndpoint = 'core/orders';
    component.tableCaption = 'Orders';
  });

  /**
   * @description New columns are all selected; count columns default to bar, metrics to line.
   * @input  columns status (count), price (sum), score (avg)
   * @output selected {status, price, score}; columnChartModes status 'bar'; metricChartModes price/score 'line'
   */
  it('selects every column with default chart modes', () => {
    setColumns();
    expect([...component.selectedColumnKeys]).toEqual(['status', 'price', 'score']);
    expect(component.columnChartModes.get('status')).toBe('bar');
    expect(component.metricChartModes.get('price')).toBe('line');
  });

  /**
   * @description The same column set passed again keeps the user's choices.
   * @input  deselect 'price'; ngOnChanges with an equal key set (not first change)
   * @output 'price' stays deselected
   */
  it('keeps the selection when the same columns arrive again', () => {
    setColumns();
    component.toggleColumn('price', { target: { checked: false } } as any);
    component.ngOnChanges({ columns: new SimpleChange(columns, [...columns], false) });
    expect(component.isColumnSelected('price')).toBeFalse();
  });

  /**
   * @description Opening the window (its frame) locks scroll, sets the default date label and
   *   generates the report at once for the whole period with every column.
   * @input  render with dateFieldLabel ''
   * @output scrollLock.lock(); dateFieldLabel 'graph-builder.default_date_field_label';
   *   getCollection('core/orders', { fields 'status,price,score', no date_from / date_to });
   *   report generated for "all", not out of date.
   */
  it('opening generates the report for the whole period', async () => {
    setColumns();
    (ctx.dataHandler as any).getCollection.and.returnValue(of(rows));
    fixture.detectChanges();
    await fixture.whenStable();
    expect(scrollLock.lock).toHaveBeenCalled();
    expect(component.dateFieldLabel).toBe('graph-builder.default_date_field_label');
    const [url, params] = (ctx.dataHandler as any).getCollection.calls.mostRecent().args;
    expect(url).toBe('core/orders');
    expect(params.fields).toBe('status,price,score');
    expect(params.date_from).toBeUndefined();
    expect(params.date_to).toBeUndefined();
    expect(component.reportGenerated).toBeTrue();
    expect(component.periodLabel).toBe('graph-builder.period_all');
    expect(component.isStale).toBeFalse();
  });

  /**
   * @description A report that could not be loaded leaves the empty state; the settings panel
   *   has its generate button; no "filter active" badge before values exist, the value panel
   *   explains it.
   * @input  render with getCollection failing; open the value panel of 'status'.
   * @output empty state text; .graph-sidebar-generate; no badge; values_after_generate text.
   */
  it('shows the empty state before a report exists', async () => {
    setColumns();
    (ctx.dataHandler as any).getCollection.and.returnValue(throwError(() => new Error('x')));
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    expect(component.reportGenerated).toBeFalse();
    expect(fixture.nativeElement.querySelector('.graph-empty-state')?.textContent.trim()).toBe('graph-builder.empty_state_text');
    expect(fixture.nativeElement.querySelector('.graph-sidebar-footer .graph-sidebar-generate')).not.toBeNull();
    // no values yet: no "filter active" badge, the value panel says when they come
    expect(fixture.nativeElement.querySelector('.graph-value-filter-active-badge')).toBeNull();
    expect(component.isValueFilterActive('status')).toBeFalse();
    component.toggleValueFilterPanel('status');
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.graph-value-filter-empty')?.textContent.trim()).toBe('graph-builder.values_after_generate');
  });

  /**
   * @description The report loads the rows of the chosen columns only, sorted by the date field,
   *   with the date range.
   * @input  dateFrom '2026-01-01', dateTo '2026-01-31'; 'score' deselected; generateReport()
   * @output getCollection('core/orders', { no_pagination: 'true', export: 'report', fields:
   *   'status,price', sort_by: 'created_at', sort_direction: 'asc', date_from, date_to })
   */
  it('requests the chosen columns with the date range', async () => {
    setColumns();
    component.toggleColumn('score', { target: { checked: false } } as any);
    component.dateFrom = '2026-01-01';
    component.dateTo = '2026-01-31';
    await generate();
    expect((ctx.dataHandler as any).getCollection).toHaveBeenCalledWith('core/orders', {
      no_pagination: 'true', export: 'report', fields: 'status,price', sort_by: 'created_at', sort_direction: 'asc', date_from: '2026-01-01', date_to: '2026-01-31'
    });
    expect(component.reportGenerated).toBeTrue();
    expect(component.lastRowCount).toBe(4);
  });

  /**
   * @description A distribution counts each value (empty = "unfilled"), most frequent first.
   * @input  statuses open, open, closed, ''
   * @output labels ['open (2×)', 'closed (1×)', 'graph-builder.unfilled_value_label (1×)'], values [2, 1, 1]
   */
  it('counts values for a distribution chart', async () => {
    setColumns();
    await generate();
    const s = section('distribution', 'status');
    expect(s.values).toEqual([2, 1, 1]);
    expect(s.labels[0]).toBe('open (2×)');
    expect(s.labels).toContain('graph-builder.unfilled_value_label (1×)');
  });

  /**
   * @description More than 12 categories: the 11 biggest are kept, the rest is summed as "other".
   * @input  15 distinct statuses, one row each
   * @output 12 slices; last label 'graph-builder.other_category_label (4×)'
   */
  it('folds small categories into "other"', async () => {
    setColumns([columns[0]]);
    await generate(Array.from({ length: 15 }, (_, i) => ({ created_at: '2026-01-01', status: `s${i}` })));
    const s = section('distribution', 'status');
    expect(s.values.length).toBe(12);
    expect(s.labels[11]).toBe('graph-builder.other_category_label (4×)');
  });

  /**
   * @description Values the user unchecks disappear from the chart.
   * @input  toggleColumnValue('status', 'open', unchecked)
   * @output distribution values [1, 1]; isAllColumnValuesSelected false; toggleAllColumnValues → all again
   */
  it('filters chart values', async () => {
    setColumns();
    await generate();
    component.toggleColumnValue('status', 'open', { target: { checked: false } } as any);
    expect(section('distribution', 'status').values).toEqual([1, 1]);
    expect(component.isAllColumnValuesSelected('status')).toBeFalse();
    component.toggleAllColumnValues('status');
    expect(component.isAllColumnValuesSelected('status')).toBeTrue();
  });

  /**
   * @description Metric trends sum or average per time bucket; non-numbers are ignored; EVERY
   *   day of the range is on the axis - the days without records are 0, never skipped.
   * @input  rows above (5. 1. and 20. 1. → 16 daily buckets)
   * @output 16 buckets; price sum 15 … 0 … 1; score avg 3 … 7; overall trend 2, fourteen 0, 2
   */
  it('sums and averages metrics per bucket, empty days as 0', async () => {
    setColumns();
    await generate();
    const zeros = Array(14).fill(0);
    expect(section('metricTrend', 'price').values).toEqual([15, ...zeros, 1]);
    expect(section('metricTrend', 'score').values).toEqual([3, ...zeros, 7]);
    expect(section('overallTrend').values).toEqual([2, ...zeros, 2]);
    expect(section('overallTrend').labels.length).toBe(16);
    expect(component.trendGranularityLabel).toBe('graph-builder.granularity_day');
  });

  /**
   * @description The chosen period decides the axis even where it has no data; weeks are
   *   labelled "from <date>" (not like a day).
   * @input  dateFrom 2026-01-01, dateTo 2026-03-31 (90 days → weekly), rows of 5. 1. only.
   * @output 14 weekly buckets from Monday 29. 12. 2025 to 30. 3. 2026; labels from bucket_week_label;
   *   overall trend 1 in the second week, 0 elsewhere.
   */
  it('covers the whole chosen period', async () => {
    ctx.i18n.getValue.and.callFake((path: string) => path === 'graph-builder.bucket_week_label' ? 'od {date}' : path);
    setColumns([columns[0]]);
    component.dateFrom = '2026-01-01';
    component.dateTo = '2026-03-31';
    await generate([{ created_at: '2026-01-05T10:00:00', status: 'open' }]);
    const overall = section('overallTrend');
    expect(component.trendGranularityLabel).toBe('graph-builder.granularity_week');
    expect(overall.labels.length).toBe(14);
    expect(overall.labels[0]).toMatch(/^od 29/);
    expect(overall.values.reduce((a: number, b: number) => a + b, 0)).toBe(1);
    expect(overall.values[1]).toBe(1);
  });

  /**
   * @description Longer ranges use weekly (≤ 180 days) and monthly buckets.
   * @input  rows spanning 100 days, then 400 days
   * @output granularity labels week, then month
   */
  it('chooses week and month granularity for longer ranges', async () => {
    setColumns([columns[0]]);
    await generate([{ created_at: '2026-01-01', status: 'a' }, { created_at: '2026-04-11', status: 'a' }]);
    expect(component.trendGranularityLabel).toBe('graph-builder.granularity_week');
    await generate([{ created_at: '2025-01-01', status: 'a' }, { created_at: '2026-02-05', status: 'a' }]);
    expect(component.trendGranularityLabel).toBe('graph-builder.granularity_month');
  });

  /**
   * @description Count columns in "trend" mode become one series per value over time.
   * @input  setColumnChartMode('status', 'trend')
   * @output categoryTrend section with series 'open' 2 on the first day, 'closed' 1 on the
   *   last, 0 between
   */
  it('builds a category trend in trend mode', async () => {
    setColumns();
    await generate();
    component.setColumnChartMode('status', 'trend');
    const s = section('categoryTrend', 'status');
    const open = s.series.find((x: any) => x.label === 'open').values;
    const closed = s.series.find((x: any) => x.label === 'closed').values;
    expect([open[0], open[15], closed[0], closed[15]]).toEqual([2, 0, 0, 1]);
    expect(open.slice(1, 15).every((v: number) => v === 0)).toBeTrue();
  });

  /**
   * @description Deselected columns and the disabled overall trend are left out.
   * @input  deselect 'price'; toggleShowOverallTrend(unchecked)
   * @output no metricTrend 'price', no overallTrend
   */
  it('omits deselected columns and the overall trend', async () => {
    setColumns();
    await generate();
    component.toggleColumn('price', { target: { checked: false } } as any);
    component.toggleShowOverallTrend({ target: { checked: false } } as any);
    expect(section('metricTrend', 'price')).toBeUndefined();
    expect(section('overallTrend')).toBeUndefined();
  });

  /**
   * @description Nothing is generated without a selected column.
   * @input  toggleSelectAllColumns() (all → none); generateReport()
   * @output canGenerate false; getCollection not called
   */
  it('cannot generate without columns', async () => {
    setColumns();
    component.toggleSelectAllColumns();
    expect(component.canGenerate).toBeFalse();
    await component.generateReport();
    expect((ctx.dataHandler as any).getCollection).not.toHaveBeenCalled();
  });

  /**
   * @description Every generated report is audited by the server: the data is loaded with
   *   `export=report`; the browser writes no log.
   * @input  generateReport() for 4 rows
   * @output getCollection('core/orders', {…, export 'report'}); no POST
   */
  it('loads the report data with export=report (logged by the server)', async () => {
    setColumns();
    await generate();
    const [url, params] = (ctx.dataHandler as any).getCollection.calls.mostRecent().args;
    expect(url).toBe('core/orders');
    expect(params.export).toBe('report');
    expect((ctx.dataHandler as any).post).not.toHaveBeenCalled();
  });

  /**
   * @description The period label shows the generated range or "all".
   * @input  no dates; then dateFrom only
   * @output 'graph-builder.period_all'; '1. 1. 2026 – graph-builder.period_end_fallback' (date of the admin language)
   */
  it('periodLabel describes the generated range', async () => {
    setColumns();
    await generate();
    expect(component.periodLabel).toBe('graph-builder.period_all');
    component.dateFrom = '2026-01-01';
    await generate();
    expect(component.periodLabel).toBe('1. 1. 2026 – graph-builder.period_end_fallback');
  });

  /**
   * @description Section titles use the translated templates.
   * @input  title_distribution 'Distribution {label}'
   * @output 'Distribution Status'
   */
  it('builds section titles', async () => {
    ctx.i18n.getValue.and.callFake((p: string) => (p === 'graph-builder.title_distribution' ? 'Distribution {label}' : p));
    setColumns();
    await generate();
    const descriptor = component.reportSections.find(s => s.kind === 'distribution')!;
    expect(component.sectionTitle(descriptor)).toBe('Distribution Status');
  });

  /**
   * @description The window is the full-screen frame with the title and the actions in its
   *   header; the close button closes it, but not during a PDF export (also Escape does
   *   nothing then); destroy unlocks scroll.
   * @input  tableCaption 'Users'; render; close button; isExportingPdf true → onClose(), Escape; destroy
   * @output size full, flush body; title 'graph-builder.report_title_prefix — Users'; header
   *   generate + PDF buttons; closed emitted once; scrollLock.unlock() called
   */
  it('closing rules and scroll unlock', () => {
    setColumns();
    (ctx.dataHandler as any).getCollection.and.returnValue(of([]));
    fixture.componentRef.setInput('tableCaption', 'Users');
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    expect((el.querySelector('.am-card') as HTMLElement).dataset['size']).toBe('full');
    expect(el.querySelector('.am-body')!.classList).toContain('am-body--flush');
    expect(el.querySelector('.am-title')!.textContent!.trim()).toBe('graph-builder.report_title_prefix — Users');
    expect(el.querySelectorAll('.am-header-actions .am-btn').length).toBe(2);

    let closed = 0;
    component.closed.subscribe(() => closed++);
    (el.querySelector('.am-close') as HTMLElement).click();
    component.isExportingPdf = true;
    component.onClose();
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    fixture.destroy();
    expect(closed).toBe(1);
    expect(scrollLock.unlock).toHaveBeenCalled();
  });
  /** Renders the popup and waits until Chart.js drew every section. */
  const renderAll = async () => {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    await (component as any).renderCharts();
    (component as any).chartInstances.forEach((chart: any) => chart.draw());
  };

  /**
   * @description Every section kind is drawn with Chart.js: bar / pie (outside labels plugin) /
   *   doughnut / radar / polarArea distributions, category trend, metric bar + line, overall trend.
   * @input status in each distribution mode, status2 as trend, price as bar metric; rendered popup.
   * @output One chart per section with the matching type; pie gets the outsideLabels plugin and padding;
   *   charts destroyed and recreated on the next render and on destroy.
   */
  it('draws every section with Chart.js', async () => {
    const cols: any[] = [
      ...['bar', 'pie', 'doughnut', 'radar', 'polarArea'].map(mode => ({ key: `s_${mode}`, label: mode, aggregation: 'count', mode })),
      { key: 'status', label: 'Status', aggregation: 'count', mode: 'trend' },
      { key: 'price', label: 'Price', aggregation: 'sum' },
      { key: 'score', label: 'Score', aggregation: 'avg' }
    ];
    setColumns(cols);
    cols.filter(c => c.mode).forEach(c => component.setColumnChartMode(c.key, c.mode));
    component.setMetricChartMode('price', 'bar');
    const data = rows.map(r => ({ ...r, s_bar: r.status, s_pie: r.status, s_doughnut: r.status, s_radar: r.status, s_polarArea: r.status }));
    await generate(data);
    await renderAll();

    const charts = (component as any).chartInstances as any[];
    expect(charts.map(c => c.config.type)).toEqual(['bar', 'pie', 'doughnut', 'radar', 'polarArea', 'line', 'bar', 'line', 'line']);
    const pie = charts[1];
    expect(pie.config.options.plugins.outsideLabels.enabled).toBeTrue();
    expect(pie.config.plugins.map((pl: any) => pl.id)).toEqual(['outsideLabels']);
    expect(charts[4].config.data.datasets[0].backgroundColor[0]).toMatch(/^rgba\(/);
    expect(charts[3].config.options.scales.r).toBeDefined();
    expect(charts[0].config.options.scales.y.beginAtZero).toBeTrue();

    const destroy = spyOn(charts[0], 'destroy').and.callThrough();
    await (component as any).renderCharts();
    expect(destroy).toHaveBeenCalled();
    component.ngOnDestroy();
    expect((component as any).chartInstances.length).toBe(0);
  });

  /**
   * @description Sidebar actions rebuild the generated report: column toggle / select-all,
   *   chart modes, overall trend, value filter panel and its select-all.
   * @input Generated report; each toggle once.
   * @output Sections / selection follow; panel open state; values deselected → summary meta line.
   */
  it('rebuilds the report from the sidebar settings', async () => {
    setColumns();
    await generate();
    component.toggleColumn('price', { target: { checked: false } } as any);
    expect(component.reportSections.some(s => s.kind === 'metricTrend' && (s.section as any).columnKey === 'price')).toBeFalse();
    expect(component.isAllColumnsSelected).toBeFalse();
    component.toggleSelectAllColumns();
    expect(component.isAllColumnsSelected).toBeTrue();
    component.toggleSelectAllColumns();
    expect(component.selectedColumnKeys.size).toBe(0);
    expect(component.selectedColumnSummary).toBe('—');
    component.toggleSelectAllColumns();
    component.toggleColumn('price', { target: { checked: true } } as any);

    component.toggleShowOverallTrend({ target: { checked: false } } as any);
    expect(component.reportSections.some(s => s.kind === 'overallTrend')).toBeFalse();

    expect(component.isValueFilterExpanded('status')).toBeFalse();
    component.toggleValueFilterPanel('status');
    expect(component.isValueFilterExpanded('status')).toBeTrue();
    component.toggleValueFilterPanel('status');
    expect(component.isValueFilterExpanded('status')).toBeFalse();

    expect(component.isAllColumnValuesSelected('status')).toBeTrue();
    component.toggleAllColumnValues('status');
    expect(component.isAllColumnValuesSelected('status')).toBeFalse();
    expect(component.reportMetaLines.some(l => l.startsWith('graph-builder.meta_excluded_values'))).toBeTrue();
    component.toggleAllColumnValues('status');
    expect(component.isAllColumnValuesSelected('status')).toBeTrue();
    expect(component.isAllColumnValuesSelected('nope')).toBeFalse();
    expect(component.isColumnValueSelected('nope', 'x')).toBeTrue();
    component.toggleColumnValue('nope', 'x', { target: { checked: true } } as any);
    expect(component.isColumnValueSelected('nope', 'x')).toBeTrue();

    expect(component.aggregationLabel('count')).toBe('graph-builder.agg_count');
    expect(component.aggregationLabel('sum')).toBe('graph-builder.agg_sum');
    expect(component.aggregationLabel('avg')).toBe('graph-builder.agg_avg');
  });

  /**
   * @description Texts of the report: descriptions of every section kind, legend only for the
   *   category trend, title and meta lines, setting a mode before generation does not rebuild.
   * @input Generated report with status as trend.
   * @output desc_* keys; legend items with counts; title 'prefix — Orders'; 4 meta lines.
   */
  it('describes the sections and the report', async () => {
    setColumns();
    component.setColumnChartMode('status', 'trend');
    component.setMetricChartMode('price', 'bar');
    component.toggleShowOverallTrend({ target: { checked: true } } as any);
    expect(component.reportSections).toEqual([]);
    await generate();
    const kinds = component.reportSections.map(d => d.kind);
    expect(kinds).toEqual(['categoryTrend', 'metricTrend', 'metricTrend', 'overallTrend']);
    expect(component.reportSections.map(d => component.sectionDescription(d))).toEqual([
      'graph-builder.desc_category_trend', 'graph-builder.desc_metric_trend', 'graph-builder.desc_metric_trend', 'graph-builder.desc_overall_trend'
    ]);
    expect(component.sectionTitle(component.reportSections[2])).toBe('graph-builder.title_metric_trend');
    expect(component.sectionTitle(component.reportSections[3])).toBe('graph-builder.title_overall_trend');
    expect(component.legendItemsFor(component.reportSections[0])!.map(i => i.label)).toEqual(['open (2×)', 'closed (1×)', 'graph-builder.unfilled_value_label (1×)']);
    expect(component.legendItemsFor(component.reportSections[1])).toBeNull();

    component.setColumnChartMode('status', 'bar');
    expect(component.sectionDescription(component.reportSections[0])).toBe('graph-builder.desc_distribution');
    expect(component.reportTitle).toBe('graph-builder.report_title_prefix — Orders');
    expect(component.reportMetaLines.length).toBe(4);
    expect(component.selectedColumnSummary).toContain('Status (');
    component.tableCaption = undefined;
    expect(component.reportTitle).toContain('core/orders');
  });

  /**
   * @description Load errors leave no report; a non-array answer counts as no rows; no rows
   *   without dates → one-day range; both dates given → their range decides the granularity.
   * @input getCollection error; {} answer; rows without dates; dateFrom/dateTo 2026-01-01..2026-12-31.
   * @output reportGenerated false + loading false; 0 rows (no data, no charts); granularity
   *   'day'; 'month'.
   */
  it('handles load errors and unusual data', async () => {
    setColumns();
    (ctx.dataHandler as any).getCollection.and.returnValue(throwError(() => new Error('x')));
    await component.generateReport();
    expect(component.reportGenerated).toBeFalse();
    expect(component.isLoading).toBeFalse();

    await generate({} as any);
    expect(component.lastRowCount).toBe(0);
    expect(component.hasData).toBeFalse();
    await generate([{ status: 'a' }, { status: 'b', created_at: 'not a date' }]);
    expect(component.trendGranularityLabel).toBe('graph-builder.granularity_day');
    component.dateFrom = '2026-01-01';
    component.dateTo = '2026-12-31';
    await generate();
    expect(component.trendGranularityLabel).toBe('graph-builder.granularity_month');
    expect(component.periodLabel).toBe('1. 1. 2026 – 31. 12. 2026');
  });

  /**
   * @description PDF export: nothing before a report; rendered report → html2canvas + jsPDF,
   *   file name with the range; a failure shows the error alert.
   * @input exportToPdf() before generation; after render (save spied); addImage throwing.
   * @output no save; save('report-orders-2026-01-01_….pdf'); alert export_error_*.
   */
  it('exports the report as PDF', async () => {
    setColumns();
    await component.exportToPdf();
    // jsPDF.save() is created per instance and downloads through an <a download> click
    const downloads: string[] = [];
    spyOn(HTMLAnchorElement.prototype, 'dispatchEvent').and.callFake(function (this: HTMLAnchorElement) { downloads.push(this.download); return true; });
    spyOn(URL, 'createObjectURL').and.returnValue('blob:test');
    component.dateFrom = '2026-01-01';
    await generate();
    await component.exportToPdf();
    expect(downloads).toEqual([]);

    await renderAll();
    await component.exportToPdf();
    await new Promise(resolve => setTimeout(resolve, 20));  // FileSaver clicks the link in a timeout
    expect(downloads).toEqual(['report-orders-2026-01-01_graph-builder.filename_end_fallback.pdf']);
    expect(component.isExportingPdf).toBeFalse();

    spyOn(jsPDF.API as any, 'addImage').and.throwError('canvas');
    await component.exportToPdf();
    expect(ctx.alert.open).toHaveBeenCalledWith('graph-builder.export_error_title', 'graph-builder.export_error_message', 'danger');
    component.ngOnDestroy();
  }, 20000);
  /**
   * @description Trend with more than 8 categories folds the rest into "other" (respecting the
   *   value filter); possible values without rows are listed with count 0.
   * @input 10 categories c0..c9 (one row each) + possibleValues ['zero']; c9 deselected.
   * @output 8 series (7 + other); other counts c7, c8 only (c9 filtered, zero has no rows); 'zero' in the catalog with 0.
   */
  it('folds trend categories into "other"', async () => {
    setColumns([{ key: 'cat', label: 'Cat', aggregation: 'count', possibleValues: ['zero'] } as any]);
    component.setColumnChartMode('cat', 'trend');
    await generate(Array.from({ length: 10 }, (_, i) => ({ created_at: '2026-01-05', cat: `c${i}` })));
    expect(component.columnValueCatalog.get('cat')!.find(e => e.value === 'zero')!.count).toBe(0);
    component.toggleColumnValue('cat', 'c9', { target: { checked: false } } as any);
    const trend = section('categoryTrend', 'cat');
    expect(trend.series.length).toBe(8);
    expect(trend.series[7].label).toBe('graph-builder.other_category_label');
    expect(trend.series[7].values).toEqual([2]);
  });

  /**
   * @description Stored values are shown with the labels of the page (`valueLabels`) and yes /
   *   no columns as Ano / Ne - in the charts, the trend legend, the value filter and the PDF
   *   meta; a boolean true / false counts as 1 / 0.
   * @input  status with valueLabels {open: 'Otevřeno'}; active (boolean) rows true, 1, 0.
   * @output labels 'Otevřeno (2×)', 'closed (1×)'; active 'graph-builder.value_yes (2×)',
   *   'graph-builder.value_no (1×)'; excluded meta line uses the label.
   */
  it('shows the translated values', async () => {
    setColumns([
      { key: 'status', label: 'Status', aggregation: 'count', valueLabels: { open: 'Otevřeno' } },
      { key: 'active', label: 'Active', aggregation: 'count', boolean: true, possibleValues: ['1', '0'] },
    ] as any);
    await generate([
      { created_at: '2026-01-05', status: 'open', active: true },
      { created_at: '2026-01-05', status: 'open', active: 1 },
      { created_at: '2026-01-06', status: 'closed', active: false },
    ]);
    expect(section('distribution', 'status').labels).toEqual(['Otevřeno (2×)', 'closed (1×)']);
    expect(section('distribution', 'active').labels).toEqual(['graph-builder.value_yes (2×)', 'graph-builder.value_no (1×)']);
    expect(component.displayValue('status', 'open')).toBe('Otevřeno');
    component.setColumnChartMode('status', 'trend');
    expect(component.legendItemsFor(component.reportSections[0])!.map(i => i.label)).toEqual(['Otevřeno (2×)', 'closed (1×)']);
    component.toggleColumnValue('status', 'open', { target: { checked: false } } as any);
    expect(component.reportMetaLines.some(l => l === 'graph-builder.meta_excluded_values')).toBeTrue();
  });

  /**
   * @description A report that no longer matches the settings is marked out of date (another
   *   period, a newly chosen column not loaded yet - its chart waits for "Generate report") and
   *   cannot be exported; values left out of a chart stay out after generating again.
   * @input  generate with 'price' deselected; leave out status 'open'; change dateFrom; choose
   *   'price'; render; generate again.
   * @output isStale false → true (date) → true (column); no price chart while stale; notice
   *   rendered; PDF button disabled; after generating: not stale, price chart, 'open' still out.
   */
  it('marks an out-of-date report and keeps left-out values', async () => {
    setColumns();
    component.toggleColumn('price', { target: { checked: false } } as any);
    (ctx.dataHandler as any).getCollection.and.returnValue(of(rows));
    fixture.detectChanges();   // opening generates the report
    await fixture.whenStable();
    expect(component.isStale).toBeFalse();
    component.toggleColumnValue('status', 'open', { target: { checked: false } } as any);
    component.dateFrom = '2026-01-10';
    expect(component.isStale).toBeTrue();
    component.dateFrom = '';
    component.toggleColumn('price', { target: { checked: true } } as any);
    expect(component.isStale).toBeTrue();
    expect(section('metricTrend', 'price')).toBeUndefined();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.graph-stale-notice')?.textContent.trim()).toBe('graph-builder.stale_notice');
    const pdfButton = fixture.nativeElement.querySelectorAll('.am-header-actions .am-btn')[1] as HTMLButtonElement;
    expect(pdfButton.disabled).toBeTrue();

    await generate();
    expect(component.isStale).toBeFalse();
    expect(section('metricTrend', 'price')).toBeDefined();
    expect(component.isColumnValueSelected('status', 'open')).toBeFalse();
    expect(component.isValueFilterActive('status')).toBeTrue();
    expect(section('distribution', 'status').values).toEqual([1, 1]);
  });

  /**
   * @description An empty period shows the "no records" message instead of empty charts; the
   *   PDF cannot be exported.
   * @input  generate with [] rows; render.
   * @output hasData false; .graph-empty-state--inline with no_data_text; no chart cards; PDF disabled.
   */
  it('says when the period has no records', async () => {
    setColumns();
    (ctx.dataHandler as any).getCollection.and.returnValue(of([]));
    fixture.detectChanges();   // opening generates the report
    await fixture.whenStable();
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    expect(component.hasData).toBeFalse();
    expect(el.querySelector('.graph-empty-state--inline')?.textContent?.trim()).toBe('graph-builder.no_data_text');
    expect(el.querySelectorAll('.graph-chart-card').length).toBe(0);
    expect((el.querySelectorAll('.am-header-actions .am-btn')[1] as HTMLButtonElement).disabled).toBeTrue();
  });

  /**
   * @description Count charts have straight lines and whole-number axes titled "number of
   *   records"; a metric axis carries its own title; every canvas has a text alternative.
   * @input  rendered report of the default columns, status as trend.
   * @output category / overall trend tension 0; y precision 0 + axis_count; metric y title
   *   'Price (agg_sum_lower)'; canvas role img with an aria-label starting with the section title.
   */
  it('draws honest axes and text alternatives', async () => {
    setColumns();
    component.setColumnChartMode('status', 'trend');
    await generate();
    await renderAll();
    const charts = (component as any).chartInstances as any[];
    expect(charts[0].config.data.datasets.every((d: any) => d.tension === 0)).toBeTrue();
    expect(charts[0].config.options.scales.y.ticks.precision).toBe(0);
    expect(charts[0].config.options.scales.y.title.text).toBe('graph-builder.axis_count');
    expect(charts[1].config.options.scales.y.title.text).toBe('Price (graph-builder.agg_sum_lower)');
    expect(charts[3].config.data.datasets[0].tension).toBe(0);
    const canvas = fixture.nativeElement.querySelector('canvas') as HTMLCanvasElement;
    expect(canvas.getAttribute('role')).toBe('img');
    expect(canvas.getAttribute('aria-label')).toMatch(/^graph-builder\.title_category_trend: open \(2×\)/);
    component.ngOnDestroy();
  });

  /**
   * @description The PDF file name keeps the letters of a caption with diacritics.
   * @input  tableCaption 'Poptávky – Žádosti'; generated report without a period.
   * @output reportFilename 'report-poptavky-zadosti-graph-builder.filename_no_date_range'.
   */
  it('names the PDF without losing letters', async () => {
    setColumns();
    component.tableCaption = 'Poptávky – Žádosti';
    await generate();
    expect((component as any).reportFilename).toBe('report-poptavky-zadosti-graph-builder.filename_no_date_range');
  });

  /**
   * @description A long value name is shortened on the chart axes, the count stays whole.
   * @input  'WebRawRequestCommission (Public) (252×)' at 14 and 24 characters; a short label.
   * @output 'WebRaw… (252×)' / 'WebRawRequestCom… (252×)' (never longer than the limit);
   *   'Open (2×)' unchanged; a label without a count gets '…' only.
   */
  it('shortens long chart labels and keeps the count', () => {
    const long = 'WebRawRequestCommission (Public) (252×)';
    expect(shortenChartLabel(long, 14)).toBe('WebRaw… (252×)');
    expect(shortenChartLabel(long, 24)).toBe('WebRawRequestCom… (252×)');
    expect(shortenChartLabel(long, 14).length).toBeLessThanOrEqual(14);
    expect(shortenChartLabel('Open (2×)', 14)).toBe('Open (2×)');
    expect(shortenChartLabel('Unauthorized maintenance toggle attempt', 14)).toBe('Unauthorized…');
  });

  /**
   * @description The x axis of a bar chart draws the shortened label (the tooltip keeps the
   *   full one).
   * @input  x tick callback of a rendered chart, label 'WebRawRequestCommission (Public) (252×)',
   *   chart width 360 px (phone) and 900 px (desktop).
   * @output 14 / 24 character labels.
   */
  it('draws shortened x axis labels on a phone and a desktop', async () => {
    setColumns();
    await generate();
    await renderAll();
    const charts = (component as any).chartInstances as any[];
    const callback = charts.find(c => c.config.options.scales?.x)!.config.options.scales.x.ticks.callback;
    const scale = (width: number) => ({ chart: { width }, getLabelForValue: () => 'WebRawRequestCommission (Public) (252×)' });
    expect(callback.call(scale(360), 0)).toBe('WebRaw… (252×)');
    expect(callback.call(scale(900), 0)).toBe('WebRawRequestCom… (252×)');
    component.ngOnDestroy();
  });

  /**
   * @description On a phone the value charts draw no labels - a colour legend with the full
   *   names is under the chart; on a desktop the chart draws them itself.
   * @input  default report (status as a bar chart); a phone-sized window (matchMedia), then
   *   isPhoneLayout false.
   * @output phone: x ticks hidden, legend = every label with its colour; desktop: x ticks
   *   drawn, no legend for the value chart.
   */
  it('moves the value labels into a legend on a phone', async () => {
    // a phone-sized window (the component reads it in ngOnInit)
    spyOn(window, 'matchMedia').and.returnValue({ matches: true, addEventListener: () => {}, removeEventListener: () => {} } as any);
    setColumns();
    await generate();
    await renderAll();
    const charts = (component as any).chartInstances as any[];
    const bar = charts.find(c => c.config.type === 'bar')!;
    expect(bar.config.options.scales.x.ticks.display).toBeFalse();
    const descriptor = (component as any).reportSections.find((d: any) => d.kind === 'distribution');
    const legend = component.legendItemsFor(descriptor)!;
    expect(legend.map(i => i.label)).toEqual(descriptor.section.labels);
    expect(legend.map(i => i.color)).toEqual(descriptor.section.colors);

    component.isPhoneLayout = false;
    expect(component.legendItemsFor(descriptor)).toBeNull();
    expect((component as any).buildChartConfig(descriptor).options.scales.x.ticks.display).toBeUndefined();
    component.ngOnDestroy();
  });
});

