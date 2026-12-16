/**
 * @file graph-builder.component.ts
 * @path src/app/admin/components/builders/graph-builder/graph-builder.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Generic, config-driven report/analytics popup. Given a resource's
 * `apiEndpoint` and a subset of its `detailsColumns` marked `chartable` (see
 * item-details-columns.ts), fetches the (optionally date-filtered) dataset from the
 * resource's EXISTING `index()` endpoint (no new backend routes required) and renders,
 * for each admin-selected column, an INDIVIDUALLY chosen chart:
 * - categorical (`aggregation: 'count'`) columns: bar / pie / doughnut / radar /
 *   polarArea (a value-distribution chart), OR `'trend'` mode - one colored line per
 *   distinct value plotted over time buckets;
 * - numeric (`aggregation: 'sum' | 'avg'`) columns: always a value-over-time chart
 *   (bar or line - there is no "distribution" for a continuous metric).
 * An optional baseline "Total records over time" chart can be toggled on/off
 * (`showOverallTrend`) independently of column selection.
 * All aggregation happens CLIENT-SIDE. Opening the window generates the report at once for the
 * whole period (every column, no date limit); after the user changes the period or adds a
 * column, "Generate report" loads the new data (2026-11-28). Loaded with `export=report`: the
 * API answers only the chosen columns + the date field of the chosen period (or of all records
 * without a period) - see api RespondsWithReport.
 * The time axis has every day / week / month of the period - one without records is a 0, so the
 * lines never skip an empty stretch; count lines are straight (no curve inventing values).
 * Stored values are shown with their translated labels (`valueLabels` / yes-no of the column).
 * Settings that need new data (period, a column not loaded) mark the report as out of date.
 *
 * @dependencies
 * - DataHandler: read-only GET against `apiEndpoint` (no_pagination + optional date range).
 * - Audit: the report data is loaded with `?export=report` - the server logs it (api LogDataExport);
 *   the browser writes no log.
 * - chart.js (`chart.js/auto`, dynamic import): renders one <canvas> per section.
 * - jsPDF + html2canvas (dynamic import): client-side PDF snapshot of the report body.
 * - AdminModalComponent: the shared popup frame - full screen, title + actions in its header
 *   (page scroll lock, Escape / close - not while the PDF is being created).
 * - AdminLocalizationService: Static i18n of the admin UI.
 * - UiThemeService: the charts take their neutral colours (text, lines, grid) from the colour
 *   tokens, so they follow the dark mode; the PDF is always drawn in the light mode (suspend()).
 */

import {
  Component, Input, Output, EventEmitter, ChangeDetectionStrategy, ChangeDetectorRef,
  OnChanges, OnDestroy, OnInit, AfterViewInit, SimpleChanges, ViewChildren, ViewChild,
  QueryList, ElementRef, inject
} from '@angular/core';
import { CommonModule, DatePipe } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { Subject, firstValueFrom, takeUntil } from 'rxjs';

import { DataHandler } from '../../../../core/services/data-handler.service';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { AuthService } from '../../../../core/auth/auth.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { UiThemeService } from '../../../../core/services/ui-theme.service';
import { AdminModalComponent } from '../../admin-modal/admin-modal.component';
import { adminDateFormat } from '../../../shared-date/admin-date-format';
import {
  GraphColumnOption, ColumnChartMode, MetricChartMode, DistributionChartType,
  ChartModeOption, createColumnChartModeOptions, createMetricChartModeOptions
} from '../../../../shared/interfaces/graph-format';

type BucketGranularity = 'day' | 'week' | 'month';

interface ColumnValueEntry {
  value: string;
  count: number;
}

interface BucketDescriptor {
  key: string;
  label: string;
  date: Date;
}

/** Own (non-Chart.js) legend - "colored dot + text" - for categoryTrend, and for the value
 *  charts (distribution) on a phone. */
interface LegendItem {
  label: string;
  color: string;
}

interface DistributionSection {
  columnKey: string;
  columnLabel: string;
  chartType: DistributionChartType;
  /** The labels ALREADY contain the occurrence count, e.g. "AI development (3×)". */
  labels: string[];
  values: number[];
  colors: string[];
}

interface CategoryTrendSeries {
  label: string;
  color: string;
  values: number[];
}

interface CategoryTrendSection {
  columnKey: string;
  columnLabel: string;
  labels: string[];
  series: CategoryTrendSeries[];
  legendItems: LegendItem[];
}

interface MetricTrendSection {
  columnKey: string;
  columnLabel: string;
  aggregation: 'sum' | 'avg';
  chartType: MetricChartMode;
  labels: string[];
  values: number[];
}

interface OverallTrendSection {
  labels: string[];
  values: number[];
}

type ChartSectionDescriptor =
  | { kind: 'distribution'; section: DistributionSection }
  | { kind: 'categoryTrend'; section: CategoryTrendSection }
  | { kind: 'metricTrend'; section: MetricTrendSection }
  | { kind: 'overallTrend'; section: OverallTrendSection };

/** Max distinct category values plotted individually in a distribution chart before the rest is folded into "Other". */
const MAX_DISTRIBUTION_CATEGORIES = 12;
/** Max colored lines drawn in a trend chart before the rest is folded into "Other". */
const MAX_TREND_SERIES = 8;

/** Internal value of an empty field (shown as the "unfilled" label of the report). */
export const UNFILLED_VALUE = '\u0000unfilled';
/** Internal value of the folded rest (shown as the "other" label of the report). */
const OTHER_VALUE = '\u0000other';

/**
 * @description Parses `YYYY-MM-DD` as a LOCAL date (`new Date('2026-07-01')` would be UTC
 *   midnight - the previous day west of Greenwich).
 * @param value Date of a date input.
 * @returns The local midnight of that day.
 */
function localDay(value: string): Date {
  const [y, m, d] = value.split('-').map(Number);
  return new Date(y, (m || 1) - 1, d || 1);
}

/**
 * @description Current value of a colour token (light or dark mode) for drawing on a canvas.
 * @param name Token, e.g. `--color-zinc-900`.
 * @param fallback Value without the token (the light value).
 */
function tokenColor(name: string, fallback: string): string {
  if (typeof document === 'undefined') return fallback;
  return getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback;
}

/** Defaults of Chart.js 4 in the light mode (text, lines) - put back after the dark mode. */
const CHART_LIGHT_DEFAULTS = { color: '#666', borderColor: 'rgba(0,0,0,0.1)' };

/**
 * Phone layout of the report (same breakpoint as the admin's phone CSS): the value charts
 * draw no labels and show them in a colour legend under the chart instead.
 */
const PHONE_LAYOUT_QUERY = '(max-width: 640px)';
/** A chart narrower than this (px, a phone) gets shorter axis labels. */
const NARROW_CHART_WIDTH = 520;
/** Longest axis / point label in characters - on a narrow and on a wide chart. */
const AXIS_LABEL_MAX_CHARS = { narrow: 14, wide: 24 } as const;
/** The count suffix of a distribution label, e.g. " (252×)" - kept when a label is shortened. */
const COUNT_SUFFIX = /\s\(\d+×\)$/;

/**
 * @description Shortens a long chart label to `maxChars` characters with "…", so a long
 * value name ("WebRawRequestCommission (Public) (252×)") does not squeeze the chart itself.
 * The count suffix " (N×)" always stays whole; the full label is still in the tooltip.
 * @param label Label as drawn by the chart.
 * @param maxChars Longest result, suffix included (the name keeps at least 4 characters).
 * @returns The label itself when short enough, else the shortened one.
 */
export function shortenChartLabel(label: string, maxChars: number): string {
  const text = String(label ?? '');
  if (text.length <= maxChars) return text;
  const suffix = text.match(COUNT_SUFFIX)?.[0] ?? '';
  const name = text.slice(0, text.length - suffix.length);
  const keep = Math.max(4, maxChars - suffix.length - 1);
  return name.length <= keep ? text : `${name.slice(0, keep).trimEnd()}…${suffix}`;
}

