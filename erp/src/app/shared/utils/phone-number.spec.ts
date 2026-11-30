/**
 * @file phone-number.spec.ts
 * @path src/app/shared/utils/phone-number.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the phone rule of the public forms (the same as the API rule
 *   App\Rules\PhoneNumber, VP-07): allowed characters, 6-17 digits, at most 25 characters, an empty
 *   value is valid; the validator and the pattern for the administration forms.
 * @dependencies @angular/forms (FormControl)
 */

import { FormControl } from '@angular/forms';
import { PHONE_FORM_PATTERN, PHONE_MAX_LENGTH, isPhoneNumber, phoneNumberValidator } from './phone-number';

describe('phone-number', () => {
  /**
   * @description Common written forms pass; letters, other characters, a + not at the start, too
   *   few / too many digits and more than 25 characters are refused; empty means no number.
   * @input Valid: '+420 777 123 456', '00420 777 123 456', '777123456', '(02) 1234-5678',
   *   '+44.20.7946.0958', '  777 123 456 ', '', null. Invalid: 'abc', '777 12a 456', '12345',
   *   '777+123456', '+420/777123456', 18 digits, 27 characters with 15 digits.
   * @output true for the valid ones, false for the invalid ones; PHONE_MAX_LENGTH 25.
   */
  it('accepts the usual numbers and refuses the rest', () => {
    for (const ok of ['+420 777 123 456', '00420 777 123 456', '777123456', '(02) 1234-5678', '+44.20.7946.0958', '  777 123 456 ', '', null, undefined]) {
      expect(isPhoneNumber(ok)).withContext(String(ok)).toBeTrue();
    }
    for (const bad of ['abc', '777 12a 456', '12345', '777+123456', '+420/777123456', '1'.repeat(18), '777 - 123 - 456 - 789 - 012']) {
      expect(isPhoneNumber(bad)).withContext(bad).toBeFalse();
    }
    expect(PHONE_MAX_LENGTH).toBe(25);
    expect('777 - 123 - 456 - 789 - 012'.length).toBeGreaterThan(PHONE_MAX_LENGTH);
  });

  /**
   * @description The validator gives the `pattern` error (the forms already have its text) or
   *   null; the admin pattern accepts the characters and the length only.
   * @input Controls '+420 777 123 456', 'abc'; pattern on '+420 777 123 456', '12345', 26 characters, 'abc'.
   * @output null, { pattern: true }; pattern true, false, false, false.
   */
  it('works as a validator and as the admin pattern', () => {
    expect(phoneNumberValidator(new FormControl('+420 777 123 456'))).toBeNull();
    expect(phoneNumberValidator(new FormControl('abc'))).toEqual({ pattern: true });
    const re = new RegExp(PHONE_FORM_PATTERN);
    expect(['+420 777 123 456', '12345', '1'.repeat(26), 'abc'].map(v => re.test(v))).toEqual([true, false, false, false]);
  });
});
