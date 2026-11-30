/**
 * @file filter-conditions.spec.ts
 * @path src/app/admin/components/builders/filter-form-builder/filter-conditions.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the model of the filter builder (filter-conditions.ts): kinds of the
 *   fields, the `conditions` parameter, complete rows, joins, conversion between the filters of a
 *   page and the builder, the number of active filters.
 * @dependencies none
 */

import {
  activeFilterCount, decodeConditions, encodeConditions, filtersFromState, isComplete, joinOf, kindOf, stateFromFilters,
} from './filter-conditions';

describe('filter-conditions', () => {
  const columns = [
    { key: 'status', header: 'Stav', type: 'select', options: ['a'], canSort: true },
    { key: 'email', header: 'Email', type: 'email', canSort: true },
    { key: 'id', header: 'ID', type: 'number', canSort: true },
    { key: 'day', header: 'Den', type: 'date', canSort: true },
    { key: 'unread', header: 'Nepřečtené', type: 'checkbox', canSort: false },
    { key: 'preset', header: 'Preset', type: 'select', quick: true, canSort: false },
    { key: 'sorted', header: 'Řazení', type: 'hidden', canSort: true },
  ] as any[];

  /**
   * @description Kind of each field type.
   * @input The columns above.
   * @output choice, text, number, date, null, null, null.
   */
  it('gives every field type its kind', () => {
    expect(columns.map(kindOf)).toEqual(['choice', 'text', 'number', 'date', null, null, null]);
  });

  /**
   * @description The parameter round-trips; garbage gives no conditions.
   * @input encode/decode of 2 conditions; decode of 'nope', '{}', a list with a broken item.
   * @output The same 2; []; []; only the valid item.
   */
  it('encodes and decodes the conditions parameter', () => {
    const list = [{ f: 'id', o: 'eq' as const, v: '5' }, { f: 'email', o: 'contains' as const, v: 'x' }];
    expect(decodeConditions(encodeConditions(list))).toEqual(list);
    expect(encodeConditions([])).toBeUndefined();
    expect(decodeConditions('nope')).toEqual([]);
    expect(decodeConditions('{}')).toEqual([]);
    expect(decodeConditions('[{"f":"id","o":"eq","v":5},{"f":1}]')).toEqual([{ f: 'id', o: 'eq', v: '5' }]);
  });

  /**
   * @description A row is complete with a valid value for its kind and an operator of its kind.
   * @input number 'abc' / '12'; date '1. 11.' / '2026-11-01'; text '' / 'x'; text with '>'.
   * @output false/true, false/true, false/true, false.
   */
  it('knows a complete row', () => {
    expect(isComplete({ f: 'id', o: 'gt', v: 'abc' }, 'number')).toBeFalse();
    expect(isComplete({ f: 'id', o: 'gt', v: '12' }, 'number')).toBeTrue();
    expect(isComplete({ f: 'day', o: 'eq', v: '1. 11.' }, 'date')).toBeFalse();
    expect(isComplete({ f: 'day', o: 'eq', v: '2026-11-01' }, 'date')).toBeTrue();
    expect(isComplete({ f: 'email', o: 'contains', v: ' ' }, 'text')).toBeFalse();
    expect(isComplete({ f: 'email', o: 'contains', v: 'x' }, 'text')).toBeTrue();
    expect(isComplete({ f: 'email', o: 'gt', v: 'x' }, 'text')).toBeFalse();
  });

  /**
   * @description Join of each row as the API combines it.
   * @input status=a, status=b, status≠c, email contains x, status=d.
   * @output '', or, and, and, or.
   */
  it('joins "=" of one field with "or" and the rest with "and"', () => {
    const rows = [
      { f: 'status', o: 'eq' as const, v: 'a' }, { f: 'status', o: 'eq' as const, v: 'b' }, { f: 'status', o: 'ne' as const, v: 'c' },
      { f: 'email', o: 'contains' as const, v: 'x' }, { f: 'status', o: 'eq' as const, v: 'd' },
    ];
    expect(rows.map((_, i) => joinOf(rows, i))).toEqual(['', 'or', 'and', 'and', 'or']);
  });

  /**
   * @description A field key set directly (a link) becomes a condition; quick fields keep their value.
   * @input { status: 'a', email: 'x', unread: 'true', sort_by: 'id' }.
   * @output Rows status = a, email contains x; quick unread 'true', preset ''.
   */
  it('turns field keys of a link into conditions', () => {
    const state = stateFromFilters({ status: 'a', email: 'x', unread: 'true', sort_by: 'id' }, columns);
    expect(state.conditions).toEqual([{ f: 'status', o: 'eq', v: 'a' }, { f: 'email', o: 'contains', v: 'x' }]);
    expect(state.quick).toEqual({ unread: 'true', preset: '' });
    expect(state.sortBy).toBe('id');
    expect(state.sortDirection).toBe('desc');
  });

  /**
   * @description The emitted filters: complete rows only (trimmed, an exact duplicate once), quick
   *   fields always present.
   * @input id='', email=' x ', email='x' again, search ''.
   * @output conditions [email contains x], unread '', preset '', no search, sort_direction desc.
   */
  it('builds the whole filter state from the builder', () => {
    const out = filtersFromState({ conditions: [{ f: 'id', o: 'eq', v: '' }, { f: 'email', o: 'contains', v: ' x ' }, { f: 'email', o: 'contains', v: 'x' }], search: '', quick: {}, sortBy: '', sortDirection: 'desc' }, columns);
    expect(JSON.parse(out['conditions'])).toEqual([{ f: 'email', o: 'contains', v: 'x' }]);
    expect(out).toEqual(jasmine.objectContaining({ unread: '', preset: '', sort_direction: 'desc' }));
    expect(out['search']).toBeUndefined();
  });

  /**
   * @description The badge counts conditions, search, quick fields that are on and a preset - not sorting.
   * @input 2 conditions, search, unread, preset, sort, empty quick.
   * @output 5; no filters → 0.
   */
  it('counts the active filters', () => {
    expect(activeFilterCount({
      conditions: encodeConditions([{ f: 'id', o: 'eq', v: '1' }, { f: 'id', o: 'eq', v: '2' }]),
      search: 'x', unread: 'true', preset: 'errors', sort_by: 'id', sort_direction: 'asc', assigned_to_me: '',
    })).toBe(5);
    expect(activeFilterCount({ sort_by: 'id', sort_direction: 'desc' })).toBe(0);
    expect(activeFilterCount(null)).toBe(0);
  });
});