/**
 * @description Shortens a label so it fits `maxWidth` pixels in the given canvas font
 * (the callout labels of pie/doughnut/polarArea, drawn by `OUTSIDE_SLICE_LABELS_PLUGIN`).
 * @param ctx Canvas context with the label font already set.
 * @param label Full label.
 * @param maxWidth Room for the label in px.
 * @returns The label, shortened with "…" (count suffix kept) when it does not fit.
 */
function fitChartLabel(ctx: CanvasRenderingContext2D, label: string, maxWidth: number): string {
  if (ctx.measureText(label).width <= maxWidth) return label;
  for (let chars = label.length - 1; chars > 5; chars--) {
    const shortened = shortenChartLabel(label, chars);
    if (ctx.measureText(shortened).width <= maxWidth) return shortened;
  }
  return shortenChartLabel(label, 5);
}

/**
 * @description Longest axis label for a chart of this width (see `AXIS_LABEL_MAX_CHARS`).
 * @param chartWidth Width of the chart in px.
 */
function axisLabelMaxChars(chartWidth: number): number {
  return chartWidth < NARROW_CHART_WIDTH ? AXIS_LABEL_MAX_CHARS.narrow : AXIS_LABEL_MAX_CHARS.wide;
}

/**
 * @description Custom Chart.js plugin drawing "leader line" callout labels OUTSIDE
 * pie/doughnut/polarArea slices instead of a bottom legend. Registered LOCALLY per
 * chart instance via `plugins: [...]` in `buildChartConfig()` (never globally), so it
 * only ever runs when a chart explicitly opts in through
 * `options.plugins.outsideLabels.enabled`.
 */
const OUTSIDE_SLICE_LABELS_PLUGIN = {
  id: 'outsideLabels',
  afterDraw(chart: any): void {
    const opts = chart.options?.plugins?.outsideLabels;
    if (!opts?.enabled) return;

    const meta = chart.getDatasetMeta(0);
    if (!meta?.data?.length) return;

    const ctx: CanvasRenderingContext2D = chart.ctx;
    const labels: string[] = opts.labels ?? [];
    const colors: string[] = opts.colors ?? [];
    const LEADER_GAP = 10;
    const LABEL_OFFSET = 16;
    const MIN_VERTICAL_GAP = 15;

    type PendingLabel = { index: number; edgeX: number; edgeY: number; midX: number; midY: number; endX: number; endY: number; isRight: boolean };
    const pending: PendingLabel[] = [];

    meta.data.forEach((arc: any, index: number) => {
      const value = chart.data.datasets[0].data[index];
      if (!value) return;

      const cx = arc.x, cy = arc.y;
      const angle = (arc.startAngle + arc.endAngle) / 2;
      const outerRadius = arc.outerRadius;
      const cos = Math.cos(angle);
      const sin = Math.sin(angle);
      const isRight = cos >= 0;

      const edgeX = cx + cos * outerRadius;
      const edgeY = cy + sin * outerRadius;
      const midRadius = outerRadius + LEADER_GAP;
      const midX = cx + cos * midRadius;
      const midY = cy + sin * midRadius;
      const endX = midX + (isRight ? LABEL_OFFSET : -LABEL_OFFSET);

      pending.push({ index, edgeX, edgeY, midX, midY, endX, endY: midY, isRight });
    });

    for (const side of [true, false]) {
      const group = pending.filter(p => p.isRight === side).sort((a, b) => a.endY - b.endY);
      for (let i = 1; i < group.length; i++) {
        if (group[i].endY - group[i - 1].endY < MIN_VERTICAL_GAP) {
          group[i].endY = group[i - 1].endY + MIN_VERTICAL_GAP;
        }
      }
    }

    ctx.save();
    ctx.font = '600 11px -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif';
    ctx.textBaseline = 'middle';

    pending.forEach(p => {
      const color = colors[p.index] ?? tokenColor('--color-zinc-500', '#71717a');

      ctx.strokeStyle = color;
      ctx.lineWidth = 1.5;
      ctx.beginPath();
      ctx.moveTo(p.edgeX, p.edgeY);
      ctx.lineTo(p.midX, p.midY);
      ctx.lineTo(p.endX, p.endY);
      ctx.stroke();

      ctx.fillStyle = color;
      ctx.beginPath();
      ctx.arc(p.edgeX, p.edgeY, 2.5, 0, Math.PI * 2);
      ctx.fill();

      ctx.fillStyle = tokenColor('--color-zinc-900', '#18181b');
      ctx.textAlign = p.isRight ? 'left' : 'right';
      // a long label is shortened to the room up to the edge of the chart (it was cut off there)
      const textX = p.endX + (p.isRight ? 4 : -4);
      const room = (p.isRight ? chart.width - textX : textX) - 2;
      ctx.fillText(fitChartLabel(ctx, labels[p.index] ?? '', room), textX, p.endY);
    });

    ctx.restore();
  },
};

/**
 * @description Full-screen popup rendering a config-driven analytics report (charts +
 * PDF export) over a date-filtered (or, by default, unfiltered) snapshot of one admin
 * resource. Every included column gets its OWN chart-type choice (sidebar), and a
 * per-column value-inclusion filter to exclude outlier/negligible categories.
 * @usage `<app-graph-builder [apiEndpoint]="apiEndpoint" [tableCaption]="'...'"
 *          [columns]="graphColumns" (closed)="closeGraphBuilder()" />`
 * @note `[columns]` should be a STABLE array reference (a plain field, not a getter
 * that rebuilds a new array on every call).
 */
