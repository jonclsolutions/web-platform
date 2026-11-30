/**
 * @file phone-number.ts
 * @path src/app/shared/utils/phone-number.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The one phone number rule of the public forms - the same as the API rule
 *   (App\Rules\PhoneNumber), so a number the form accepts is never refused by the server (audit of
 *   the public part 2026-11, VP-07):
 *   - only digits, spaces, a leading `+` and the separators `( ) - .`;
 *   - 6 to 17 digits (15 of E.164 + the `00` prefix of a country code);
 *   - at most PHONE_MAX_LENGTH characters.
 *   Examples: `+420 777 123 456`, `00420 777 123 456`, `777123456`, `(02) 1234-5678`.
 * @usage `phone: ['', [phoneNumberValidator, Validators.maxLength(PHONE_MAX_LENGTH)]]` - an invalid
 *   number gives the error `pattern` (the forms already have its text).
 * @dependencies @angular/forms
 */
import { AbstractControl, ValidationErrors } from '@angular/forms';

/** @description Longest phone number (characters) - App\Rules\PhoneNumber::MAX_LENGTH. */
export const PHONE_MAX_LENGTH = 25;

/**
 * @description The rule as one pattern for the form builder of the administration (`pattern` of an
 *   InputDefinition): the characters and the length; the count of digits is checked by the server.
 */
export const PHONE_FORM_PATTERN = '^\\+?[0-9 ().\\-]{6,25}$';

/** @description Allowed characters - App\Rules\PhoneNumber::PATTERN. */
const PHONE_CHARS = /^\+?[0-9 ().-]+$/;

/**
 * @description Whether a text is a phone number by the rule of the forms (empty = no number = valid).
 * @param value Typed number.
 * @returns boolean
 */
export function isPhoneNumber(value: string | null | undefined): boolean {
  const text = (value ?? '').trim();
  if (text === '') return true;
  const digits = text.replace(/\D/g, '').length;
  return text.length <= PHONE_MAX_LENGTH && PHONE_CHARS.test(text) && digits >= 6 && digits <= 17;
}

/**
 * @description Reactive-forms validator of the rule.
 * @param control Phone control.
 * @returns `{ pattern: true }` for an invalid number, else null.
 */
export function phoneNumberValidator(control: AbstractControl): ValidationErrors | null {
  return isPhoneNumber(control.value) ? null : { pattern: true };
}
