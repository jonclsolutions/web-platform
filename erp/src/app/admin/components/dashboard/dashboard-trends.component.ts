/**
 * @file dashboard-trends.component.ts
 * @path src/app/admin/components/dashboard/dashboard-trends.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Metrics over time of a module dashboard (API core/dashboard/trends): the nodes in
 *   their sections (Přístup, Data …) - each metric with its count for the period, the change
 *   against the previous period (coloured only where more is good or bad), the total or a share
 *   and a small line - and under them a wide line chart of the selected node (the current period
 *   solid with a light area, the previous one dashed). All the filters are in one place, the head
 *   of the chart: the period (1 / 3 / 6 months - by day / by week; it changes the nodes too) and,
 *   only for a metric that has one, its filter (e.g. the area of the log of the log entries) -
 *   it narrows the chart only ("Role: 45 z 337"), the nodes keep the whole counts. The node, the
 *   period and the filter are kept in the address (`?metric=…&range=…&filter_<key>=…`), so a
 *   reload or a sent link shows the same. The API returns only the metrics the user may see.
 * @note Accessibility: the nodes are a tablist (arrows, Home / End move between them), the chart
 *   has a text summary (aria-label + a live region) and the colours are never the only meaning
 *   (the change has its arrow and sign).
 * @note Chart.js is loaded only with the first chart (its own chunk, like the graph builder);
 *   `chartLoader` is replaceable in the tests.
 * @usage `<app-dashboard-trends module="core" section="core-dashboard" [log]="CORE_AUDIT_LOG" [reload]="reloadKey" (loaded)="…">`
 *   (content marked `dtrAside` sits at the right end of the title row - the attention button)
 *   - the label of a metric is `<section>.trend_<key>`, of a section `<section>.group_<key>`, of a
 *   filter `<section>.filter_<key>` (the values of `log_module` like the log page `log`) - each
 *   falls back to the shared `dashboard.<key>` (the log metrics every application has); a new
 *   `reload` loads the data again quietly (the shown chart stays until the answer).
 * @note Money (the e-shop): a metric with the unit `money` shows its values as amounts of its
 *   currency - the nodes, the chosen part, the summary, the axis and the tooltip of the chart.
 * @dependencies DataHandler (getInBackground), AdminLocalizationService, UiThemeService (colours of
 *   the dark mode - a switch draws the chart again), Router / ActivatedRoute (the address), chart.js (lazy), dashboard.models.
 */

import {
  ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, ElementRef, EventEmitter, Input, OnChanges,
  OnDestroy, OnInit, Output, SimpleChanges, ViewChild, effect, inject,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router } from '@angular/router';
import { Subscription } from 'rxjs';

import { DataHandler } from '../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { UiThemeService } from '../../../core/services/ui-theme.service';
import { AuditLogPageConfig, auditLogLabel } from '../audit-log-page/audit-log-page.config';
import {
  DASHBOARD_TEXTS, DEFAULT_TREND_RANGE, TREND_RANGES, TrendDelta, TrendFilter, TrendGroup, TrendMetric, TrendRangeKey,
  TrendSeries, TrendsData, formatMetricValue, groupMetrics, sparklinePoints, trendDelta,
} from './dashboard.models';

/** @description Query parameter of the selected metric. */
export const METRIC_PARAM = 'metric';
/** @description Query parameter of the period. */
export const RANGE_PARAM = 'range';
/** @description Prefix of the query parameters of the filters, in the address and for the API. */
export const FILTER_PARAM_PREFIX = 'filter_';
/** @description Filter whose values are areas (modules) of the log - labelled like the log page. */
export const LOG_MODULE_FILTER = 'log_module';

/**
 * @description Current value of a colour token for drawing on a canvas. The tokens get their dark
 *   values under `data-theme="dark"`, so one token is right in both modes (`--color-zinc-900` is
 *   near-black in the light mode, near-white in the dark one).
 * @param name Token, e.g. `--color-zinc-900`.
 * @param fallback Value without the token.
 */
function tokenColor(name: string, fallback: string): string {
  if (typeof document === 'undefined') return fallback;
  return getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback;
}

/**
 * @description A colour of a token with transparency (the area under the line).
 * @param color `#rrggbb` (a token value); anything else is returned as it is.
 * @param alpha Opacity 0-1.
 */
