/**
 * @file public-form-errors.spec.ts
 * @path src/app/shared/utils/public-form-errors.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of publicFormErrorKey(): the refusals of PublicFormGuard are recognised,
 *   every other error (validation, per-IP limit, server error) is not; markServerFieldErrors():
 *   the fields refused by the server (422 errors) are marked on their controls (VP-07).
 * @dependencies @angular/forms (FormControl / FormGroup)
 */

import { FormControl, FormGroup, Validators } from '@angular/forms';
import { CaptchaUnavailableError, markServerFieldErrors, publicFormErrorKey } from './public-form-errors';

describe('publicFormErrorKey', () => {
  /**
   * @description Guard refusals by status AND marker; everything else null.
   * @input 422 captcha_required; CaptchaUnavailableError; 429 error_code RECIPIENT_LIMIT; 429 plain; 422 errors; 500; undefined.
   * @output 'captcha' ×2; 'email_limit'; null ×4.
   */
  it('recognises the guard refusals only', () => {
    expect(publicFormErrorKey({ status: 422, error: { captcha_required: true } })).toBe('captcha');
    expect(publicFormErrorKey(new CaptchaUnavailableError())).toBe('captcha');
    expect(new CaptchaUnavailableError().name).toBe('CaptchaUnavailableError');
    expect(publicFormErrorKey({ status: 429, error: { error_code: 'RECIPIENT_LIMIT', retry_after: 60 } })).toBe('email_limit');
    expect(publicFormErrorKey({ status: 429, error: { message: 'Too many requests.' } })).toBeNull();
    expect(publicFormErrorKey({ status: 422, error: { errors: { email: ['x'] } } })).toBeNull();
    expect(publicFormErrorKey({ status: 500 })).toBeNull();
    expect(publicFormErrorKey(undefined)).toBeNull();
  });
});

describe('markServerFieldErrors', () => {
  const form = () => new FormGroup({
    email: new FormControl('a@b.cz', Validators.email),
    phone: new FormControl('777'),
    message: new FormControl('Hi')
  });
  const fields = { contact_email: 'email', contact_phone: 'phone', unknown_api: 'missing' };

  /**
   * @description A 422 with `errors` marks every mapped control the server refused (error
   *   `server`, touched, other errors kept) and counts them; fields not refused, not mapped or
   *   without a control stay untouched; any other error marks nothing.
   * @input 422 errors {contact_phone, unknown_api, order_description}; 422 without errors; 500;
   *   a string error body; undefined.
   * @output 1; phone { server: true } touched + invalid; email / message untouched; 0 ×4.
   */
  it('marks the controls of the refused fields', () => {
    const f = form();
    f.get('phone')!.setErrors({ pattern: true });
    const n = markServerFieldErrors({ status: 422, error: { errors: { contact_phone: ['x'], unknown_api: ['y'], order_description: ['z'] } } }, f, fields);
    expect(n).toBe(1);
    expect(f.get('phone')!.errors).toEqual({ pattern: true, server: true });
    expect(f.get('phone')!.touched).toBeTrue();
    expect(f.get('email')!.touched).toBeFalse();
    expect(f.get('email')!.valid).toBeTrue();
    expect(f.get('message')!.touched).toBeFalse();

    const g = form();
    expect(markServerFieldErrors({ status: 422, error: { captcha_required: true } }, g, fields)).toBe(0);
    expect(markServerFieldErrors({ status: 500, error: { errors: { contact_phone: ['x'] } } }, g, fields)).toBe(0);
    expect(markServerFieldErrors({ status: 422, error: 'bad' }, g, fields)).toBe(0);
    expect(markServerFieldErrors(undefined, g, fields)).toBe(0);
    expect(g.get('phone')!.valid).toBeTrue();
  });
});
