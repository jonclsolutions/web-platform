/**
 * @file graph-format.spec.ts
 * @path src/app/shared/interfaces/graph-format.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of graphColumnsOf() - the chart columns of a page with the translated
 *   labels of their values and the yes / no flag.
 * @dependencies
 * - graph-format.ts (pure function, no TestBed).
 */

import { graphColumnsOf } from './graph-format';

describe('graphColumnsOf', () => {
  /**
   * @description Only chartable detail columns; labels come from the first definition of the
   *   same field with `{ value, label }` options (form field by `column_name`, filter by `key`);
   *   1 / 0 possible values or a boolean type mark a yes / no column; plain string options and
   *   columns without options get no labels.
   * @input details status (chartable), note (not), active (1/0), country (chartable, no
   *   options), paid (type boolean); form fields status options; filter status other labels,
   *   country string options.
   * @output 4 columns; status labels of the form field; active boolean; country no labels;
   *   paid boolean; aggregation 'count' by default.
   */
  it('maps the chartable columns with value labels', () => {
    const cols = graphColumnsOf(
      [
        { key: 'status', displayName: 'Stav', type: 'text', chartable: true, chartPossibleValues: ['new', 'done'] },
        { key: 'note', displayName: 'Pozn.', type: 'text' },
        { key: 'active', displayName: 'Aktivní', type: 'text', chartable: true, chartPossibleValues: ['1', '0'] },
        { key: 'country', displayName: 'Země', type: 'text', chartable: true },
        { key: 'paid', displayName: 'Zaplaceno', type: 'boolean', chartable: true, chartAggregation: 'count' },
      ],
      [{ column_name: 'status', options: [{ value: 'new', label: 'Nová' }, { value: 'done', label: 'Hotovo' }] }],
      [{ key: 'status', options: [{ value: 'new', label: 'X' }] }, { key: 'country', options: ['CZ', 'SK'] }],
    );
    expect(cols.map(c => c.key)).toEqual(['status', 'active', 'country', 'paid']);
    expect(cols[0]).toEqual({ key: 'status', label: 'Stav', aggregation: 'count', possibleValues: ['new', 'done'], valueLabels: { new: 'Nová', done: 'Hotovo' } });
    expect(cols[1].boolean).toBeTrue();
    expect(cols[2].valueLabels).toBeUndefined();
    expect(cols[3].boolean).toBeTrue();
  });
});
