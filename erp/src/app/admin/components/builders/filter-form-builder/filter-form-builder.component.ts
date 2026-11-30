/**
 * @file filter-form-builder.component.ts
 * @path src/app/admin/components/builders/filter-form-builder/filter-form-builder.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Filter builder of the admin lists ("Pole · Operátor · Hodnota", filter audit
 *   2026-11-30): a full-text search, quick toggles / choices (own parameters of the list), the
 *   conditions - one row = field, operator offered by the type of the field (FilterColumns),
 *   value - with the "a / nebo" each row gets (= of one field twice = any of the values, everything
 *   else together), and the sorting. A new row takes a value not used yet (0340: four rows
 *   "Událost = Přihlášení"); no title and no explanatory sentences in the panel. "Filtrovat"
 *   emits the WHOLE filter state of the page (filtersFromState), "Vymazat" asks the page for its
 *   default state.
 *
 *   The builder is rebuilt from the filters of the page on every change of `initialFilters`
 *   (stateFromFilters) - it never keeps a filter the page has dropped (F-01: the "errors only"
 *   preset came back after "Zobrazit vše") and a removed condition is gone (F-02).
 * @dependencies
 * - FormsModule: template-driven inputs.
 * - filter-conditions.ts: model, operators, conversion to / from the filters of a page.
 * - AdminLocalizationService: texts of the section `filter-form`.
 */

