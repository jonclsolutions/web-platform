/**
 * @file invoice-settings-modal.component.spec.ts
 * @path src/app/apps/shop/admin/invoices/invoice-settings-modal/invoice-settings-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of InvoiceSettingsModalComponent: ways by the VAT registration, numbers, what is missing, saving.
 * @dependencies src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { INVOICE_SETTINGS_URL, InvoiceSettingsModalComponent } from './invoice-settings-modal.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('InvoiceSettingsModalComponent', () => {
  let ctx: AdminTestContext;
  const dh = () => ctx.dataHandler as any;
  const answer = (more: any = {}): any => ({
    settings: { auto: false, timing: null, send: true, prefixes: { invoice: 'FV', payment: 'DP', credit: 'OD' }, digits: 4, due_days: 14, register: null, issued_by: null, note: null, show_logo: true },
    vat_payer: true, missing: [], next: { invoice: 12, payment: 1, credit: 1 }, year: '2026', rates: [], ...more
  });
  const open = (loaded: any = answer()) => {
    dh().get.and.returnValue(of(loaded));
    const fixture = TestBed.createComponent(InvoiceSettingsModalComponent);
    fixture.detectChanges();
    return fixture;
  };

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [InvoiceSettingsModalComponent], providers: ctx.providers }).compileComponents();
  });

  /**
   * @description A VAT payer documents received payments, a non-payer does not; the missing data are named.
   * @input  payer; non-payer without the company number and the register
   * @output three kinds and ways / two kinds and ways; the note with the profile and the register
   */
  it('follows the VAT registration and says what is missing', () => {
    const payer = open();
    const c = payer.componentInstance;
    expect([c.shownKinds(answer()), c.timings(answer()), c.timingText(answer(), null)]).toEqual([['invoice', 'payment', 'credit'], [null, 'payment', 'delivery'], 'shop-invoices.timing_payment_documents']);
    expect(payer.nativeElement.querySelector('.invoice-missing')).toBeNull();
    const small = answer({ vat_payer: false, missing: ['ico', 'register'] });
    const other = open(small);
    expect([c.shownKinds(small), c.timings(small), c.timingText(small, null, '_text')]).toEqual([['invoice', 'credit'], [null, 'delivery'], 'shop-invoices.timing_payment_text']);
    expect(c.missingInProfile(small)).toBe('shop-invoices.missing_ico');
    expect(other.nativeElement.querySelector('.invoice-missing').textContent).toContain('shop-invoices.missing_register');
  });

  /** @description The next number is shown as printed; prefixes start with a letter and differ. @input 12 with four digits; '1F', 'fv' twice, '' @output FV20260012; not valid */
  it('shows the next number and checks the prefixes', () => {
    const c = open().componentInstance;
    expect(c.example(answer(), 'invoice')).toBe('FV20260012');
    expect(c.prefixesValid(answer())).toBeTrue();
    for (const payment of ['1F', 'fv', '', 'D P']) {
      const changed = answer();
      changed.settings.prefixes.payment = payment;
      expect(c.prefixesValid(changed)).withContext(payment).toBeFalse();
    }
  });

  /**
   * @description The window closes only after the API has agreed.
   * @input  same prefixes; valid settings; a refusal; settings that cannot be loaded
   * @output no request; PUT with the settings and the series, closed; open; closed
   */
  it('saves the settings', () => {
    const c = open().componentInstance;
    const closed = jasmine.createSpy('closed');
    c.closed.subscribe(closed);
    c.answer()!.settings.prefixes.payment = 'FV';
    c.save();
    expect(dh().put).not.toHaveBeenCalled();
    c.answer()!.settings.prefixes.payment = 'DP';
    dh().put.and.returnValue(throwError(() => ({ status: 422 })));
    c.save();
    expect([closed.calls.count(), c.saving()]).toEqual([0, false]);
    dh().put.and.returnValue(of(answer()));
    c.save();
    expect(dh().put).toHaveBeenCalledWith(INVOICE_SETTINGS_URL, { ...answer().settings, next: answer().next });
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'shop-invoices.settings_saved', 'success');
    expect(closed).toHaveBeenCalledTimes(1);

    dh().get.and.returnValue(throwError(() => ({ status: 403 })));
    const failed = TestBed.createComponent(InvoiceSettingsModalComponent);
    const gone = jasmine.createSpy('gone');
    failed.componentInstance.closed.subscribe(gone);
    failed.detectChanges();
    expect(gone).toHaveBeenCalledTimes(1);
  });

  /**
   * @description The rate of the bank is shown only to a shop with another currency.
   * @input  no other currency; EUR loaded; EUR not loaded
   * @output no line; the rate with its day; 'rate_unknown'
   */
  it('shows the rate of the bank', () => {
    const line = (loaded: any) => open(loaded).nativeElement.querySelector('.invoice-rate')?.textContent;
    const rate = { currency: 'EUR', rate: 24.47, published: '2026-12-23' };
    expect(line(answer())).toBeUndefined();
    expect(line(answer({ rates: [rate] }))).toMatch(/24[.,]470 \(/);
    expect(line(answer({ rates: [{ ...rate, rate: null, published: null }] }))).toContain('shop-invoices.rate_unknown');
  });
});
