/**
 * @file graph-format.ts
 * @path src/app/shared/interfaces/graph-format.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shared types and static UI metadata for the generic report/graph
 * builder (GraphBuilderComponent).
 * @dependencies
 * - AdminLocalizationService: i18n lookup for chart-mode labels/descriptions
 *   (section `graph-builder`), passed into the factory functions below.
 * - ItemDetailsColumns: the `chartable` detail columns of a page (graphColumnsOf()).
 */

import type { AdminLocalizationService } from '../../core/services/admin-localization.service';
import type { ItemDetailsColumns } from './item-details-columns';

/** i18n section holding all chart-mode texts (shared with GraphBuilderComponent). */
const SECTION = 'graph-builder';

export type DistributionChartType = 'bar' | 'pie' | 'doughnut' | 'radar' | 'polarArea';
export type ColumnChartMode = DistributionChartType | 'trend';
export type MetricChartMode = 'bar' | 'line';

export interface ChartModeOption<T extends string> {
  value: T;
  label: string;
  description: string;
  icon: string;
}

/**
 * @description Canonical (NEVER translated) chart-mode keys offered to every
 * CATEGORICAL (`aggregation: 'count'`) column in the sidebar's per-column chart-type
 * picker. Order = order in the select.
 */
export const COLUMN_CHART_MODE_VALUES: ColumnChartMode[] = ['bar', 'pie', 'doughnut', 'radar', 'polarArea', 'trend'];

/**
 * @description Canonical chart-mode keys offered to every NUMERIC
 * (`aggregation: 'sum' | 'avg'`) column - such columns have no meaningful
 * "distribution" (they aren't categories), they are always a value plotted over time;
 * only the visual style (line vs bar) is a real choice.
 */
export const METRIC_CHART_MODE_VALUES: MetricChartMode[] = ['line', 'bar'];

/** @description value -> i18n key of the option LABEL (section `graph-builder`). */
const COLUMN_CHART_MODE_LABEL_KEYS: Record<ColumnChartMode, string> = {
  bar: 'column_mode_bar',
  pie: 'column_mode_pie',
  doughnut: 'column_mode_doughnut',
  radar: 'column_mode_radar',
  polarArea: 'column_mode_polarArea',
  trend: 'column_mode_trend',
};

/** @description value -> i18n key of the option DESCRIPTION / tooltip (section `graph-builder`). */
const COLUMN_CHART_MODE_DESCRIPTION_KEYS: Record<ColumnChartMode, string> = {
  bar: 'column_mode_bar_desc',
  pie: 'column_mode_pie_desc',
  doughnut: 'column_mode_doughnut_desc',
  radar: 'column_mode_radar_desc',
  polarArea: 'column_mode_polarArea_desc',
  trend: 'column_mode_trend_desc',
};

/** @description value -> i18n key of the option LABEL (section `graph-builder`). */
const METRIC_CHART_MODE_LABEL_KEYS: Record<MetricChartMode, string> = {
  line: 'metric_mode_line',
  bar: 'metric_mode_bar',
};

/** @description value -> i18n key of the option DESCRIPTION / tooltip (section `graph-builder`). */
const METRIC_CHART_MODE_DESCRIPTION_KEYS: Record<MetricChartMode, string> = {
  line: 'metric_mode_line_desc',
  bar: 'metric_mode_bar_desc',
};

/**
 * @description Icons follow the same inline-SVG, stroke-based convention as
 * EXPORT_FORMAT_OPTIONS (export-format.ts) - 24x24, no viewBox, sized purely via CSS.
 * Language-neutral, therefore static. Shared by column and metric modes with the same key.
 */
const CHART_MODE_ICONS: Record<ColumnChartMode | MetricChartMode, string> = {
  bar: `<svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="20" x2="12" y2="10"/><line x1="18" y1="20" x2="18" y2="4"/><line x1="6" y1="20" x2="6" y2="16"/></svg>`,
  pie: `<svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.21 15.89A10 10 0 1 1 8 2.83"/><path d="M22 12A10 10 0 0 0 12 2v10z"/></svg>`,
  doughnut: `<svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="3.4"/></svg>`,
  radar: `<svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 21 8.5 17.5 20 6.5 20 3 8.5"/><polygon points="12 7 16.5 10.2 14.8 15.5 9.2 15.5 7.5 10.2"/></svg>`,
  polarArea: `<svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><line x1="12" y1="12" x2="12" y2="3"/><line x1="12" y1="12" x2="19.5" y2="16.5"/><line x1="12" y1="12" x2="4.5" y2="16.5"/></svg>`,
  trend: `<svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 17 9 11 13 15 21 6"/><polyline points="15 6 21 6 21 12"/></svg>`,
  line: `<svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 17 9 11 13 15 21 6"/><polyline points="15 6 21 6 21 12"/></svg>`,
};