import { Component, Input, Output, EventEmitter, OnChanges, SimpleChanges, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { FilterColumns } from '../../../../shared/interfaces/filter-columns';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import {
  FilterBuilderState, FilterCondition, FilterKind, FilterOperator, MAX_CONDITIONS, OPERATOR_SYMBOLS, OPERATORS,
  defaultOperator, filtersFromState, isComplete, isQuick, joinOf, kindOf, stateFromFilters,
} from './filter-conditions';

/** @description One option of a select of the builder. */
interface BuilderOption { value: string; label: string; }

/** @description A row of the builder as the template shows it. */
interface ConditionRow {
  index: number;
  condition: FilterCondition;
  kind: FilterKind;
  join: '' | 'and' | 'or';
  operators: BuilderOption[];
  inputType: 'text' | 'number' | 'date';
  incomplete: boolean;
}

@Component({
  selector: 'app-filter-form-builder',
  standalone: true,
  imports: [FormsModule],
  templateUrl: './filter-form-builder.component.html',
  styleUrl: './filter-form-builder.component.css'
})
export class FilterFormBuilderComponent implements OnChanges {
  /** @description Filter fields of the page. */
  @Input() filterColumns: FilterColumns[] = [];
  /** @description Own title (default: translated "Filtry"). */
  @Input() filterFormTitle: string = '';
  /** @description Current filters of the page - the builder is rebuilt from them on every change. */
  @Input() initialFilters: any = {};
  /** @description Sorting when the filters have none. */
  @Input() initialSortBy: string = '';
  /** @description Sort direction when the filters have none. */
  @Input() initialSortDirection: 'asc' | 'desc' = 'desc';

  /** @description "Filtrovat": the whole filter state of the page. */
  @Output() filtersApplied = new EventEmitter<Record<string, string>>();
  /** @description "Vymazat": the page returns to its default filters. */
  @Output() filtersCleared = new EventEmitter<void>();
  /** @description The close button of the panel. */
  @Output() closed = new EventEmitter<void>();

  public readonly i18n = inject(AdminLocalizationService);

  /** @description Texts of the section `filter-form`. */
  public get strings(): any {
    return this.i18n.getMergedSection('filter-form');
  }

  /** @description Most rows (the API limit). */
  public readonly maxConditions = MAX_CONDITIONS;

  /** @description State being edited. */
  public state: FilterBuilderState = { conditions: [], search: '', quick: {}, sortBy: '', sortDirection: 'desc' };

  /** @description Rows of the template (rebuilt after every change of the state). */
  public rows: ConditionRow[] = [];

  /**
   * @description "Filtrovat" was pressed with a row that has no valid value - the note that such
   *   rows are not used shows until every row is complete (not before: an empty new row is normal).
   */
  public showIncompleteHint = false;

  ngOnChanges(changes: SimpleChanges): void {
    if (changes['initialFilters'] || changes['filterColumns'] || changes['initialSortBy'] || changes['initialSortDirection']) {
      this.state = stateFromFilters(this.initialFilters, this.filterColumns);
      if (!this.state.sortBy) this.state.sortBy = this.initialSortBy || '';
      if (!this.initialFilters?.sort_direction && this.initialSortDirection) this.state.sortDirection = this.initialSortDirection;
      this.rebuild();
    }
  }

  /** @description Fields offered for a condition. */
  get conditionFields(): FilterColumns[] {
    return this.filterColumns.filter(c => kindOf(c) !== null);
  }

  /** @description Quick toggles (checkboxes). */
  get quickToggles(): FilterColumns[] {
    return this.filterColumns.filter(c => isQuick(c) && c.type === 'checkbox');
  }

  /** @description Quick choices (selects with `quick`). */
  get quickChoices(): FilterColumns[] {
    return this.filterColumns.filter(c => isQuick(c) && c.type === 'select');
  }

  /** @description Fields offered in "Řadit podle". */
  get sortFields(): FilterColumns[] {
    return this.filterColumns.filter(c => c.canSort);
  }

  /** @description A row can still be added. */
  get canAdd(): boolean {
    return this.conditionFields.length > 0 && this.state.conditions.length < MAX_CONDITIONS;
  }

  /** @description Some row is not complete (it will not be sent). */
  get hasIncomplete(): boolean {
    return this.rows.some(r => r.incomplete);
  }

  /**
   * @description Adds a row with something not filtered yet: the first field that still has an
   *   unused value (a choice: the first value without its "=" row; another field: a field without
   *   a row), its default operator. When everything is used, the first field with no value.
   */
  addCondition(): void {
    if (!this.canAdd) return;
    const fields = this.conditionFields;
    let next: FilterCondition | null = null;
    for (const column of fields) {
      const kind = kindOf(column)!;
      if (kind === 'choice') {
        const value = this.unusedOption(column);
        if (value !== null) { next = { f: column.key, o: 'eq', v: value }; break; }
      } else if (!this.state.conditions.some(c => c.f === column.key)) {
        next = { f: column.key, o: defaultOperator(kind), v: '' };
        break;
      }
    }
    const first = fields[0];
    this.state.conditions = [...this.state.conditions, next ?? { f: first.key, o: defaultOperator(kindOf(first)!), v: '' }];
    this.rebuild();
  }

  /** @description Removes a row. */
  removeCondition(index: number): void {
    this.state.conditions = this.state.conditions.filter((_, i) => i !== index);
    this.rebuild();
  }

  /**
   * @description A new field of a row: its default operator, the value reset (a choice: its first
   *   value not used by another row).
   */
  changeField(index: number, key: string): void {
    const column = this.column(key);
    if (!column) return;
    const kind = kindOf(column)!;
    const value = kind === 'choice' ? (this.unusedOption(column, index) ?? this.optionsOf(column)[0]?.value ?? '') : '';
    this.patch(index, { f: key, o: defaultOperator(kind), v: value });
  }

  /** @description A new operator of a row. */
  changeOperator(index: number, op: string): void {
    this.patch(index, { o: op as FilterOperator });
  }

  /** @description A new value of a row. */
  changeValue(index: number, value: string): void {
    this.patch(index, { v: value ?? '' });
  }

  /** @description A quick toggle switched. */
  toggleQuick(key: string, on: boolean): void {
    this.state.quick = { ...this.state.quick, [key]: on ? 'true' : '' };
  }

  /** @description A quick choice changed. */
  setQuick(key: string, value: string): void {
    this.state.quick = { ...this.state.quick, [key]: value ?? '' };
  }

  /** @description "Filtrovat": emits the whole filter state of the page. */
  applyFilters(): void {
    this.showIncompleteHint = this.hasIncomplete;
    this.filtersApplied.emit(filtersFromState(this.state, this.filterColumns));
  }

  /** @description "Vymazat": the page returns to its defaults (the builder follows `initialFilters`). */
  clearFilters(): void {
    this.state = { conditions: [], search: '', quick: {}, sortBy: this.initialSortBy || '', sortDirection: this.initialSortDirection || 'desc' };
    this.rebuild();
    this.filtersCleared.emit();
  }

  /** @description The close button of the panel. */
  onClose(): void {
    this.closed.emit();
  }

  /** @description Text of the join of a row. */
  joinText(join: '' | 'and' | 'or'): string {
    if (!join) return '';
    return join === 'or' ? (this.strings?.join_or ?? 'nebo') : (this.strings?.join_and ?? 'a');
  }

  /** @description Options of a select field as {value, label}. */
  optionsOf(column: FilterColumns): BuilderOption[] {
    return (column.options ?? []).map((o: any) => o && typeof o === 'object'
      ? { value: String(o.value), label: String(o.label) }
      : { value: String(o), label: String(o) });
  }

  /**
   * @description Options of the value of a choice row - read from the field every time, because a
   *   page fills some options later (categories, suppliers, roles, administrators).
   */
  rowOptions(row: ConditionRow): BuilderOption[] {
    const column = this.column(row.condition.f);
    return column ? this.optionsOf(column) : [];
  }

  /** @description Updates one row and rebuilds the rows. */
  private patch(index: number, change: Partial<FilterCondition>): void {
    this.state.conditions = this.state.conditions.map((c, i) => i === index ? { ...c, ...change } : c);
    this.rebuild();
  }

  /** @description Filter field by its key. */
  private column(key: string): FilterColumns | undefined {
    return this.filterColumns.find(c => c.key === key);
  }

  /**
   * @description First option of a choice field with no "=" row yet (other than `except`), or
   *   null when all are used.
   * @param column Choice field.
   * @param except Index of the row being changed (its own value does not count).
   */
  private unusedOption(column: FilterColumns, except = -1): string | null {
    const used = new Set(this.state.conditions
      .filter((c, i) => i !== except && c.f === column.key && c.o === 'eq')
      .map(c => c.v));
    return this.optionsOf(column).find(o => !used.has(o.value))?.value ?? null;
  }

  /** @description Rows of the template from the state. */
  private rebuild(): void {
    const s = this.strings ?? {};
    this.rows = this.state.conditions.map((condition, index) => {
      const column = this.column(condition.f);
      const kind = (column && kindOf(column)) || 'text';
      return {
        index,
        condition,
        kind,
        join: joinOf(this.state.conditions, index),
        operators: OPERATORS[kind].map(op => ({ value: op, label: OPERATOR_SYMBOLS[op] ?? (s['op_' + op] ?? op) })),
        inputType: kind === 'number' ? 'number' : kind === 'date' ? 'date' : 'text',
        incomplete: !isComplete(condition, column ? kindOf(column) : null),
      };
    });
    if (!this.hasIncomplete) this.showIncompleteHint = false;
  }

  /** @description Stable identity of a row for `@for`. */
  trackRow(_: number, row: ConditionRow): number {
    return row.index;
  }
}