export function withAlpha(color: string, alpha: number): string {
  const hex = /^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(color.trim());
  return hex ? `rgba(${parseInt(hex[1], 16)}, ${parseInt(hex[2], 16)}, ${parseInt(hex[3], 16)}, ${alpha})` : color;
}

/** @description The user asked the system for less motion (no chart animation then). */
function prefersReducedMotion(): boolean {
  return typeof window !== 'undefined' && typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/** @description Minimal shape of a Chart.js chart used here. */
interface ChartLike {
  canvas?: HTMLCanvasElement;
  data: { labels: string[]; datasets: Array<Record<string, unknown>> };
  update(mode?: string): void;
  destroy(): void;
}

/** @description Chart.js constructor (the default export of chart.js/auto). */
type ChartConstructor = new (ctx: CanvasRenderingContext2D, config: Record<string, unknown>) => ChartLike;

@Component({
  selector: 'app-dashboard-trends',
  standalone: true,
  imports: [],
  templateUrl: './dashboard-trends.component.html',
  styleUrls: ['./dashboard-trends.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DashboardTrendsComponent implements OnInit, OnChanges, OnDestroy {
  /** Module of the dashboard ('core' or an application id). */
  @Input({ required: true }) module!: string;
  /** Translation section of the dashboard (`trend_<key>`, `group_<key>`, `filter_<key>`). */
  @Input({ required: true }) section!: string;
  /** Log of the module - labels of the values of the filter of the log area (optional). */
  @Input() log: AuditLogPageConfig | null = null;
  /** Change = load again (the refresh of the dashboard, its minute timer). */
  @Input() reload = 0;
  /**
   * An answer arrived: true = loaded (the time of the last update in the header of the
   * dashboard), false = failed (its refresh button is released either way).
   */
  @Output() loaded = new EventEmitter<boolean>();

  @ViewChild('canvas') canvas?: ElementRef<HTMLCanvasElement>;

  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly uiTheme = inject(UiThemeService);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);
  private readonly host = inject(ElementRef<HTMLElement>);

  /** Loads Chart.js (replaceable in the tests). */
  chartLoader: () => Promise<ChartConstructor> = () => import('chart.js/auto').then(m => m.default as unknown as ChartConstructor);

  readonly ranges = TREND_RANGES;
  /** Period shown. */
  range: TrendRangeKey = DEFAULT_TREND_RANGE;
  /** Key of the metric in the chart (null = the first one). */
  private wantedKey: string | null = null;
  /** Chosen values of the filters (key => value; missing = all). */
  filterValues: Record<string, string> = {};
  /** Answer of the API (null = not loaded yet). */
  data: TrendsData | null = null;
  /** A request is running. */
  loading = false;
  /** The last request failed (a shown chart stays). */
  failed = false;

  private request: Subscription | null = null;
  private chart: ChartLike | null = null;
  private initialized = false;

  constructor() {
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.cd.markForCheck();
      if (this.chart) void this.draw();
    });
    // a switch of the light / dark mode draws the chart again in the colours of the mode
    effect(() => {
      this.uiTheme.theme('admin')();
      if (this.chart) {
        this.chart.destroy();
        this.chart = null;
        void this.draw();
      }
    });
  }

  /** @description Takes the metric and the period of the address, then loads. */
  ngOnInit(): void {
    const params = this.route.snapshot?.queryParamMap;
    const range = params?.get(RANGE_PARAM);
    if (range && (TREND_RANGES as readonly string[]).includes(range)) this.range = range as TrendRangeKey;
    this.wantedKey = params?.get(METRIC_PARAM) ?? null;
    for (const name of params?.keys ?? []) {
      const value = params!.get(name);
      if (name.startsWith(FILTER_PARAM_PREFIX) && value) this.filterValues[name.slice(FILTER_PARAM_PREFIX.length)] = value;
    }
    this.initialized = true;
    this.load();
  }

  /**
   * @description A new `reload` (after the first load) loads the data again quietly - the
   *   refresh of the dashboard and its minute timer do not dim nor animate the chart; another
   *   module loads as a change. Other inputs (the labels of the log) load nothing.
   * @param changes Changed inputs.
   */
  ngOnChanges(changes: SimpleChanges): void {
    if (!this.initialized) return;
    if (changes['module']) this.load();
    else if (changes['reload']) this.load(true);
  }

  ngOnDestroy(): void {
    this.chart?.destroy();
    this.chart = null;
  }

  /**
   * @description Loads the metrics of the period (without an error dialog - a failure keeps the
   *   shown chart and says the data may be older).
   * @param quiet A background reload: the chart is not dimmed and changes without animation.
   */
  load(quiet = false): void {
    this.request?.unsubscribe();
    this.loading = !quiet;
    this.cd.markForCheck();
    this.request = this.dataHandler.getInBackground<TrendsData>(`core/dashboard/trends?module=${encodeURIComponent(this.module)}&range=${this.range}${this.filterQuery()}`)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: data => {
          this.data = data;
          this.loading = false;
          this.failed = false;
          this.loaded.emit(true);
          this.cd.detectChanges();
          void this.draw(quiet);
        },
        error: () => {
          this.loading = false;
          this.failed = true;
          this.loaded.emit(false);
          this.cd.markForCheck();
        },
      });
  }

  /** @description Metrics of the answer (empty while not loaded). */
  get metrics(): TrendMetric[] {
    return this.data?.metrics ?? [];
  }

  /** @description The metrics by their sections (cached per answer). */
  get groups(): TrendGroup[] {
    if (this.groupsOf !== this.data) {
      this.groupsOf = this.data;
      this.groupsCache = groupMetrics(this.metrics);
    }
    return this.groupsCache;
  }
  private groupsOf: TrendsData | null = null;
  private groupsCache: TrendGroup[] = [];

  /**
   * @description Filter of the chart of the selected metric when it has something to choose
   *   from (e.g. the area of the log of the log entries); null for a metric without one (the
   *   sign-ins are always one area) - then only the period is offered.
   */
  get activeFilter(): TrendFilter | null {
    const filter = this.selected?.filter;
    return filter && filter.options.length > 0 ? filter : null;
  }

  /** @description Series of the chart: the part of the chosen filter value, else the whole metric. */
  private seriesOf(metric: TrendMetric): TrendSeries {
    return metric.filtered ?? metric;
  }

  /** @description "Role: 45 z 337" - the chosen part against the whole count of the node. */
  get filterSummary(): string {
    const metric = this.selected;
    const filter = this.activeFilter;
    if (!metric?.filtered || !filter?.value) return '';
    return this.t('filter_summary')
      .replace('{value}', this.optionLabel(filter, filter.value))
      .replace('{count}', this.formatValue(metric, metric.filtered.current_sum))
      .replace('{total}', this.formatValue(metric, metric.current_sum));
  }

  /**
   * @description Chooses the value of a filter (empty = all), keeps it in the address and loads.
   * @param key Key of the filter.
   * @param value Chosen value ('' = all).
   */
  setFilter(key: string, value: string): void {
    if ((this.filterValues[key] ?? '') === value) return;
    const next = { ...this.filterValues };
    if (value) next[key] = value; else delete next[key];
    this.filterValues = next;
    this.remember();
    this.load();
  }

  /**
   * @description Columns of the nodes of a section on a phone: as many as nodes up to three, four
   *   in two rows of two, more in rows of three - never a lonely node, never too narrow for an
   *   amount.
   * @param group The section.
   */
  phoneColumns(group: TrendGroup): number {
    const count = group.metrics.length;
    return count <= 3 ? count : count === 4 ? 2 : 3;
  }

  /** @description Label of a section (`<section>.group_<key>`, else the shared one). */
  groupLabel(group: TrendGroup): string {
    return this.own(`group_${group.key}`);
  }

  /** @description Label of a filter (`<section>.filter_<key>`, else the shared one). */
  filterLabel(filter: TrendFilter): string {
    return this.own(`filter_${filter.key}`);
  }

  /**
   * @description A text of the dashboard: its own section, else the shared `dashboard` (labels
   *   every application dashboard has - the log metrics, the section "Provoz").
   * @param key Key without the section.
   */
  private own(key: string): string {
    return this.i18n.findValue(`${this.section}.${key}`) ?? this.i18n.getValue(`${DASHBOARD_TEXTS}.${key}`);
  }

  /**
   * @description Label of a value of a filter: an area of the log like on the log page, else
   *   `<section>.filter_<key>_<value>`, else the value itself.
   * @param filter The filter.
   * @param value The value.
   */
  optionLabel(filter: TrendFilter, value: string): string {
    if (filter.key === LOG_MODULE_FILTER && this.log) return auditLogLabel(this.log, 'module_', value, this.i18n);
    return this.i18n.findValue(`${this.section}.filter_${filter.key}_${value}`)
      ?? this.i18n.findValue(`${DASHBOARD_TEXTS}.filter_${filter.key}_${value}`) ?? value;
  }

  /** @description "analytika 64 %" of a metric with a share. */
  ratioText(metric: TrendMetric): string {
    return (this.i18n.findValue(`${this.section}.trend_${metric.key}_ratio`) ?? '{pct} %').replace('{pct}', this.formatNumber(metric.ratio ?? 0));
  }

  /** @description The metric in the chart: the wanted one, else the first one. */
  get selected(): TrendMetric | null {
    return this.metrics.find(m => m.key === this.wantedKey) ?? this.metrics[0] ?? null;
  }

  /**
   * @description Puts a metric into the chart and into the address.
   * @param key Key of the metric.
   */
  select(key: string): void {
    if (this.selected?.key === key) return;
    this.wantedKey = key;
    this.remember();
    this.cd.detectChanges();
    void this.draw();
  }

  /**
   * @description Switches the period, keeps it in the address and loads its data.
   * @param range The period.
   */
  setRange(range: TrendRangeKey): void {
    if (range === this.range) return;
    this.range = range;
    this.remember();
    this.load();
  }

  /**
   * @description Arrow keys of the tablist of the nodes: previous / next node (around), Home / End
   *   the first / last one; the focus follows the selection.
   * @param event Keyboard event on a node.
   */
  onNodeKey(event: KeyboardEvent): void {
    const keys = this.metrics.map(m => m.key);
    const index = keys.indexOf(this.selected?.key ?? '');
    if (index < 0) return;
    const target = event.key === 'ArrowRight' ? (index + 1) % keys.length
      : event.key === 'ArrowLeft' ? (index - 1 + keys.length) % keys.length
      : event.key === 'Home' ? 0
      : event.key === 'End' ? keys.length - 1
      : -1;
    if (target < 0) return;
    event.preventDefault();
    this.select(keys[target]);
    (this.host.nativeElement as HTMLElement).querySelector<HTMLElement>(`#dtr-tab-${keys[target]}`)?.focus();
  }

  /** @description Text shared by the dashboards. */
  t(key: string): string {
    return this.i18n.getValue(`${DASHBOARD_TEXTS}.${key}`);
  }

  /** @description Label of a metric (`<section>.trend_<key>`, else the shared one). */
  label(metric: TrendMetric): string {
    return this.own(`trend_${metric.key}`);
  }

  /** @description A count in the admin language (1 284). */
  formatNumber(value: number): string {
    return new Intl.NumberFormat(this.i18n.getDateLocale()).format(value);
  }

  /**
   * @description A value of a metric: an amount for money ("1 284 €"), else a number.
   * @param metric The metric (its unit and currency).
   * @param value The value.
   */
  formatValue(metric: TrendMetric, value: number): string {
    return formatMetricValue(value, metric, this.i18n.getDateLocale());
  }

  /**
   * @description The previous period can be compared: its records are kept (a retention shorter
   *   than the two periods - e.g. the security events after 90 days - leaves it partly empty, so
   *   a rise against it would be false).
   * @param metric The metric.
   */
  comparable(metric: TrendMetric): boolean {
    if (this.data?.compare === false) return false;
    return !metric.kept_days || !this.data || metric.kept_days >= 2 * this.data.days;
  }

  /** @description Change of a metric against the previous period (neutral without a comparison). */
  delta(metric: TrendMetric): TrendDelta {
    return this.comparable(metric) ? trendDelta(metric) : { pct: null, direction: 'flat', mood: 'neutral' };
  }

  /**
   * @description Text of the change: "↑ 12 %", "↓ 3 %", "nové", "beze změny", "bez srovnání";
   *   nothing for the whole history (no period compares there).
   */
  deltaText(metric: TrendMetric): string {
    if (this.data?.compare === false) return '';
    if (!this.comparable(metric)) return this.t('delta_unavailable');
    const delta = trendDelta(metric);
    if (delta.direction === 'new') return this.t('delta_new');
    if (delta.direction === 'flat') return this.t('delta_flat');
    return `${delta.direction === 'up' ? '↑' : '↓'} ${this.formatNumber(Math.abs(delta.pct ?? 0))} %`;
  }

  /** @description "celkem 24" of a metric with a total. */
  totalText(metric: TrendMetric): string {
    return this.t('total_label').replace('{count}', this.formatNumber(metric.total ?? 0));
  }

  /** @description Points of the small line of a node. */
  spark(metric: TrendMetric): string {
    return sparklinePoints(metric.current);
  }

  /** @description "8. 9. – 7. 12." of the current period; with the years for the whole history ("1. 3. 2025 – 7. 12. 2026"). */
  get periodText(): string {
    if (!this.data?.from || !this.data.to) return '';
    const date = this.data.bucket === 'month' ? (iso: string) => this.fullDate(iso) : (iso: string) => this.shortDate(iso);
    return `${date(this.data.from)} – ${date(this.data.to)}`;
  }

  /** @description Title of the chart: the metric by day / by week. */
  get chartTitle(): string {
    const metric = this.selected;
    if (!metric || !this.data) return '';
    const filter = this.activeFilter;
    const part = metric.filtered && filter?.value ? ` · ${this.optionLabel(filter, filter.value)}` : '';
    return `${this.label(metric)}${part} · ${this.t('bucket_' + this.data.bucket)}`;
  }

  /** @description Text of the chart for a screen reader (and its aria-label). */
  get summary(): string {
    const metric = this.selected;
    if (!metric || !this.data) return '';
    const series = this.seriesOf(metric);
    if (!this.comparable(metric)) {
      return this.t('chart_summary_single').replace('{label}', this.chartTitle).replace('{period}', this.periodText)
        .replace('{current}', this.formatValue(metric, series.current_sum));
    }
    return this.t('chart_summary')
      .replace('{label}', this.chartTitle)
      .replace('{period}', this.periodText)
      .replace('{current}', this.formatValue(metric, series.current_sum))
      .replace('{previous}', this.formatValue(metric, series.previous_sum));
  }

  /** @description Note when the records of the metric are kept shorter than the two periods. */
  get keptNote(): string {
    const metric = this.selected;
    if (!metric?.kept_days || !this.data) return '';
    // the whole history: older records are deleted, so the chart starts at most kept_days back
    if (this.data.compare === false) {
      return metric.kept_days < this.data.days ? this.t('kept_days_note_all').replace('{days}', String(metric.kept_days)) : '';
    }
    if (this.comparable(metric)) return '';
    return this.t('kept_days_note').replace('{days}', String(metric.kept_days));
  }

  /** @description "1. 3. 2025" of a day (YYYY-MM-DD) in the admin language. */
  fullDate(iso: string): string {
    const [y, m, d] = iso.split('-').map(Number);
    return new Intl.DateTimeFormat(this.i18n.getDateLocale(), { day: 'numeric', month: 'numeric', year: 'numeric' }).format(new Date(y, m - 1, d));
  }

  /**
   * @description A month (its first day YYYY-MM-DD) in the admin language: short on the axis
   *   ("bře 2025"), long in the tooltip ("březen 2025").
   * @param iso First day of the month.
   * @param long The long name.
   */
  monthName(iso: string, long = false): string {
    const [y, m] = iso.split('-').map(Number);
    return new Intl.DateTimeFormat(this.i18n.getDateLocale(), { month: long ? 'long' : 'short', year: 'numeric' }).format(new Date(y, m - 1, 1));
  }

  /** @description "8. 9." of a day (YYYY-MM-DD) in the admin language. */
  shortDate(iso: string): string {
    const [y, m, d] = iso.split('-').map(Number);
    return new Intl.DateTimeFormat(this.i18n.getDateLocale(), { day: 'numeric', month: 'numeric' }).format(new Date(y, m - 1, d));
  }

  /** @description Query of the chosen filters for the API (`&filter_<key>=<value>`). */
  private filterQuery(): string {
    return Object.entries(this.filterValues).map(([key, value]) => `&${FILTER_PARAM_PREFIX}${key}=${encodeURIComponent(value)}`).join('');
  }

  /**
   * @description Keeps the metric, the period and the filters in the address (no new history
   *   entry); a filter set back to all leaves the address.
   */
  private remember(): void {
    const filters: Record<string, string | null> = {};
    for (const metric of this.metrics) if (metric.filter) filters[FILTER_PARAM_PREFIX + metric.filter.key] = null;
    for (const [key, value] of Object.entries(this.filterValues)) filters[FILTER_PARAM_PREFIX + key] = value;
    void this.router.navigate([], {
      relativeTo: this.route,
      queryParams: { [METRIC_PARAM]: this.selected?.key ?? null, [RANGE_PARAM]: this.range, ...filters },
      queryParamsHandling: 'merge',
      replaceUrl: true,
    });
  }

  /**
   * @description Draws the selected metric: a new chart for a new canvas, else the data of the
   *   existing one are replaced (a smooth change; no animation for a quiet reload). Without a
   *   comparison (comparable()) only this period is drawn. Nothing without a canvas (no metric).
   * @param quiet A background reload - the data change without animation.
   */
  private async draw(quiet = false): Promise<void> {
    const metric = this.selected;
    const canvas = this.canvas?.nativeElement;
    if (!metric || !this.data || !canvas) {
      this.chart?.destroy();
      this.chart = null;
      return;
    }
    const Chart = await this.chartLoader();
    const labels = this.data.labels.map(day => (this.data!.bucket === 'month' ? this.monthName(day) : this.shortDate(day)));
    // the same tokens in both modes - their values follow the mode (tokenColor())
    const line = tokenColor('--color-zinc-900', '#18181b');
    const previous = tokenColor('--color-zinc-400', '#a1a1aa');
    // points only where the buckets are few (weeks); a month by day is a clean line
    const series = this.seriesOf(metric);
    const points = series.current.length > 13 ? 0 : 3;
    const datasets: Array<Record<string, unknown>> = [
      {
        // straight segments (tension 0) - a curve would invent values between the buckets
        type: 'line', label: this.t('chart_current'), data: series.current, order: 0,
        borderColor: line, backgroundColor: withAlpha(line, 0.08), fill: 'origin', borderWidth: 2,
        tension: 0, pointRadius: points, pointHoverRadius: 4, pointBackgroundColor: line,
      },
      {
        type: 'line', label: this.t('chart_previous'), data: series.previous, order: 1,
        borderColor: previous, backgroundColor: 'transparent', borderDash: [5, 5], borderWidth: 1.5,
        tension: 0, pointRadius: 0, pointHoverRadius: 3, fill: false,
      },
    ].slice(0, this.comparable(metric) ? 2 : 1);

    if (this.chart && this.chart.canvas === canvas) {
      this.chart.data.labels = labels;
      this.chart.data.datasets = datasets;
      this.chart.update(quiet ? 'none' : undefined);
      return;
    }
    this.chart?.destroy();
    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    const grid = tokenColor('--color-zinc-200', '#e4e4e7');
    const text = tokenColor('--color-zinc-500', '#71717a');
    this.chart = new Chart(ctx, {
      type: 'line',
      data: { labels, datasets },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        animation: { duration: prefersReducedMotion() ? 0 : 250 },
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { display: false },
          tooltip: {
            callbacks: {
              title: (items: Array<{ dataIndex: number }>) => this.tooltipTitle(items[0]?.dataIndex ?? 0),
              // the metric shown now (the callbacks live with the chart, the metric changes)
              label: (item: { dataset: { label?: string }; parsed: { y: number } }) => this.tooltipLabel(item.dataset.label ?? '', item.parsed.y),
            },
          },
        },
        scales: {
          x: { grid: { display: false }, border: { color: grid }, ticks: { color: text, maxRotation: 0, autoSkip: true, maxTicksLimit: 8 } },
          // grace: headroom above the highest point, so its line is never cut by the top edge
          y: {
            beginAtZero: true, grace: '8%', grid: { color: grid }, border: { display: false },
            ticks: { color: text, precision: 0, maxTicksLimit: 5, callback: (value: number | string) => this.axisLabel(Number(value)) },
          },
        },
      },
    });
  }

  /**
   * @description A value of the axis of the chart in the unit of the shown metric.
   * @param value The value of the tick.
   */
  axisLabel(value: number): string {
    const metric = this.selected;
    return metric ? this.formatValue(metric, value) : this.formatNumber(value);
  }

  /**
   * @description A line of the tooltip: the series and its value in the unit of the metric
   *   ("Toto období: 1 284 €").
   * @param series Label of the series.
   * @param value The value.
   */
  tooltipLabel(series: string, value: number): string {
    return `${series}: ${this.axisLabel(value)}`;
  }

  /**
   * @description Title of the tooltip of a bucket: its day, "týden od 8. 9." by week, "březen 2025" by month.
   * @param index Index of the bucket.
   */
  tooltipTitle(index: number): string {
    const day = this.data?.labels[index];
    if (!day) return '';
    if (this.data!.bucket === 'month') return this.monthName(day, true);
    return this.data!.bucket === 'day' ? this.shortDate(day) : this.t('week_of').replace('{date}', this.shortDate(day));
  }
}