/**
 * @description Shared mapper: canonical values -> translated `ChartModeOption`s.
 * Missing i18n keys resolve to `'Cannot load text'` (AdminLocalizationService
 * convention), never to a hidden Czech fallback.
 */
function mapChartModeOptions<T extends ColumnChartMode | MetricChartMode>(
  values: T[],
  labelKeys: Record<T, string>,
  descriptionKeys: Record<T, string>,
  i18n: AdminLocalizationService
): ChartModeOption<T>[] {
  return values.map(value => ({
    value,
    label: i18n.getValue(`${SECTION}.${labelKeys[value]}`),
    description: i18n.getValue(`${SECTION}.${descriptionKeys[value]}`),
    icon: CHART_MODE_ICONS[value],
  }));
}

/**
 * @description Translated chart-type options for CATEGORICAL columns.
 * @usage Call inside a `translations$` subscribe and store the result in a plain field
 * (not a getter) - see GraphBuilderComponent.
 */
export function createColumnChartModeOptions(i18n: AdminLocalizationService): ChartModeOption<ColumnChartMode>[] {
  return mapChartModeOptions(COLUMN_CHART_MODE_VALUES, COLUMN_CHART_MODE_LABEL_KEYS, COLUMN_CHART_MODE_DESCRIPTION_KEYS, i18n);
}

/**
 * @description Translated chart-type options for NUMERIC (sum/avg) columns.
 * @usage Same as `createColumnChartModeOptions()`.
 */
export function createMetricChartModeOptions(i18n: AdminLocalizationService): ChartModeOption<MetricChartMode>[] {
  return mapChartModeOptions(METRIC_CHART_MODE_VALUES, METRIC_CHART_MODE_LABEL_KEYS, METRIC_CHART_MODE_DESCRIPTION_KEYS, i18n);
}

/**
 * @description Reduced column shape offered to the report builder's sidebar.
 * @property possibleValues Optional COMPLETE list of the values the field can take (typically
 * the same constant as the `<select>` of the form field / filter). When filled in,
 * `GraphBuilderComponent` adds to the value catalog also the values that never occur in the
 * data (with count 0) - without it only the really observed values are shown.
 */
export interface GraphColumnOption {
  key: string;
  label: string;
  aggregation: 'count' | 'sum' | 'avg';
  possibleValues?: string[];
  /** Translated label of a stored value (`in_progress` → "Rozpracováno") - the charts never show technical values. */
  valueLabels?: Record<string, string>;
  /** A yes / no column (values 1 / 0) - shown as "Ano" / "Ne" of the report. */
  boolean?: boolean;
}

/** Any page definition that may carry translated `{ value, label }` options of a field. */
interface OptionSource {
  key?: string;
  column_name?: string;
  options?: unknown[];
}

/**
 * @description The chart columns of a page - its detail columns marked `chartable`, with the
 *   translated labels of their values taken from the page's own select options (form fields,
 *   filters, table columns - the first definition of the same field with `{ value, label }`
 *   options wins). The one mapping shared by every page with charts (was copied into each).
 * @param details Detail columns of the page.
 * @param optionSources Definitions that may carry the options (form fields, filter columns, …).
 * @returns The columns for GraphBuilderComponent.
 * @usage `this.graphColumns = graphColumnsOf(this.detailsColumns, this.formFields, this.filterColumns);`
 */
export function graphColumnsOf(details: ItemDetailsColumns[], ...optionSources: OptionSource[][]): GraphColumnOption[] {
  return details
    .filter(col => col.chartable === true)
    .map(col => {
      const labels: Record<string, string> = {};
      for (const source of optionSources) {
        const def = (source ?? []).find(d => (d.key ?? d.column_name) === col.key && Array.isArray(d.options) && d.options.length > 0);
        for (const option of (def?.options ?? []) as unknown[]) {
          if (option && typeof option === 'object' && 'value' in option && 'label' in option) {
            const { value, label } = option as { value: unknown; label: unknown };
            if (labels[String(value)] === undefined) labels[String(value)] = String(label);
          }
        }
        if (def) break;
      }
      const possible = col.chartPossibleValues;
      const isBoolean = col.type === 'boolean' || (!!possible && possible.length === 2 && possible.includes('1') && possible.includes('0'));
      const option: GraphColumnOption = {
        key: col.key,
        label: col.displayName,
        aggregation: col.chartAggregation ?? 'count',
        possibleValues: possible,
      };
      if (Object.keys(labels).length) option.valueLabels = labels;
      if (isBoolean) option.boolean = true;
      return option;
    });
}
