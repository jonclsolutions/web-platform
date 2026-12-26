/**
 * @file company-ids.spec.ts
 * @path src/app/apps/shop/shared/company-ids.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of isIco().
 * @dependencies None.
 */

import { isIco } from './company-ids';

describe('isIco', () => {
  /**
   * @description The same numbers the API takes and refuses.
   * @input right numbers (also with the check digits 0 and 1), a typo, other lengths and letters
   * @output true; false
   */
  it('finds a typo in an IČO', () => {
    expect(['12345679', '25596641', '00006947', '69663963', '27074358'].every(isIco)).toBeTrue();
    expect(['12345678', '1234567', '123456789', 'ABCDEFGH', ''].some(isIco)).toBeFalse();
  });
});
