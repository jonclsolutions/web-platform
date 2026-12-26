/**
 * @file failed-rules.spec.ts
 * @path src/app/shared/utils/failed-rules.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of fieldReasons() - reasons of a refused form in the language of the administration.
 */

import { fieldReasons } from './failed-rules';

describe('fieldReasons', () => {
  /**
   * @description A known rule has its text (with the limit), an unknown one, a rule of its own and a missing limit keep the message of the API.
   * @input  code unique; name max_length 100; price max without a limit; total refused by a rule of its own; no answer
   * @output the texts; the messages; {}
   */
  it('translates the known rules', () => {
    const texts = { unique: 'Used', max_length: 'At most {limit}', max: 'Up to {limit}' };
    const answer = {
      errors: { code: ['Taken'], name: ['Long'], price: ['High'], total: ['Wrong', 'sum'] },
      failed: { code: { rule: 'unique' }, name: { rule: 'max_length', limit: '100' }, price: { rule: 'max' } }
    };
    expect(fieldReasons(answer, texts)).toEqual({ code: 'Used', name: 'At most 100', price: 'High', total: 'Wrong sum' });
    expect(fieldReasons(null, texts)).toEqual({});
  });
});
