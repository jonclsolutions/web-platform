/**
 * @file filter-form-builder.component.spec.ts
 * @path src/app/admin/components/builders/filter-form-builder/filter-form-builder.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of FilterFormBuilderComponent - the filter builder of the admin lists
 *   ("Pole · Operátor · Hodnota", filter audit 2026-11-30): rebuilding from the filters of the page,
 *   rows with unused values and their operators, "a / nebo", duplicates, quick fields, the whole
 *   filter state on "Filtrovat", clearing, a panel without title and sentences (0340).
 * @dependencies
 * - src/testing/admin-test-helpers.ts (i18n stub: a text is '<section>.<key>').
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { SimpleChange } from '@angular/core';
import { FilterFormBuilderComponent } from './filter-form-builder.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('FilterFormBuilderComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<FilterFormBuilderComponent>;
  let component: FilterFormBuilderComponent;

  const columns = [
    { key: 'status', header: 'Stav', type: 'select', options: [{ value: 'done', label: 'Dokončeno' }, { value: 'cancelled', label: 'Zrušeno' }], canSort: true },
    { key: 'email', header: 'Email', type: 'text', canSort: true },
    { key: 'id', header: 'ID', type: 'number', canSort: true },
    { key: 'created_at', header: 'Vytvořeno', type: 'date', canSort: true },
    { key: 'unread', header: 'Nepřečtené', type: 'checkbox', canSort: false },
    { key: 'preset', header: 'Pozornost', type: 'select', quick: true, options: [{ value: 'overdue', label: 'Po termínu' }], canSort: false },
    { key: 'price_eur', header: 'Cena', type: 'hidden', canSort: true },
  ] as any[];

  /** Sets the filters of the page as the page does (a new object = ngOnChanges). */
  const setFilters = (filters: any) => {
    component.filterColumns = columns;
    component.initialFilters = filters;
    component.ngOnChanges({ initialFilters: new SimpleChange(undefined, filters, false), filterColumns: new SimpleChange(undefined, columns, false) });
    fixture.detectChanges();
  };

  const conditionsOf = (filters: any) => JSON.parse(filters.conditions);

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [FilterFormBuilderComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(FilterFormBuilderComponent);
    component = fixture.componentInstance;
  });

  /**
   * @description The builder shows the conditions, search, quick fields and sorting of the page.
   * @input conditions [status=done, email contains "@firma"], search "x", unread, preset overdue, sort id asc.
   * @output 2 rows, joins '' / 'and', search "x", quick unread 'true' + preset 'overdue', sort id asc.
   */
  it('rebuilds itself from the filters of the page', () => {
    setFilters({
      conditions: JSON.stringify([{ f: 'status', o: 'eq', v: 'done' }, { f: 'email', o: 'contains', v: '@firma' }]),
      search: 'x', unread: 'true', preset: 'overdue', sort_by: 'id', sort_direction: 'asc',
    });
    expect(component.rows.map(r => [r.condition.f, r.condition.o, r.join])).toEqual([['status', 'eq', ''], ['email', 'contains', 'and']]);
    expect(component.state.search).toBe('x');
    expect(component.state.quick).toEqual({ unread: 'true', preset: 'overdue' });
    expect(component.state.sortBy).toBe('id');
    expect(component.state.sortDirection).toBe('asc');
  });

  /**
   * @description A filter the page dropped is gone from the builder (F-01: "Jen chyby" came back).
   * @input Filters with preset → filters without it; then "Filtrovat".
   * @output The emitted state has preset '' (off) - the page drops it.
   */
  it('never keeps a filter the page has dropped', () => {
    setFilters({ preset: 'overdue', sort_by: 'id', sort_direction: 'desc' });
    setFilters({ sort_by: 'id', sort_direction: 'desc' });
    const emitted: any[] = [];
    component.filtersApplied.subscribe(f => emitted.push(f));
    component.applyFilters();
    expect(emitted[0].preset).toBe('');
    expect(emitted[0].conditions).toBeUndefined();
  });

  /**
   * @description Rows: a new row takes something not filtered yet - the next unused value of a
   *   choice ("=") and, when all are used, the next field without a row; operators follow the type;
   *   "=" of one field twice is "nebo"; a field changed to a choice takes its unused value.
   * @input add ×4 (status has 2 values); change the 4th row to status.
   * @output status = done; status = cancelled (or); email contains '' (and, incomplete); id = '';
   *   4th → status = done again (all used: the first value); operators of email contains / = / starts.
   */
  it('adds rows with values not used yet and the joins of the API', () => {
    setFilters({});
    component.addCondition();
    component.addCondition();
    component.addCondition();
    component.addCondition();

    expect(component.rows.map(r => [r.condition.f, r.condition.o, r.condition.v, r.join])).toEqual([
      ['status', 'eq', 'done', ''], ['status', 'eq', 'cancelled', 'or'], ['email', 'contains', '', 'and'], ['id', 'eq', '', 'and'],
    ]);
    expect(component.rows[2].operators.map(o => o.value)).toEqual(['contains', 'eq', 'starts']);
    expect(component.rows[2].incomplete).toBeTrue();
    expect(component.hasIncomplete).toBeTrue();

    component.removeCondition(1);
    component.changeField(2, 'status');
    expect(component.rows[2].condition).toEqual({ f: 'status', o: 'eq', v: 'cancelled' });
  });

  /**
   * @description When every field has a row (all values of a choice used), a new row is the first
   *   field with no value - never a copy of an existing row.
   * @input status done + cancelled, email, id, created_at; add.
   * @output 6th row status = '' (incomplete, not sent).
   */
  it('never adds a copy of a row', () => {
    setFilters({ conditions: JSON.stringify([
      { f: 'status', o: 'eq', v: 'done' }, { f: 'status', o: 'eq', v: 'cancelled' }, { f: 'email', o: 'contains', v: 'x' },
      { f: 'id', o: 'eq', v: '1' }, { f: 'created_at', o: 'gte', v: '2026-11-01' },
    ]) });
    component.addCondition();
    expect(component.rows[5].condition).toEqual({ f: 'status', o: 'eq', v: '' });
    expect(component.rows[5].incomplete).toBeTrue();
  });

  /**
   * @description "Filtrovat" emits the whole state: complete rows only, search, quick fields, sorting.
   * @input status=done, status=cancelled, id > 'abc' (incomplete), created ≥ day; search; preset; sort id desc.
   * @output conditions of the 3 complete rows, search, preset, unread '', sort.
   */
  it('emits the whole filter state with the complete rows', () => {
    setFilters({ sort_by: 'id', sort_direction: 'desc' });
    component.state.conditions = [
      { f: 'status', o: 'eq', v: 'done' }, { f: 'status', o: 'eq', v: 'cancelled' },
      { f: 'id', o: 'gt', v: 'abc' }, { f: 'created_at', o: 'gte', v: '2026-11-01' },
    ];
    component.state.search = '  novak ';
    component.setQuick('preset', 'overdue');
    const emitted: any[] = [];
    component.filtersApplied.subscribe(f => emitted.push(f));
    component.applyFilters();

    expect(conditionsOf(emitted[0])).toEqual([
      { f: 'status', o: 'eq', v: 'done' }, { f: 'status', o: 'eq', v: 'cancelled' }, { f: 'created_at', o: 'gte', v: '2026-11-01' },
    ]);
    expect(emitted[0]).toEqual(jasmine.objectContaining({ search: 'novak', preset: 'overdue', unread: '', sort_by: 'id', sort_direction: 'desc' }));
  });

  /**
   * @description Exact duplicates (e.g. from an old address) are sent once.
   * @input status=done twice, email contains x.
   * @output conditions [status=done, email contains x].
   */
  it('sends a duplicate condition once', () => {
    setFilters({ conditions: JSON.stringify([{ f: 'status', o: 'eq', v: 'done' }, { f: 'status', o: 'eq', v: 'done' }, { f: 'email', o: 'contains', v: 'x' }]) });
    const emitted: any[] = [];
    component.filtersApplied.subscribe(f => emitted.push(f));
    component.applyFilters();
    expect(conditionsOf(emitted[0])).toEqual([{ f: 'status', o: 'eq', v: 'done' }, { f: 'email', o: 'contains', v: 'x' }]);
  });

  /**
   * @description Fields: conditions exclude quick and hidden ones; sorting takes canSort ones.
   * @input The columns of the spec.
   * @output Condition fields status, email, id, created_at; quick toggles unread; choices preset; sort 5.
   */
  it('splits the fields into conditions, quick fields and sorting', () => {
    setFilters({});
    expect(component.conditionFields.map(c => c.key)).toEqual(['status', 'email', 'id', 'created_at']);
    expect(component.quickToggles.map(c => c.key)).toEqual(['unread']);
    expect(component.quickChoices.map(c => c.key)).toEqual(['preset']);
    expect(component.sortFields.map(c => c.key)).toEqual(['status', 'email', 'id', 'created_at', 'price_eur']);
  });

  /**
   * @description "Vymazat" empties the builder and asks the page for its defaults.
   * @input A row and a search, then clearFilters().
   * @output No rows, no search, filtersCleared emitted once.
   */
  it('clears the builder and emits filtersCleared', () => {
    setFilters({ search: 'x', conditions: JSON.stringify([{ f: 'id', o: 'eq', v: '5' }]) });
    const spy = jasmine.createSpy('cleared');
    component.filtersCleared.subscribe(spy);
    component.clearFilters();
    expect(component.rows.length).toBe(0);
    expect(component.state.search).toBe('');
    expect(spy).toHaveBeenCalledTimes(1);
  });

  /**
   * @description Removing a row removes it from the next "Filtrovat" (F-02).
   * @input Filters with status=done and id=5; remove the first row; apply.
   * @output conditions only id=5.
   */
  it('a removed row is not sent again', () => {
    setFilters({ conditions: JSON.stringify([{ f: 'status', o: 'eq', v: 'done' }, { f: 'id', o: 'eq', v: '5' }]) });
    component.removeCondition(0);
    const emitted: any[] = [];
    component.filtersApplied.subscribe(f => emitted.push(f));
    component.applyFilters();
    expect(conditionsOf(emitted[0])).toEqual([{ f: 'id', o: 'eq', v: '5' }]);
  });

  /**
   * @description The template: no title and no explanatory sentences (0340), only the close
   *   button; compact rows (0341: "+ Přidat podmínku" in the bottom row with sorting and the
   *   buttons, the search label and column headers for screen readers only; 0342: the collapse
   *   button in the search row, `has-quick` with quick fields); rows with selects,
   *   the add button - disabled at 20 rows with a note.
   * @input 1 row; then 20 rows.
   * @output no title / summary / hint; add + sort in the footer; hidden labels; 1 .filter-condition
   *   (+ head), button enabled; 20 rows →
   *   disabled and the hint max_reached.
   */
  it('renders the rows and limits them to 20', () => {
    setFilters({ conditions: JSON.stringify([{ f: 'id', o: 'eq', v: '5' }]) });
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelector('.filter-form-title')).toBeNull();
    expect(el.querySelector('.filter-summary')).toBeNull();
    expect(el.querySelector('.filter-hint')).toBeNull();
    expect(el.querySelector('.filter-top .filter-form-close-btn')).not.toBeNull();
    expect(el.querySelector('.filter-top')!.classList).toContain('has-quick');
    // Compact desktop (0341): add + sorting + buttons in one bottom row, labels only for screen readers.
    expect(el.querySelector('.filter-footer .filter-add')).not.toBeNull();
    expect(el.querySelector('.filter-footer .filter-sort')).not.toBeNull();
    expect(el.querySelector('label[for="filterGlobalSearch"]')!.classList).toContain('filter-sr-only');
    expect(el.querySelector('.filter-condition-head')!.classList).toContain('filter-sr-only');
    expect(el.querySelectorAll('.filter-condition:not(.filter-condition-head)').length).toBe(1);
    expect((el.querySelector('.filter-add') as HTMLButtonElement).disabled).toBeFalse();

    setFilters({ conditions: JSON.stringify(Array.from({ length: 20 }, () => ({ f: 'id', o: 'eq', v: '5' }))) });
    expect((el.querySelector('.filter-add') as HTMLButtonElement).disabled).toBeTrue();
    expect(el.querySelector('.filter-hint')!.textContent!.trim()).toBe('filter-form.max_reached');
  });

  /**
   * @description An empty new row is normal - the note "rows without a value are not used" shows
   *   only after "Filtrovat" with such a row and goes when the row is complete.
   * @input add a text row (empty); apply; fill the value.
   * @output no note → note incomplete_hint → no note.
   */
  it('warns about an unfinished row only after Filtrovat', () => {
    setFilters({ conditions: JSON.stringify([{ f: 'status', o: 'eq', v: 'done' }, { f: 'status', o: 'eq', v: 'cancelled' }]) });
    const el: HTMLElement = fixture.nativeElement;
    component.addCondition();
    fixture.detectChanges();
    expect(el.querySelector('.filter-hint.warn')).toBeNull();
    component.applyFilters();
    fixture.detectChanges();
    expect(el.querySelector('.filter-hint.warn')!.textContent!.trim()).toBe('filter-form.incomplete_hint');
    component.changeValue(2, '@firma');
    fixture.detectChanges();
    expect(el.querySelector('.filter-hint.warn')).toBeNull();
  });
});
