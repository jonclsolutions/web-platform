/**
 * @file filter-conditions.ts
 * @path src/app/admin/components/builders/filter-form-builder/filter-conditions.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Model of the filter builder of the admin lists ("Pole · Operátor · Hodnota",
 *   filter audit 2026-11-30): the conditions, their operators by the type of the field, the
 *   `conditions` parameter of the API (App\Support\Http\ListFilter - a JSON list
 *   `[{"f":"status","o":"eq","v":"done"}]`) and the conversion between the filters of a page and
 *   the state of the builder.
 *
 *   The rule of the builder (the same in the API): conditions "=" of ONE field mean "any of these
 *   values" (nebo), everything else must hold together (a).
 *
 *   The filters of a page are ONE state (BaseDataComponent.filters): the builder rebuilds itself
 *   from them on every change and emits them whole - a field emptied or a condition removed is
 *   gone (filter audit F-01, F-02: the old form merged into the page state, so a removed filter or
 *   the "errors only" preset came back with the next "Filtrovat").
 * @dependencies FilterColumns, Core.FilterParams.
 */

import { FilterColumns } from '../../../../shared/interfaces/filter-columns';

/** @description Operator of a condition (the token of the API). */
export type FilterOperator = 'eq' | 'ne' | 'gt' | 'gte' | 'lt' | 'lte' | 'contains' | 'starts';

/** @description Kind of a field in the builder. */
export type FilterKind = 'number' | 'date' | 'choice' | 'text';

/** @description One condition - field, operator, value (as the API takes it). */
export interface FilterCondition {
  f: string;
  o: FilterOperator;
  v: string;
}

/** @description Query parameter of the conditions (ListFilter::PARAM of the API). */
export const CONDITIONS_PARAM = 'conditions';

/** @description Parameter of the full-text search (all lists). */
export const SEARCH_PARAM = 'search';

/** @description Most conditions the API takes (ListFilter::MAX_CONDITIONS). */
export const MAX_CONDITIONS = 20;

/** @description Longest value of one condition (ListFilter::MAX_VALUE_LENGTH). */
export const MAX_VALUE_LENGTH = 200;

/** @description Operators each kind offers, in the order of the select (ListFilter::OPERATORS). */
export const OPERATORS: Record<FilterKind, FilterOperator[]> = {
  number: ['eq', 'ne', 'gt', 'gte', 'lt', 'lte'],
  date: ['eq', 'gt', 'gte', 'lt', 'lte'],
  choice: ['eq', 'ne'],
  text: ['contains', 'eq', 'starts'],
};

/** @description Symbol of an operator in the select (texts are translated: `op_contains`, `op_starts`). */
export const OPERATOR_SYMBOLS: Partial<Record<FilterOperator, string>> = {
  eq: '=', ne: '≠', gt: '>', gte: '≥', lt: '<', lte: '≤',
};

/** @description Keys of the filters that are not fields of the builder (page, sorting, own parameters). */
const RESERVED = new Set(['sort_by', 'sort_direction', 'page', 'per_page', 'only_trashed', 'export', 'no_pagination', CONDITIONS_PARAM, SEARCH_PARAM]);

/**
 * @description Kind of a filter field as a condition, or null for a field that is not one
 *   (quick toggle / choice, sorting-only).
 * @param column Filter field of the page.
 * @returns The kind, null for checkbox, quick select and hidden.
 */
export function kindOf(column: FilterColumns): FilterKind | null {
  if (column.type === 'hidden' || column.type === 'checkbox' || column.quick) return null;
  if (column.type === 'number') return 'number';
  if (column.type === 'date') return 'date';
  if (column.type === 'select') return 'choice';
  return 'text';
}

/**
 * @description Whether a field is a quick one (above the conditions, sent as its own parameter).
 * @param column Filter field of the page.
 */
export function isQuick(column: FilterColumns): boolean {
  return column.type === 'checkbox' || (column.type === 'select' && !!column.quick);
}

/**
 * @description The default operator of a kind - "contains" for a text, "=" otherwise.
 */
export function defaultOperator(kind: FilterKind): FilterOperator {
  return OPERATORS[kind][0];
}

/**
 * @description The conditions of the `conditions` parameter (a broken or foreign value gives none).
 * @param raw Value of the parameter.
 * @returns Valid conditions only.
 */
export function decodeConditions(raw: unknown): FilterCondition[] {
  if (typeof raw !== 'string' || raw === '') return [];
  try {
    const list = JSON.parse(raw);
    if (!Array.isArray(list)) return [];
    return list
      .filter(c => c && typeof c.f === 'string' && typeof c.o === 'string' && (typeof c.v === 'string' || typeof c.v === 'number'))
      .map(c => ({ f: c.f, o: c.o as FilterOperator, v: String(c.v) }));
  } catch {
    return [];
  }
}

/**
 * @description The `conditions` parameter of the conditions (undefined = none).
 */
export function encodeConditions(conditions: FilterCondition[]): string | undefined {
  return conditions.length ? JSON.stringify(conditions.map(c => ({ f: c.f, o: c.o, v: c.v }))) : undefined;
}

/**
 * @description Whether a condition is complete for the API: a value of 1-200 characters, a number
 *   for a number field, a day for a date field. Incomplete rows are not sent.
 * @param condition Condition of a row.
 * @param kind Kind of its field.
 */
