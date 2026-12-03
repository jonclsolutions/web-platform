/**
 * @file record-history.spec.ts
 * @path src/app/admin/components/record-history/record-history.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the shared pieces of the author and the history of a record (issue
 *   #82): names of who changed data, list columns and filter fields, times, readable values, names
 *   of fields and parts, labels / choices of a page and their memo.
 * @dependencies record-history.ts; a small i18n fake (texts of the section given per test).
 */
import { ACTOR_TYPES, HistoryFieldsMemo, isEmptyHistoryValue, actorLabel, authorCellLabel, authorshipColumns, authorshipFilterColumns, historyFieldLabel, historyText, historyTime, historyTypeLabel, historyValue, pageFieldLabels, pageFieldOptions } from './record-history';

describe('record-history', () => {
  /** i18n fake: getValue returns the key, the section `record-history` holds the given texts. */
  const i18n = (section: Record<string, string> = {}): any => ({
    getValue: (path: string) => path,
    getMergedSection: (name: string) => (name === 'record-history' ? section : {}),
    getDateLocale: () => 'cs-CZ',
  });

  /**
   * @description Who changed data: an admin by his e-mail, a kind by its name, anything else unknown.
   * @input user + e-mail, system, public, unknown, user without an e-mail, garbage.
   * @output the e-mail, actor_system, actor_public, actor_unknown ×3.
   */
  it('names who changed data', () => {
    const t = i18n();
    expect(actorLabel('user', 'a@b.cz', t)).toBe('a@b.cz');
    expect(actorLabel('system', 'system', t)).toBe('record-history.actor_system');
    expect(actorLabel('public', 'public', t)).toBe('record-history.actor_public');
    expect(actorLabel('unknown', 'unknown', t)).toBe('record-history.actor_unknown');
    expect(actorLabel('user', '', t)).toBe('record-history.actor_unknown');
    expect(actorLabel('boss', 'x', t)).toBe('record-history.actor_unknown');
  });

  /**
   * @description A list cell of an author: an e-mail stays, a kind gets its name, nothing = unknown.
   * @input 'a@b.cz', 'system', null.
   * @output the e-mail, actor_system, actor_unknown.
   */
  it('shows an author in a list cell', () => {
    const t = i18n();
    expect(authorCellLabel('a@b.cz', t)).toBe('a@b.cz');
    expect(authorCellLabel('system', t)).toBe('record-history.actor_system');
    expect(authorCellLabel(null, t)).toBe('record-history.actor_unknown');
  });

  /**
   * @description The list columns (author type, not on the phone card) and the four filter fields
   *   of the builder (not sortable, the kinds as choices).
   * @input authorshipColumns(), authorshipFilterColumns().
   * @output created_by_label (hidden in the table) / updated_by_label; created_by_type, created_by_label, updated_by_type,
   *   updated_by_label with 4 choices.
   */
  it('gives the list columns and the filter fields', () => {
    const t = i18n();
    expect(authorshipColumns(t).map(c => [c.key, c.type, c.mobile, !!c.hidden])).toEqual([['created_by_label', 'author', false, true], ['updated_by_label', 'author', false, false]]);
    const filters = authorshipFilterColumns(t);
    expect(filters.map(f => f.key)).toEqual(['created_by_type', 'created_by_label', 'updated_by_type', 'updated_by_label']);
    expect(filters.every(f => !f.canSort)).toBeTrue();
    expect((filters[0].options as any[]).map(o => o.value)).toEqual([...ACTOR_TYPES]);
    expect((filters[0].options as any[])[0].label).toBe('record-history.actor_type_user');
  });

  /**
   * @description Times: ISO and database form in the admin format; not a time stays; none = ''.
   * @input ISO time, 'YYYY-MM-DD HH:MM:SS', a date (date kind), 'soon', '', 5.
   * @output formatted strings (with the year), 'soon', '', ''.
   */
  it('formats times', () => {
    const t = i18n();
    expect(historyTime('2026-12-03T10:15:00+01:00', t)).toContain('2026');
    expect(historyTime('2026-12-03 10:15:00', t)).toContain('2026');
    expect(historyTime('2026-12-03', t, 'date')).toContain('2026');
    expect(historyTime('soon', t)).toBe('soon');
    expect(historyTime('', t)).toBe('');
    expect(historyTime(5, t)).toBe('');
  });

  /**
   * @description Readable values: none, yes / no, a list, an empty list, a list of objects, an object,
   *   a choice by its label, a date, a date with a time, a number, a text.
   * @input null, '', true, false, ['a', 'b'], [], [{x: 1}], {x: 1}, 'cz' with options, dates, 7, 'text'.
   * @output value_empty, shared.yes / no, 'a, b', value_empty, JSON, JSON, the label, dates with the
   *   year, '7', 'text'; '121,50', '0,125'; sizes in KB / MB; '#12' for a reference without a
   *   name (an option and a text id unchanged).
   */
  it('makes values readable', () => {
    const t = i18n();
    expect(historyValue(null, t)).toBe('record-history.value_empty');
    expect(historyValue('', t)).toBe('record-history.value_empty');
    expect(historyValue(true, t)).toBe('shared.yes');
    expect(historyValue(false, t)).toBe('shared.no');
    expect(historyValue(['a', 'b'], t)).toBe('a, b');
    expect(historyValue([], t)).toBe('record-history.value_empty');
    expect(historyValue([{ x: 1 }], t)).toBe('[{"x":1}]');
    expect(historyValue({ x: 1 }, t)).toBe('{"x":1}');
    expect(historyValue('cz', t, [{ value: 'cz', label: 'Čeština' }])).toBe('Čeština');
    expect(historyValue('en', t, [{ value: 'cz', label: 'Čeština' }])).toBe('en');
    // a reference without a name (3rd round #35): its id; a chosen option and a text id stay
    expect(historyValue(12, t, undefined, 'customer_id')).toBe('#12');
    expect(historyValue('7', t, [{ value: '7', label: 'PPL' }], 'shipping_method_id')).toBe('PPL');
    expect(historyValue('tx-9', t, undefined, 'transaction_id')).toBe('tx-9');
    expect(historyValue('2026-12-03', t)).toContain('2026');
    expect(historyValue('2026-12-03 10:15:00', t)).toContain('2026');
    expect(historyValue(7, t)).toBe('7');
    expect(historyValue('text', t)).toBe('text');
    // decimals in the admin language, sizes of *_bytes fields (audit #14)
    expect(historyValue('121.50', t)).toBe('121,50');
    expect(historyValue('0.125', t)).toBe('0,125');
    expect(historyValue(512, t, undefined, 'size_bytes')).toBe('1 KB');
    expect(historyValue(5 * 1024 * 1024, t, undefined, 'size_bytes')).toBe('5.0 MB');
    expect(historyValue(5, t, undefined, 'quantity')).toBe('5');
  });

  /**
   * @description Empty values (shown "null" in italics, not crossed out).
   * @input null, undefined, '', [], 0, false, 'x'.
   * @output true ×4, false ×3.
   */
  it('recognises empty values', () => {
    expect([null, undefined, '', []].map(isEmptyHistoryValue)).toEqual([true, true, true, true]);
    expect([0, false, 'x'].map(isEmptyHistoryValue)).toEqual([false, false, false]);
  });

  /**
   * @description Names of fields and parts: the page first, then the section, then readable.
   * @input a page label; a known field; an unknown field (also an *_id); a known / unknown part.
   * @output the page label, the section text, 'Stock quantity', 'Supplier', 'Varianta',
   *   'Shop product image'; historyText of a missing / empty key is null.
   */
  it('names fields and parts', () => {
    const t = i18n({ field_name: 'Název', type_shop_product_variant: 'Varianta', empty: '' });
    expect(historyFieldLabel('name', t, { name: 'Jméno firmy' })).toBe('Jméno firmy');
    expect(historyFieldLabel('name', t)).toBe('Název');
    expect(historyFieldLabel('stock_quantity', t)).toBe('Stock quantity');
    expect(historyFieldLabel('supplier_id', t)).toBe('Supplier');
    expect(historyTypeLabel('shop_product_variant', t)).toBe('Varianta');
    expect(historyTypeLabel('shop_product_image', t)).toBe('Shop product image');
    expect(historyText(t, 'missing')).toBeNull();
    expect(historyText(t, 'empty')).toBeNull();
  });

  /**
   * @description Labels and choices of a page (the detail wins over the form) and their memo -
   *   the same object until the definitions change.
   * @input form fields (name, status with options, note without a label); detail columns (name).
   * @output labels {name: detail, status: form}; options {status}; memo: same object for the same
   *   arrays, a new one for new arrays; undefined arrays give empty maps.
   */
  it('takes the labels and choices of a page', () => {
    const inputs: any[] = [
      { column_name: 'name', label: 'Form name' },
      { column_name: 'status', label: 'Status', options: [{ value: 'a', label: 'Active' }] },
      { column_name: 'note', label: '' },
    ];
    const columns: any[] = [{ key: 'name', displayName: 'Detail name' }, { key: 'x', displayName: '' }];
    expect(pageFieldLabels(columns, inputs)).toEqual({ name: 'Detail name', status: 'Status' });
    expect(pageFieldOptions(inputs)).toEqual({ status: [{ value: 'a', label: 'Active' }] });
    expect(pageFieldLabels()).toEqual({});
    expect(pageFieldOptions()).toEqual({});

    const memo = new HistoryFieldsMemo();
    const first = memo.of(columns, inputs).labels;
    expect(memo.of(columns, inputs).labels).toBe(first);
    expect(memo.of([...columns], inputs).labels).not.toBe(first);
    expect(memo.of(undefined, undefined).labels).toEqual({});
    expect(memo.options).toEqual({});
  });
});