@Component({
  selector: 'app-graph-builder',
  standalone: true,
  imports: [CommonModule, FormsModule, AdminModalComponent],
  templateUrl: './graph-builder.component.html',
  styleUrls: ['../../../shared-styles/modal.css', './graph-builder.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class GraphBuilderComponent implements OnInit, OnChanges, OnDestroy, AfterViewInit {
  @Input() apiEndpoint: string = '';
  @Input() tableCaption?: string;
  @Input() columns: GraphColumnOption[] = [];
  @Input() dateField: string = 'created_at';
  @Input() dateFieldLabel: string = '';

  @Output() closed = new EventEmitter<void>();

  @ViewChildren('chartCanvas') private chartCanvases!: QueryList<ElementRef<HTMLCanvasElement>>;
  /** Every rendered chart CARD (heading + canvas + legend + description) - captured individually so no card ever splits across a PDF page break. */
  @ViewChildren('pdfCard') private pdfCardRefs!: QueryList<ElementRef<HTMLElement>>;
  /** Off-screen dark title band + metadata block - captured as one image for the PDF header (real HTML font, correct diacritics). */
  @ViewChild('pdfHeader') private pdfHeaderRef?: ElementRef<HTMLElement>;
  /** Off-screen plain-text report title - captured as an image for the PDF footer's left side (avoids jsPDF's built-in-font diacritics bug). */
  @ViewChild('pdfFooterTitle') private pdfFooterTitleRef?: ElementRef<HTMLElement>;

  /**
   * @description Translated chart-type options for the sidebar selects - filled ONLY in
   * the `translations$` subscribe (constructor). Plain fields, not getters (stable
   * references between CD cycles). See graph-format.ts.
   */
  public columnChartModeOptions: ChartModeOption<ColumnChartMode>[] = [];
  public metricChartModeOptions: ChartModeOption<MetricChartMode>[] = [];

  public readonly i18n = inject(AdminLocalizationService);
  public get strings(): any { return this.i18n.getMergedSection('graph-builder'); }
  public t(key: string): string { return this.i18n.getValue(`graph-builder.${key}`); }

  /** Empty = no limit (default - "show all"). */
  dateFrom: string = '';
  dateTo: string = '';

  /** Snapshot of the APPLIED period, taken when generateReport() really runs. `periodLabel` reads THIS, not the live dateFrom/dateTo. */
  private generatedDateFrom: string = '';
  private generatedDateTo: string = '';
  /** Columns whose data the last report loaded (the API sends only the chosen ones). */
  private fetchedColumnKeys = new Set<string>();
  /** Values the user left out of a chart (per column) - kept when the report is generated again. */
  private excludedValues = new Map<string, Set<string>>();

  selectedColumnKeys = new Set<string>();
  /** Chosen chart type PER categorical column (default 'bar'). */
  columnChartModes = new Map<string, ColumnChartMode>();
  /** Chosen chart type PER numeric (sum/avg) column (default 'line'). */
  metricChartModes = new Map<string, MetricChartMode>();

  /** Whether the extra "Total records over time" chart is shown at the end of the report. On by default. */
  showOverallTrend = true;

  isLoading = false;
  isExportingPdf = false;
  reportGenerated = false;
  reportGeneratedAt: Date | null = null;
  lastRowCount = 0;

  /** Unified, ORDERED list of all charts of the report - the template renders them one below another. */
  reportSections: ChartSectionDescriptor[] = [];
  trendGranularityLabel = '';

  /** Controls the slide-out side panel on mobile (on desktop the panel is always visible, see .css). */
  mobileSidebarOpen = false;
  /** Columns whose filter of specific values is expanded in the side panel. */
  private expandedValueFilterColumns = new Set<string>();

  /** Raw rows of the last real fetch - kept in memory, so toggling a value / chart type never calls the API again. */
  private rawRows: any[] = [];
  /** Distinct values + counts per categorical column, computed from `rawRows` (+ seeded with `possibleValues` with count 0 - see computeValueCatalog()). */
  columnValueCatalog = new Map<string, ColumnValueEntry[]>();
  /** Values (per column) currently included in the chart of the column. */
  selectedColumnValues = new Map<string, Set<string>>();

  private currentGranularity: BucketGranularity = 'month';
  /** Shared time "buckets" (same X axis) for ALL time charts of the report. */
  private canonicalBuckets: BucketDescriptor[] = [];

  private destroy$ = new Subject<void>();
  private ChartJS: any = null;
  private chartInstances: any[] = [];

  public alertDialogService = inject(AlertDialogService);
  public authService = inject(AuthService);
  /** Colour mode - the PDF is drawn light, the charts follow the mode. */
  private readonly uiTheme = inject(UiThemeService);
  /** Charts drawn for the PDF: no animation (captured at once). */
  private drawingForPdf = false;
  /**
   * Phone layout (`PHONE_LAYOUT_QUERY`): the value charts show their labels in a colour legend
   * under the chart, not in the chart (long names squeezed it). Desktop draws them in the chart.
   */
  isPhoneLayout = false;
  private phoneQuery: MediaQueryList | null = null;
  /** Turning the phone / resizing the window across the breakpoint draws the charts again. */
  private readonly onPhoneLayoutChange = (event: MediaQueryListEvent): void => {
    this.isPhoneLayout = event.matches;
    this.cd.markForCheck();
    void this.renderCharts();
  };

  constructor(private dataHandler: DataHandler, private cd: ChangeDetectorRef) {
    // After switching the admin language, forces the OnPush component to re-evaluate
    // `strings` / getters - same pattern as TableBuilderComponent. Also rebuilds the
    // translated chart type options (see graph-format.ts).
    this.i18n.translations$.pipe(takeUntil(this.destroy$)).subscribe(() => {
      this.columnChartModeOptions = createColumnChartModeOptions(this.i18n);
      this.metricChartModeOptions = createMetricChartModeOptions(this.i18n);
      // texts drawn into the charts (axis, labels of values, buckets) follow the admin language
      if (this.reportGenerated) {
        this.trendGranularityLabel = this.granularityLabel(this.currentGranularity);
        this.canonicalBuckets = this.computeCanonicalBuckets(this.rawRows, this.currentGranularity);
        this.rebuildAllSections();
      }
      this.cd.markForCheck();
    });
  }

  /**
   * @description Initializes (or, if the key SET is unchanged, PRESERVES) column
   * selection and per-column chart-mode defaults.
   */
  ngOnChanges(changes: SimpleChanges): void {
    const change = changes['columns'];
    if (!change) return;

    const previousColumns = (change.previousValue as GraphColumnOption[] | undefined) ?? [];
    if (!change.firstChange && this.sameColumnKeySet(previousColumns, this.columns)) {
      // Same set of columns, just a different array instance (e.g. an unmemoized
      // getter upstream) - keep whatever the admin already configured.
      return;
    }

    this.selectedColumnKeys = new Set(this.columns.map(c => c.key));
    this.columnChartModes = new Map(
      this.columns.filter(c => c.aggregation === 'count').map(c => [c.key, 'bar' as ColumnChartMode])
    );
    this.metricChartModes = new Map(
      this.columns.filter(c => c.aggregation !== 'count').map(c => [c.key, 'line' as MetricChartMode])
    );
  }

  private sameColumnKeySet(a: GraphColumnOption[], b: GraphColumnOption[]): boolean {
    if (a.length !== b.length) return false;
    const aKeys = new Set(a.map(c => c.key));
    return b.every(c => aKeys.has(c.key));
  }

  /**
   * @description Sets the default label of the date field and generates the report at once for
   *   the whole period (all columns, no date limit) - a period chosen later is applied by
   *   "Generate report".
   */
  ngOnInit(): void {
    if (typeof window !== 'undefined' && typeof window.matchMedia === 'function') {
      this.phoneQuery = window.matchMedia(PHONE_LAYOUT_QUERY);
      this.isPhoneLayout = this.phoneQuery.matches;
      this.phoneQuery.addEventListener('change', this.onPhoneLayoutChange);
    }

    if (!this.dateFieldLabel) {
      this.dateFieldLabel = this.t('default_date_field_label');
    }

    this.generateReport();
  }

  ngAfterViewInit(): void {
    this.chartCanvases.changes.subscribe(() => this.renderCharts());
  }

  ngOnDestroy(): void {
    this.phoneQuery?.removeEventListener('change', this.onPhoneLayoutChange);
    this.destroyCharts();
    this.destroy$.next();
    this.destroy$.complete();
  }

  // ── Sidebar: column inclusion + per-column chart type ────────────────────

  isColumnSelected(key: string): boolean {
    return this.selectedColumnKeys.has(key);
  }

  toggleColumn(key: string, event: Event): void {
    const checked = (event.target as HTMLInputElement).checked;
    checked ? this.selectedColumnKeys.add(key) : this.selectedColumnKeys.delete(key);
    if (this.reportGenerated) this.rebuildAllSections();
  }

  get isAllColumnsSelected(): boolean {
    return this.columns.length > 0 && this.selectedColumnKeys.size === this.columns.length;
  }

  toggleSelectAllColumns(): void {
    this.selectedColumnKeys = this.isAllColumnsSelected ? new Set() : new Set(this.columns.map(c => c.key));
    if (this.reportGenerated) this.rebuildAllSections();
  }

  aggregationLabel(aggregation: 'count' | 'sum' | 'avg'): string {
    return aggregation === 'count' ? this.t('agg_count') : aggregation === 'sum' ? this.t('agg_sum') : this.t('agg_avg');
  }

  setColumnChartMode(key: string, mode: ColumnChartMode): void {
    this.columnChartModes.set(key, mode);
    if (this.reportGenerated) this.rebuildAllSections();
  }

  setMetricChartMode(key: string, mode: MetricChartMode): void {
    this.metricChartModes.set(key, mode);
    if (this.reportGenerated) this.rebuildAllSections();
  }

  toggleShowOverallTrend(event: Event): void {
    this.showOverallTrend = (event.target as HTMLInputElement).checked;
    if (this.reportGenerated) this.rebuildAllSections();
  }

  /** @description Reads the period SNAPSHOT (`generatedDateFrom` / `generatedDateTo`), not the live date inputs. */
  get periodLabel(): string {
    if (!this.generatedDateFrom && !this.generatedDateTo) return this.t('period_all');
    const format = (value: string) => new DatePipe(this.i18n.getDateLocale()).transform(localDay(value), adminDateFormat(this.i18n, 'date')) ?? value;
    return `${this.generatedDateFrom ? format(this.generatedDateFrom) : this.t('period_start_fallback')} – ${this.generatedDateTo ? format(this.generatedDateTo) : this.t('period_end_fallback')}`;
  }

  /**
   * @description The shown report no longer matches the settings: another period, or a chosen
   *   column whose data were not loaded - "Generate report" loads them (chart types, value
   *   filters and removing a column apply at once).
   */
  get isStale(): boolean {
    if (!this.reportGenerated) return false;
    return this.dateFrom !== this.generatedDateFrom || this.dateTo !== this.generatedDateTo
      || this.columns.some(c => this.selectedColumnKeys.has(c.key) && !this.fetchedColumnKeys.has(c.key));
  }

  /** @returns The report has records to chart (the PDF too). */
  get hasData(): boolean {
    return this.reportGenerated && this.lastRowCount > 0;
  }

  /** @description Human summary of every included column + its chosen chart type, used in the meta block and PDF header. */
  get selectedColumnSummary(): string {
    const parts = this.columns
      .filter(c => this.selectedColumnKeys.has(c.key))
      .map(c => {
        const modeLabel = c.aggregation === 'count'
          ? (this.columnChartModeOptions.find(o => o.value === (this.columnChartModes.get(c.key) ?? 'bar'))?.label ?? '')
          : (this.metricChartModeOptions.find(o => o.value === (this.metricChartModes.get(c.key) ?? 'line'))?.label ?? '');
        return `${c.label} (${modeLabel})`;
      });
    return parts.length > 0 ? parts.join(', ') : '—';
  }

  // ── Report generation (real fetch) ───────────────────────────────────────

  get canGenerate(): boolean {
    return this.selectedColumnKeys.size > 0 && !this.isLoading;
  }

  async generateReport(): Promise<void> {
    if (!this.canGenerate) return;

    this.isLoading = true;
    this.reportGenerated = false;
    this.mobileSidebarOpen = false;
    this.cd.markForCheck();

    try {
      const fieldKeys = this.columns.filter(c => this.selectedColumnKeys.has(c.key)).map(c => c.key);
      const params: Record<string, string> = {
        no_pagination: 'true',
        export: 'report',
        fields: fieldKeys.join(','),
        sort_by: this.dateField,
        sort_direction: 'asc',
      };
      if (this.dateFrom) params['date_from'] = this.dateFrom;
      if (this.dateTo) params['date_to'] = this.dateTo;

      // Snapshot of the APPLIED period. periodLabel / PDF
      // read THIS, not the live dateFrom / dateTo, so the header changes only after a real
      // generation, not on every keystroke in the date input.
      this.generatedDateFrom = this.dateFrom;
      this.generatedDateTo = this.dateTo;

      const rows = await firstValueFrom(this.dataHandler.getCollection<any>(this.apiEndpoint, params));
      this.fetchedColumnKeys = new Set(fieldKeys);
      this.buildReportFromRows(Array.isArray(rows) ? rows : []);
      this.reportGenerated = true;
      this.reportGeneratedAt = new Date();
    } catch {
      // DataHandler.handleError() already showed a toast for this HTTP error.
    } finally {
      this.isLoading = false;
      this.cd.markForCheck();
      setTimeout(() => this.renderCharts(), 0);
    }
  }

  private buildReportFromRows(rows: any[]): void {
    this.rawRows = rows;
    this.lastRowCount = rows.length;

    this.computeValueCatalog(rows);

    this.currentGranularity = this.resolveBucketGranularity(rows);
    this.trendGranularityLabel = this.granularityLabel(this.currentGranularity);
    this.canonicalBuckets = this.computeCanonicalBuckets(rows, this.currentGranularity);

    this.rebuildAllSections();
  }

  /**
   * @description Rebuilds `reportSections` from CACHED `rawRows`/`canonicalBuckets` -
   * called after any local UI toggle (column inclusion, per-column chart type, value
   * filter, overall-trend toggle) so nothing but the initial "Generovat" click ever
   * re-fetches data.
   */
  private rebuildAllSections(): void {
    const bucketsMap = this.groupRowsByBucket(this.rawRows, this.currentGranularity);
    const sections: ChartSectionDescriptor[] = [];

    for (const col of this.columns) {
      // a column chosen after the last load has no data yet (the report shows "out of date")
      if (!this.selectedColumnKeys.has(col.key) || !this.fetchedColumnKeys.has(col.key)) continue;

      if (col.aggregation === 'count') {
        const mode = this.columnChartModes.get(col.key) ?? 'bar';
        if (mode === 'trend') {
          sections.push({ kind: 'categoryTrend', section: this.buildCategoryTrendSection(col, bucketsMap) });
        } else {
          sections.push({ kind: 'distribution', section: this.buildDistributionSection(col, mode) });
        }
      } else {
        sections.push({ kind: 'metricTrend', section: this.buildMetricTrendSection(col, bucketsMap) });
      }
    }

    if (this.showOverallTrend) {
      sections.push({ kind: 'overallTrend', section: this.buildOverallTrendSection(bucketsMap) });
    }

    this.reportSections = sections;
    this.cd.markForCheck();
    setTimeout(() => this.renderCharts(), 0);
  }

  // ── Value catalog + per-value filter ──────────────────────────────────

  /**
   * @description Computes distinct values + counts from `rows` for every categorical column.
   * When the column carries `possibleValues` (see GraphColumnOption), the catalog is "seeded"
   * with these values with count 0 BEFORE counting - so a value that never occurs in the data
   * (e.g. rating "5" of a 1-5 scale nobody chose) stays in the catalog, the value filter and
   * the chart (in chart types that can show zero). Without `possibleValues` only the values
   * found in the data are listed.
   */
  private computeValueCatalog(rows: any[]): void {
    const dimensionColumns = this.columns.filter(c => c.aggregation === 'count');
    const catalog = new Map<string, ColumnValueEntry[]>();
    const selection = new Map<string, Set<string>>();

    for (const col of dimensionColumns) {
      const counts = new Map<string, number>();

      for (const possible of col.possibleValues ?? []) {
        counts.set(possible, 0);
      }

      for (const row of rows) {
        const value = this.valueOf(row, col.key);
        counts.set(value, (counts.get(value) ?? 0) + 1);
      }

      const entries = Array.from(counts.entries())
        .map(([value, count]) => ({ value, count }))
        .sort((a, b) => b.count - a.count);

      // values the user left out stay out after generating again
      const excluded = this.excludedValues.get(col.key) ?? new Set<string>();
      catalog.set(col.key, entries);
      selection.set(col.key, new Set(entries.map(e => e.value).filter(v => !excluded.has(v))));
    }

    this.columnValueCatalog = catalog;
    this.selectedColumnValues = selection;
  }

  /**
   * @description Stored value of a row as the report counts it: empty → UNFILLED_VALUE, a
   *   boolean → '1' / '0' (the same as the 1 / 0 of the API and of the filters).
   * @param row Row of the API.
   * @param key Column key.
   * @returns The internal value.
   */
  private valueOf(row: any, key: string): string {
    const raw = row?.[key];
    if (raw === null || raw === undefined || raw === '') return UNFILLED_VALUE;
    if (raw === true) return '1';
    if (raw === false) return '0';
    return String(raw);
  }

  /**
   * @description Text of a value in the charts, the legend, the value filter and the PDF: the
   *   translated label of the page, "Ano" / "Ne" of a yes-no column, "Nevyplněno" / "Ostatní".
   * @param columnKey Column key.
   * @param value Internal value.
   * @returns The text to show.
   */
  displayValue(columnKey: string, value: string): string {
    if (value === UNFILLED_VALUE) return this.t('unfilled_value_label');
    if (value === OTHER_VALUE) return this.t('other_category_label');
    const col = this.columns.find(c => c.key === columnKey);
    const label = col?.valueLabels?.[value];
    if (label) return label;
    if (col?.boolean && (value === '1' || value === '0')) return this.t(value === '1' ? 'value_yes' : 'value_no');
    return value;
  }

  isValueFilterExpanded(columnKey: string): boolean {
    return this.expandedValueFilterColumns.has(columnKey);
  }

  toggleValueFilterPanel(columnKey: string): void {
    this.expandedValueFilterColumns.has(columnKey)
      ? this.expandedValueFilterColumns.delete(columnKey)
      : this.expandedValueFilterColumns.add(columnKey);
    this.cd.markForCheck();
  }

  isColumnValueSelected(columnKey: string, value: string): boolean {
    return this.selectedColumnValues.get(columnKey)?.has(value) ?? true;
  }

  toggleColumnValue(columnKey: string, value: string, event: Event): void {
    const checked = (event.target as HTMLInputElement).checked;
    let set = this.selectedColumnValues.get(columnKey);
    if (!set) {
      set = new Set();
      this.selectedColumnValues.set(columnKey, set);
    }
    checked ? set.add(value) : set.delete(value);
    this.rememberExcluded(columnKey);
    this.rebuildAllSections();
  }

  /** @description Remembers the values left out of a column (kept by the next generation). */
  private rememberExcluded(columnKey: string): void {
    const catalog = this.columnValueCatalog.get(columnKey) ?? [];
    const set = this.selectedColumnValues.get(columnKey) ?? new Set<string>();
    this.excludedValues.set(columnKey, new Set(catalog.map(e => e.value).filter(v => !set.has(v))));
  }

  /**
   * @description Some values of the column are left out of its chart (the "filter active"
   *   badge) - never before the report has values to choose from.
   * @param columnKey Column key.
   * @returns True when a loaded value is left out.
   */
  isValueFilterActive(columnKey: string): boolean {
    const catalog = this.columnValueCatalog.get(columnKey) ?? [];
    const set = this.selectedColumnValues.get(columnKey);
    return catalog.length > 0 && !!set && set.size < catalog.length;
  }

  isAllColumnValuesSelected(columnKey: string): boolean {
    const catalog = this.columnValueCatalog.get(columnKey) ?? [];
    const set = this.selectedColumnValues.get(columnKey);
    return catalog.length > 0 && !!set && set.size === catalog.length;
  }

  toggleAllColumnValues(columnKey: string): void {
    const catalog = this.columnValueCatalog.get(columnKey) ?? [];
    this.selectedColumnValues.set(
      columnKey,
      this.isAllColumnValuesSelected(columnKey) ? new Set() : new Set(catalog.map(e => e.value))
    );
    this.rememberExcluded(columnKey);
    this.rebuildAllSections();
  }

  // ── Section builders ──────────────────────────────────────────────────

  private buildDistributionSection(col: GraphColumnOption, chartType: DistributionChartType): DistributionSection {
    const catalog = this.columnValueCatalog.get(col.key) ?? [];
    const selectedValues = this.selectedColumnValues.get(col.key);

    let entries: [string, number][] = catalog
      .filter(e => !selectedValues || selectedValues.has(e.value))
      .map(e => [e.value, e.count]);

    if (entries.length > MAX_DISTRIBUTION_CATEGORIES) {
      const top = entries.slice(0, MAX_DISTRIBUTION_CATEGORIES - 1);
      const restCount = entries.slice(MAX_DISTRIBUTION_CATEGORIES - 1).reduce((sum, [, c]) => sum + c, 0);
      entries = [...top, [OTHER_VALUE, restCount]];
    }

    return {
      columnKey: col.key,
      columnLabel: col.label,
      chartType,
      labels: entries.map(([value, count]) => `${this.displayValue(col.key, value)} (${count}×)`),
      values: entries.map(([, count]) => count),
      colors: this.categoryPalette(entries.length),
    };
  }

  private buildCategoryTrendSection(col: GraphColumnOption, bucketsMap: Map<string, any[]>): CategoryTrendSection {
    const catalog = this.columnValueCatalog.get(col.key) ?? [];
    const selectedValues = this.selectedColumnValues.get(col.key);

    let categoryValues = catalog.filter(e => !selectedValues || selectedValues.has(e.value)).map(e => e.value);
    let foldRest = false;
    if (categoryValues.length > MAX_TREND_SERIES) {
      categoryValues = categoryValues.slice(0, MAX_TREND_SERIES - 1);
      foldRest = true;
    }
    const topSet = new Set(categoryValues);
    const colors = this.categoryPalette(categoryValues.length + (foldRest ? 1 : 0));

    const valueOfRow = (row: any): string => this.valueOf(row, col.key);

    const series: CategoryTrendSeries[] = categoryValues.map((category, idx) => ({
      label: this.displayValue(col.key, category),
      color: colors[idx],
      values: this.canonicalBuckets.map(bucket =>
        (bucketsMap.get(bucket.key) ?? []).filter(row => valueOfRow(row) === category).length
      ),
    }));

    if (foldRest) {
      series.push({
        label: this.displayValue(col.key, OTHER_VALUE),
        color: colors[colors.length - 1],
        values: this.canonicalBuckets.map(bucket =>
          (bucketsMap.get(bucket.key) ?? []).filter(row => {
            const label = valueOfRow(row);
            return !topSet.has(label) && (!selectedValues || selectedValues.has(label));
          }).length
        ),
      });
    }

    const legendItems: LegendItem[] = series.map(s => ({
      label: `${s.label} (${s.values.reduce((a, b) => a + b, 0)}×)`,
      color: s.color,
    }));

    return {
      columnKey: col.key,
      columnLabel: col.label,
      labels: this.canonicalBuckets.map(b => b.label),
      series,
      legendItems,
    };
  }

  private buildMetricTrendSection(col: GraphColumnOption, bucketsMap: Map<string, any[]>): MetricTrendSection {
    const aggregation = col.aggregation as 'sum' | 'avg';
    const values = this.canonicalBuckets.map(bucket => {
      const rowsInBucket = bucketsMap.get(bucket.key) ?? [];
      const nums = rowsInBucket.map(r => Number(r?.[col.key])).filter(n => !Number.isNaN(n));
      if (nums.length === 0) return 0;
      const sum = nums.reduce((a, b) => a + b, 0);
      return aggregation === 'sum' ? sum : sum / nums.length;
    });

    return {
      columnKey: col.key,
      columnLabel: col.label,
      aggregation,
      chartType: this.metricChartModes.get(col.key) ?? 'line',
      labels: this.canonicalBuckets.map(b => b.label),
      values,
    };
  }

  private buildOverallTrendSection(bucketsMap: Map<string, any[]>): OverallTrendSection {
    return {
      labels: this.canonicalBuckets.map(b => b.label),
      values: this.canonicalBuckets.map(b => (bucketsMap.get(b.key) ?? []).length),
    };
  }

  // ── Time bucketing (shared across all trend-like sections) ──────────────

  private resolveBucketGranularity(rows: any[]): BucketGranularity {
    const range = this.resolveEffectiveRange(rows);
    if (!range) return 'day';
    const { from, to } = range;
    const days = Math.max(1, Math.round((to.getTime() - from.getTime()) / 86400000));
    if (days <= 62) return 'day';
    if (days <= 180) return 'week';
    return 'month';
  }

  /**
   * @description Range of the time axis: the chosen period, an open end taken from the data.
   * @param rows Rows of the report.
   * @returns From / to, null when there is neither a period nor a dated row.
   */
  private resolveEffectiveRange(rows: any[]): { from: Date; to: Date } | null {
    const observed = rows.map(r => new Date(r?.[this.dateField]).getTime()).filter(t => !isNaN(t));
    const from = this.generatedDateFrom ? localDay(this.generatedDateFrom) : observed.length ? new Date(Math.min(...observed)) : null;
    const to = this.generatedDateTo ? localDay(this.generatedDateTo) : observed.length ? new Date(Math.max(...observed)) : null;
    if (!from || !to) return from || to ? { from: (from ?? to)!, to: (to ?? from)! } : null;
    return from <= to ? { from, to } : { from: to, to: from };
  }

  /**
   * @description Every day / week / month of the range - also those without records (a 0 on
   *   the axis, never a skipped stretch).
   * @param rows Rows of the report.
   * @param granularity Step of the axis.
   * @returns Ordered buckets with their axis labels.
   */
  private computeCanonicalBuckets(rows: any[], granularity: BucketGranularity): BucketDescriptor[] {
    const range = this.resolveEffectiveRange(rows);
    if (!range) return [];
    const buckets: BucketDescriptor[] = [];
    const last = this.bucketDateFor(range.to, granularity);
    for (let d = this.bucketDateFor(range.from, granularity); d <= last; d = this.nextBucket(d, granularity)) {
      const date = new Date(d);
      const label = granularity === 'month'
        ? this.formatBucketDate(date, 'bucket_month_format', 'M/yyyy')
        : granularity === 'week'
          ? this.t('bucket_week_label').replace('{date}', this.formatBucketDate(date, 'bucket_day_format', 'd.M.'))
          : this.formatBucketDate(date, 'bucket_day_format', 'd.M.');
      buckets.push({ key: this.bucketKey(date), label, date });
    }
    return buckets;
  }

  /**
   * @description Date of an axis label in the format of the admin language.
   * @param date Start of the bucket.
   * @param formatKey i18n key of the Angular date format.
   * @param fallback Format used when the translation is not a valid format (not loaded yet).
   * @returns The label.
   */
  private formatBucketDate(date: Date, formatKey: string, fallback: string): string {
    const pipe = new DatePipe(this.i18n.getDateLocale());
    try {
      return pipe.transform(date, this.t(formatKey)) ?? '';
    } catch {
      return pipe.transform(date, fallback) ?? '';
    }
  }

  /** @description Start of the next bucket. */
  private nextBucket(date: Date, granularity: BucketGranularity): Date {
    if (granularity === 'month') return new Date(date.getFullYear(), date.getMonth() + 1, 1);
    return new Date(date.getFullYear(), date.getMonth(), date.getDate() + (granularity === 'week' ? 7 : 1));
  }

  /** @description Translated name of the step of the axis (descriptions of the charts). */
  private granularityLabel(granularity: BucketGranularity): string {
    return granularity === 'day' ? this.t('granularity_day') : granularity === 'week' ? this.t('granularity_week') : this.t('granularity_month');
  }

  private groupRowsByBucket(rows: any[], granularity: BucketGranularity): Map<string, any[]> {
    const map = new Map<string, any[]>();
    for (const row of rows) {
      const raw = row?.[this.dateField];
      if (!raw) continue;
      const d = new Date(raw);
      if (isNaN(d.getTime())) continue;
      const key = this.bucketKey(this.bucketDateFor(d, granularity));
      if (!map.has(key)) map.set(key, []);
      map.get(key)!.push(row);
    }
    return map;
  }

  private bucketDateFor(date: Date, granularity: BucketGranularity): Date {
    if (granularity === 'day') return new Date(date.getFullYear(), date.getMonth(), date.getDate());
    if (granularity === 'month') return new Date(date.getFullYear(), date.getMonth(), 1);
    const d = new Date(date.getFullYear(), date.getMonth(), date.getDate());
    const isoDayIndex = (d.getDay() + 6) % 7; // 0 = Monday
    d.setDate(d.getDate() - isoDayIndex);
    return d;
  }

  private bucketKey(date: Date): string {
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
  }

  // ── Chart rendering (Chart.js, lazy-loaded) ──────────────────────────

  get chartSectionDescriptors(): ChartSectionDescriptor[] {
    return this.reportSections;
  }

  /** @description Used for the HTML `<h3>` heading above each chart (and thus for the PDF card image too). */
  sectionTitle(descriptor: ChartSectionDescriptor): string {
    switch (descriptor.kind) {
      case 'distribution': return this.t('title_distribution').replace('{label}', descriptor.section.columnLabel);
      case 'categoryTrend': return this.t('title_category_trend').replace('{label}', descriptor.section.columnLabel);
      case 'metricTrend': return this.t('title_metric_trend')
        .replace('{label}', descriptor.section.columnLabel)
        .replace('{agg}', descriptor.section.aggregation === 'sum' ? this.t('agg_sum_lower') : this.t('agg_avg_lower'));
      case 'overallTrend': return this.t('title_overall_trend');
    }
  }

  sectionDescription(descriptor: ChartSectionDescriptor): string {
    switch (descriptor.kind) {
      case 'distribution': {
        const total = descriptor.section.values.reduce((a, b) => a + b, 0);
        return this.t('desc_distribution')
          .replace('{label}', descriptor.section.columnLabel)
          .replace('{total}', String(total))
          .replace('{totalRows}', String(this.lastRowCount))
          .replace('{period}', this.periodLabel);
      }
      case 'categoryTrend':
        return this.t('desc_category_trend')
          .replace('{label}', descriptor.section.columnLabel)
          .replace('{granularity}', this.trendGranularityLabel)
          .replace('{period}', this.periodLabel);
      case 'metricTrend':
        return this.t('desc_metric_trend')
          .replace('{label}', descriptor.section.columnLabel)
          .replace('{granularity}', this.trendGranularityLabel)
          .replace('{period}', this.periodLabel);
      case 'overallTrend':
        return this.t('desc_overall_trend')
          .replace('{dateFieldLabel}', this.dateFieldLabel)
          .replace('{granularity}', this.trendGranularityLabel)
          .replace('{period}', this.periodLabel);
    }
  }

  /**
   * @description Own HTML legend:
   * - `categoryTrend` always (multi-color line chart, where "leader lines" to every point of
   *   every line would not be readable);
   * - `distribution` on a phone only (`isPhoneLayout`): the colour and the FULL name of every
   *   value under the chart - the chart itself then draws no labels. On a desktop the value
   *   chart draws its labels itself (axis / radar points / `OUTSIDE_SLICE_LABELS_PLUGIN`).
   */
  legendItemsFor(descriptor: ChartSectionDescriptor): LegendItem[] | null {
    if (descriptor.kind === 'categoryTrend') return descriptor.section.legendItems;
    if (descriptor.kind === 'distribution' && this.isPhoneLayout) {
      const { labels, colors } = descriptor.section;
      return labels.map((label, i) => ({ label, color: colors[i] }));
    }
    return null;
  }

  /**
   * @description Text alternative of a chart (screen readers): its title and the values, e.g.
   *   "Stav — rozložení hodnot: Nové 5, Hotovo 4".
   * @param descriptor Chart of the report.
   * @returns The text for aria-label of the canvas.
   */
  chartAriaLabel(descriptor: ChartSectionDescriptor): string {
    const title = this.sectionTitle(descriptor);
    let values: string[];
    switch (descriptor.kind) {
      case 'distribution':
        values = descriptor.section.labels;
        break;
      case 'categoryTrend':
        values = descriptor.section.legendItems.map(i => i.label);
        break;
      default:
        values = descriptor.section.labels.map((label, i) => `${label} ${this.formatNumber(descriptor.section.values[i])}`);
    }
    return `${title}: ${values.join(', ')}`;
  }

  /** @description A value of a metric in the admin language (at most 2 decimals). */
  private formatNumber(value: number): string {
    return new Intl.NumberFormat(this.i18n.getDateLocale(), { maximumFractionDigits: 2 }).format(value);
  }

  private async renderCharts(): Promise<void> {
    if (!this.chartCanvases || this.chartCanvases.length === 0) return;
    if (!this.ChartJS) {
      this.ChartJS = (await import('chart.js/auto')).default;
    }
    this.destroyCharts();
    // Axis texts and grid lines of the colour mode (the light values are the Chart.js defaults).
    const dark = this.uiTheme.isDark;
    this.ChartJS.defaults.color = dark ? tokenColor('--color-zinc-500', CHART_LIGHT_DEFAULTS.color) : CHART_LIGHT_DEFAULTS.color;
    this.ChartJS.defaults.borderColor = dark ? 'rgba(255,255,255,0.1)' : CHART_LIGHT_DEFAULTS.borderColor;

    const descriptors = this.reportSections;
    this.chartCanvases.forEach((canvasRef, index) => {
      const descriptor = descriptors[index];
      if (!descriptor) return;
      const ctx = canvasRef.nativeElement.getContext('2d');
      if (!ctx) return;
      this.chartInstances.push(new this.ChartJS(ctx, this.buildChartConfig(descriptor)));
    });
  }

  private destroyCharts(): void {
    this.chartInstances.forEach(chart => chart.destroy());
    this.chartInstances = [];
  }

  private buildChartConfig(descriptor: ChartSectionDescriptor): any {
    switch (descriptor.kind) {
      case 'distribution': {
        const { section } = descriptor;
        const isRing = section.chartType !== 'bar' && section.chartType !== 'radar';
        const scaleKind: 'linear' | 'radial' | 'none' =
          section.chartType === 'bar' ? 'linear' : (section.chartType === 'radar' || section.chartType === 'polarArea') ? 'radial' : 'none';

        const polarBackground = section.chartType === 'polarArea'
          ? this.withAlpha(section.colors, 0.55)
          : section.colors;

        // on a phone the labels are in the legend under the chart (see legendItemsFor)
        const phone = this.isPhoneLayout;
        const usesOutsideLabels = !phone && (section.chartType === 'pie' || section.chartType === 'doughnut' || section.chartType === 'polarArea');

        const options = this.baseChartOptions(scaleKind, true);
        if (phone && options.scales?.x) options.scales.x.ticks.display = false;
        if (phone && options.scales?.r) options.scales.r.pointLabels.display = false;
        if (usesOutsideLabels) {
          options.plugins.outsideLabels = { enabled: true, labels: section.labels, colors: section.colors };
          options.layout = { padding: { top: 16, bottom: 16, left: 96, right: 96 } };
        }

        return {
          type: section.chartType,
          data: {
            labels: section.labels,
            datasets: [{
              label: section.columnLabel,
              data: section.values,
              backgroundColor: section.chartType === 'radar' ? 'rgba(67,56,202,0.25)' : polarBackground,
              borderColor: section.chartType === 'radar' ? '#6f65d4ff' : (isRing ? tokenColor('--color-white', '#ffffff') : section.colors),
              borderWidth: section.chartType === 'radar' ? 2 : (isRing ? 2 : 0),
              pointBackgroundColor: section.chartType === 'radar' ? section.colors : undefined,
            }],
          },
          options,
          plugins: usesOutsideLabels ? [OUTSIDE_SLICE_LABELS_PLUGIN] : [],
        };
      }

      case 'categoryTrend': {
        const { section } = descriptor;
        return {
          type: 'line',
          data: {
            labels: section.labels,
            datasets: section.series.map(s => ({
              label: s.label,
              data: s.values,
              borderColor: s.color,
              backgroundColor: s.color,
              fill: false,
              tension: 0,
              borderWidth: 2,
              pointRadius: 2,
            })),
          },
          options: this.baseChartOptions('linear'),
        };
      }

      case 'metricTrend': {
        const { section } = descriptor;
        return {
          type: section.chartType,
          data: {
            labels: section.labels,
            datasets: [{
              label: `${section.columnLabel} (${section.aggregation === 'sum' ? this.t('agg_sum_lower') : this.t('agg_avg_lower')})`,
              data: section.values,
              backgroundColor: 'rgba(67,56,202,0.55)',
              borderColor: '#4338ca',
              borderWidth: 2,
              fill: section.chartType === 'line' ? false : true,
              tension: 0,
            }],
          },
          options: this.baseChartOptions('linear', false, `${section.columnLabel} (${section.aggregation === 'sum' ? this.t('agg_sum_lower') : this.t('agg_avg_lower')})`),
        };
      }

      case 'overallTrend': {
        const { section } = descriptor;
        return {
          type: 'line',
          data: {
            labels: section.labels,
            datasets: [{
              label: this.t('title_overall_trend'),
              data: section.values,
              backgroundColor: 'rgba(24,24,27,0.5)',
              borderColor: tokenColor('--color-zinc-900', '#18181b'),
              borderWidth: 2,
              fill: false,
              tension: 0,
              pointRadius: 2,
            }],
          },
          options: this.baseChartOptions('linear'),
        };
      }
    }
  }

  /**
   * @description Chart.js's own `plugins.title` is ALWAYS off - the section title is
   * a real HTML `<h3>` above the canvas. Legend is also always off - see
   * `legendItemsFor()`/`OUTSIDE_SLICE_LABELS_PLUGIN`.
   * @param scaleKind 'linear' = cartesian x/y (bar/line trends), 'radial' = `r` scale
   * (radar/polarArea), 'none' = no scale at all (pie/doughnut).
   * @param categoryTooltip Tooltip shows only the label of the value (distribution charts).
   * @param metricTitle Title of the y axis of a metric (sum / average); none = a count of
   *   records - whole numbers only, titled "number of records".
   */
  private baseChartOptions(scaleKind: 'linear' | 'radial' | 'none', categoryTooltip: boolean = false, metricTitle?: string): any {
    const base: any = {
      responsive: true,
      maintainAspectRatio: false,
      // drawn for the PDF: complete at once (no animation to wait for)
      ...(this.drawingForPdf ? { animation: false } : {}),
      plugins: {
        title: { display: false },
        legend: { display: false },
        ...(categoryTooltip ? {
          tooltip: {
            callbacks: {
              title: () => '',
              label: (ctx: any) => ctx.label ?? '',
            },
          },
        } : {}),
      },
    };

    if (scaleKind === 'linear') {
      base.scales = {
        x: {
          ticks: {
            autoSkip: true, maxRotation: 55, minRotation: 0, font: { size: 10 },
            // long value names are shortened - otherwise the slanted labels take the height of the chart
            callback(this: any, value: number | string): string {
              return shortenChartLabel(String(this.getLabelForValue(Number(value))), axisLabelMaxChars(this.chart.width));
            },
          },
        },
        y: {
          beginAtZero: true,
          title: { display: true, text: metricTitle ?? this.t('axis_count') },
          ticks: metricTitle ? {} : { precision: 0 },
        },
      };
    } else if (scaleKind === 'radial') {
      base.scales = {
        r: {
          beginAtZero: true,
          z: 1,
          pointLabels: {
            font: { size: 10 },
            color: tokenColor('--color-zinc-900', '#18181b'),
            // long value names around a radar are shortened too (they squeezed the radar)
            callback(this: any, label: string): string {
              return shortenChartLabel(label, axisLabelMaxChars(this.chart.width));
            },
          },
          ticks: {
            z: 1,
            precision: 0,
            color: tokenColor('--color-black', '#000000'),
            showLabelBackdrop: false,
          },
          grid: { color: tokenColor('--color-zinc-300', '#d4d4d8') },
          angleLines: { color: tokenColor('--color-zinc-300', '#d4d4d8') },
        },
      };
    }

    return base;
  }

  private categoryPalette(count: number): string[] {
    // The neutral ones follow the colour mode (black turns light in the dark mode), the rest stays.
    const base = [tokenColor('--color-zinc-900', '#18181b'), '#4338ca', '#be123c', '#b45309', '#0f766e', '#6366f1',
      tokenColor('--color-zinc-500', '#71717a'), '#fb7185', '#a5b4fc', tokenColor('--color-zinc-400', '#a1a1aa'),
      tokenColor('--color-zinc-300', '#d4d4d8'), tokenColor('--color-zinc-600', '#52525b')];
    return Array.from({ length: count }, (_, i) => base[i % base.length]);
  }

  private withAlpha(hexColors: string[], alpha: number): string[] {
    return hexColors.map(hex => {
      const clean = hex.replace('#', '');
      const r = parseInt(clean.substring(0, 2), 16);
      const g = parseInt(clean.substring(2, 4), 16);
      const b = parseInt(clean.substring(4, 6), 16);
      return `rgba(${r}, ${g}, ${b}, ${alpha})`;
    });
  }

  // ── PDF export (jsPDF + html2canvas, lazy-loaded) ────────────────────

  get reportTitle(): string {
    return `${this.t('report_title_prefix')} — ${this.tableCaption || this.apiEndpoint}`;
  }

  private get reportFilename(): string {
    const range = (this.generatedDateFrom || this.generatedDateTo)
      ? `${this.generatedDateFrom || this.t('filename_start_fallback')}_${this.generatedDateTo || this.t('filename_end_fallback')}`
      : this.t('filename_no_date_range');
    // letters with diacritics become plain letters ("Poptávky" → "poptavky"), not a gap
    const slug = (this.tableCaption || this.apiEndpoint)
      .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
      .toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
    return `report-${slug}-${range}`;
  }

  get reportMetaLines(): string[] {
    const lines = [
      this.t('meta_generated_at').replace('{date}', new DatePipe(this.i18n.getDateLocale()).transform(this.reportGeneratedAt, adminDateFormat(this.i18n, 'datetime')) ?? ''),
      this.t('meta_period').replace('{period}', this.periodLabel),
      this.t('meta_record_count').replace('{count}', String(this.lastRowCount)),
      this.t('meta_included_columns').replace('{summary}', this.selectedColumnSummary),
    ];

    for (const descriptor of this.reportSections) {
      const columnKey = descriptor.kind === 'distribution' || descriptor.kind === 'categoryTrend' ? descriptor.section.columnKey : null;
      const columnLabel = descriptor.kind === 'distribution' || descriptor.kind === 'categoryTrend' ? descriptor.section.columnLabel : null;
      if (!columnKey || !columnLabel) continue;

      const catalog = this.columnValueCatalog.get(columnKey) ?? [];
      const selected = this.selectedColumnValues.get(columnKey);
      if (selected && selected.size < catalog.length) {
        const excluded = catalog.filter(e => !selected.has(e.value)).map(e => this.displayValue(columnKey, e.value));
        lines.push(this.t('meta_excluded_values').replace('{label}', columnLabel).replace('{values}', excluded.join(', ')));
      }
    }

    return lines;
  }

  /**
   * @description Builds the PDF from independently captured pieces (header, each
   * card, footer title). Two passes: pass 1 computes page boundaries without
   * drawing (so the total page count is known before drawing "Strana 1 / N"), pass 2
   * actually draws using that layout.
   */
  async exportToPdf(): Promise<void> {
    if (!this.hasData || this.isStale || this.isExportingPdf) return;
    if (!this.pdfHeaderRef || !this.pdfFooterTitleRef || !this.pdfCardRefs || this.pdfCardRefs.length === 0) return;

    this.isExportingPdf = true;
    this.cd.markForCheck();
    // The PDF is a printed page - always the light mode (also the charts, drawn again for it).
    const restoreTheme = this.uiTheme.isDark ? this.uiTheme.suspend() : null;

    try {
      const [{ default: html2canvas }, { jsPDF }] = await Promise.all([
        import('html2canvas'),
        import('jspdf'),
      ]);
      if (restoreTheme) await this.redrawCharts(true);

      const headerCanvas = await html2canvas(this.pdfHeaderRef.nativeElement, { scale: 2, backgroundColor: '#18181b', useCORS: true });
      const footerCanvas = await html2canvas(this.pdfFooterTitleRef.nativeElement, { scale: 2, backgroundColor: '#ffffff', useCORS: true });

      const cardCanvases: HTMLCanvasElement[] = [];
      for (const cardRef of this.pdfCardRefs.toArray()) {
        const el = cardRef.nativeElement;
        const prevBackground = el.style.background;
        const prevBorder = el.style.border;
        el.style.background = '#ffffff';
        el.style.border = '1px solid #e4e4e7';
        const canvas = await html2canvas(el, { scale: 2, backgroundColor: '#ffffff', useCORS: true });
        el.style.background = prevBackground;
        el.style.border = prevBorder;
        cardCanvases.push(canvas);
      }

      const pdf = new jsPDF({ orientation: 'p', unit: 'pt', format: 'a4' });
      const pageWidth = pdf.internal.pageSize.getWidth();
      const pageHeight = pdf.internal.pageSize.getHeight();
      const margin = 28;
      const usableWidth = pageWidth - margin * 2;
      const footerReserved = 34;
      const cardGap = 14;

      const headerImgHeight = (headerCanvas.height * pageWidth) / headerCanvas.width;
      const cardImgs = cardCanvases.map(c => ({ canvas: c, height: (c.height * usableWidth) / c.width }));

      type PageLayout = { hasHeader: boolean; cards: { canvas: HTMLCanvasElement; height: number }[] };
      const pages: PageLayout[] = [];
      let current: PageLayout = { hasHeader: true, cards: [] };
      let cursorY = headerImgHeight + cardGap;

      for (const item of cardImgs) {
        const limit = pageHeight - footerReserved;
        if (cursorY + item.height > limit && current.cards.length > 0) {
          pages.push(current);
          current = { hasHeader: false, cards: [] };
          cursorY = margin;
        }
        current.cards.push(item);
        cursorY += item.height + cardGap;
      }
      pages.push(current);

      pages.forEach((page, pageIndex) => {
        if (pageIndex > 0) pdf.addPage();

        let y = margin;
        if (page.hasHeader) {
          pdf.addImage(headerCanvas.toDataURL('image/png'), 'PNG', 0, 0, pageWidth, headerImgHeight);
          y = headerImgHeight + cardGap;
        }

        for (const item of page.cards) {
          pdf.addImage(item.canvas.toDataURL('image/png'), 'PNG', margin, y, usableWidth, item.height);
          y += item.height + cardGap;
        }

        this.drawPdfFooter(pdf, footerCanvas, pageWidth, pageHeight, margin, pageIndex + 1, pages.length);
      });

      pdf.save(`${this.reportFilename}.pdf`);
    } catch {
      this.alertDialogService.open(this.t('export_error_title'), this.t('export_error_message'), 'danger');
    } finally {
      if (restoreTheme) {
        restoreTheme();
        await this.redrawCharts(false);
      }
      this.isExportingPdf = false;
      this.cd.markForCheck();
    }
  }

  /**
   * @description Draws the charts again after the colour mode changed for the PDF.
   * @param forPdf true = without animation (captured right away).
   */
  private async redrawCharts(forPdf: boolean): Promise<void> {
    this.drawingForPdf = forPdf;
    this.cd.detectChanges();
    try {
      await this.renderCharts();
    } finally {
      this.drawingForPdf = false;
    }
  }

  private drawPdfFooter(pdf: any, footerCanvas: HTMLCanvasElement, pageWidth: number, pageHeight: number, margin: number, pageNum: number, totalPages: number): void {
    pdf.setDrawColor(228, 228, 231);
    pdf.line(margin, pageHeight - 26, pageWidth - margin, pageHeight - 26);

    const footerImgHeight = 12;
    const footerImgWidth = (footerCanvas.width * footerImgHeight) / footerCanvas.height;
    pdf.addImage(footerCanvas.toDataURL('image/png'), 'PNG', margin, pageHeight - 20, footerImgWidth, footerImgHeight);

    pdf.setFont('helvetica', 'normal');
    pdf.setFontSize(8);
    pdf.setTextColor(113, 113, 122);
    pdf.text(this.t('pdf_page_label').replace('{current}', String(pageNum)).replace('{total}', String(totalPages)), pageWidth - margin, pageHeight - 12, { align: 'right' });
  }

  // ── Closing ───────────────────────────────────────────────────────────

  /** @description Title of the window: "Charts and analyses — <table>". */
  get windowTitle(): string {
    const caption = this.tableCaption ? ` — ${this.tableCaption}` : '';
    return `${this.strings.report_title_prefix}${caption}`;
  }

  /** @description Closes the window (close button, Escape) - not while the PDF is being created. */
  onClose(): void {
    if (this.isExportingPdf) return;
    this.closed.emit();
  }
}