export function isComplete(condition: FilterCondition, kind: FilterKind | null): boolean {
  const value = (condition.v ?? '').trim();
  if (!kind || !value || value.length > MAX_VALUE_LENGTH || !OPERATORS[kind].includes(condition.o)) return false;
  if (kind === 'number') return value !== '' && !isNaN(Number(value));
  if (kind === 'date') return /^\d{4}-\d{2}-\d{2}$/.test(value);
  return true;
}

/**
 * @description Join word of a row ("a" / "nebo") as the API combines it: the first row has none, a
 *   "=" of a field that had a "=" before is "nebo", anything else "a".
 * @param conditions All rows.
 * @param index Row.
 * @returns '' | 'and' | 'or'.
 */
export function joinOf(conditions: FilterCondition[], index: number): '' | 'and' | 'or' {
  if (index === 0) return '';
  const row = conditions[index];
  const anyBefore = row.o === 'eq' && conditions.slice(0, index).some(c => c.f === row.f && c.o === 'eq');
  return anyBefore ? 'or' : 'and';
}

/** @description State of the builder. */
export interface FilterBuilderState {
  conditions: FilterCondition[];
  search: string;
  /** @description Values of the quick fields ('' = off). */
  quick: Record<string, string>;
  sortBy: string;
  sortDirection: 'asc' | 'desc';
}

/**
 * @description State of the builder from the filters of a page. Besides `conditions`, a field key
 *   set directly (a link, "show everything of this user", an old saved address) becomes a
 *   condition ("=" for numbers / choices / dates, "contains" for texts) - the next "Filtrovat"
 *   sends it as a condition.
 * @param filters Filters of the page.
 * @param columns Filter fields of the page.
 */
export function stateFromFilters(filters: Record<string, unknown> | null | undefined, columns: FilterColumns[]): FilterBuilderState {
  const f = filters ?? {};
  const byKey = new Map(columns.map(c => [c.key, c]));
  const conditions = decodeConditions(f[CONDITIONS_PARAM]).filter(c => {
    const column = byKey.get(c.f);
    return !!column && isComplete(c, kindOf(column));
  });

  const quick: Record<string, string> = {};
  for (const column of columns) {
    const value = f[column.key];
    const set = value !== undefined && value !== null && value !== '' && value !== false;
    if (isQuick(column)) {
      quick[column.key] = set ? String(value) : '';
      continue;
    }
    const kind = kindOf(column);
    if (!kind || !set || RESERVED.has(column.key)) continue;
    const condition: FilterCondition = { f: column.key, o: kind === 'text' ? 'contains' : 'eq', v: String(value) };
    if (isComplete(condition, kind)) conditions.push(condition);
  }

  const direction = f['sort_direction'] === 'asc' || f['sort_direction'] === 'desc' ? f['sort_direction'] : 'desc';
  return {
    conditions,
    search: typeof f[SEARCH_PARAM] === 'string' ? (f[SEARCH_PARAM] as string) : '',
    quick,
    sortBy: typeof f['sort_by'] === 'string' ? (f['sort_by'] as string) : '',
    sortDirection: direction as 'asc' | 'desc',
  };
}

/**
 * @description Filters of a page from the state of the builder - the WHOLE filter state: the
 *   complete conditions (an exact duplicate only once), the search, every quick field ('' when
 *   off - the page then drops it), the sorting. Field keys set directly before are not repeated
 *   (they are conditions now).
 * @param state State of the builder.
 * @param columns Filter fields of the page.
 */
export function filtersFromState(state: FilterBuilderState, columns: FilterColumns[]): Record<string, string> {
  const byKey = new Map(columns.map(c => [c.key, c]));
  const complete = state.conditions
    .filter(c => { const column = byKey.get(c.f); return !!column && isComplete(c, kindOf(column)); })
    .map(c => ({ ...c, v: c.v.trim() }))
    .filter((c, i, all) => all.findIndex(o => o.f === c.f && o.o === c.o && o.v === c.v) === i)
    .slice(0, MAX_CONDITIONS);

  const out: Record<string, string> = {};
  const encoded = encodeConditions(complete);
  if (encoded) out[CONDITIONS_PARAM] = encoded;
  if (state.search.trim()) out[SEARCH_PARAM] = state.search.trim();
  for (const column of columns) {
    if (isQuick(column)) out[column.key] = state.quick[column.key] ?? '';
  }
  if (state.sortBy) out['sort_by'] = state.sortBy;
  out['sort_direction'] = state.sortDirection;
  return out;
}

/**
 * @description Number of active filters of a page (the badge of the "Filtry" button): the
 *   conditions, the search, the quick fields that are on and a link preset.
 * @param filters Filters of the page.
 */
export function activeFilterCount(filters: Record<string, unknown> | null | undefined): number {
  const f = filters ?? {};
  let count = decodeConditions(f[CONDITIONS_PARAM]).length;
  for (const [key, value] of Object.entries(f)) {
    if (key === CONDITIONS_PARAM || (RESERVED.has(key) && key !== SEARCH_PARAM)) continue;
    if (value !== undefined && value !== null && value !== '' && value !== false) count++;
  }
  return count;
}
