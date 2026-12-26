/**
 * @file phone.spec.ts
 * @path src/app/apps/shop/shared/phone.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of isValidPhone().
 * @dependencies None.
 */

import { isValidPhone } from './phone';

describe('isValidPhone', () => {
  /**
   * @description The same numbers the API takes and refuses.
   * @input numbers with and without a code from CZ, SK, DE and IT; short, long and other texts
   * @output true; false
   */
  it('checks a number like the API', () => {
    for (const [phone, country] of [['777 111 222', 'CZ'], ['00420 777-111-222', 'CZ'], ['420777111222', 'CZ'], ['0901/234 567', 'SK'], ['+421 (901) 234 567', 'CZ'], ['0151 23456789', 'DE'], ['06 1234 5678', 'IT']]) {
      expect(isValidPhone(phone, country)).withContext(phone).toBeTrue();
    }
    for (const phone of ['', '777', '77711122', '+420 77711122', '+420 7771112223', 'call me', '+1234567890123456', '+0777111222']) {
      expect(isValidPhone(phone, 'CZ')).withContext(phone).toBeFalse();
    }
  });
});
