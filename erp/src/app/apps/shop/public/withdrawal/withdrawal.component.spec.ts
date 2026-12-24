/**
 * @file withdrawal.component.spec.ts
 * @path src/app/apps/shop/public/withdrawal/withdrawal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of WithdrawalComponent: the number of the link, checks of the fields, the second
 *   confirming button, what is sent, the receipt and the refusals of the API.
 * @dependencies
 * - createPublicPageContext (module shop, TurnstileService stub); ShopPublicService spy
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap } from '@angular/router';
import { of, throwError } from 'rxjs';

import { WithdrawalComponent } from './withdrawal.component';
import { ShopPublicService } from '../components/services/public-data.service';
import { PublicPageContext, createPublicPageContext } from '../../../../../testing/public-test-helpers';

describe('WithdrawalComponent', () => {
  let fixture: ComponentFixture<WithdrawalComponent>;
  let page: WithdrawalComponent;
  let shop: jasmine.SpyObj<ShopPublicService>;
  let ctx: PublicPageContext;
  const withdrawal = {
    title: 'Withdrawal', statement: 'I withdraw', scope_whole: 'Whole order', continue_button: 'Continue', confirm_button: 'Confirm withdrawal',
    errors: { name_required: 'Name?', order_required: 'Number?', email_required: 'E-mail?', email_invalid: 'Bad e-mail', scope_required: 'What?',
      invalid_value: 'Check it', captcha_failed: 'Robot?', too_many: 'Too many', failed: 'Not sent' }
  };
  const text = () => fixture.nativeElement.textContent as string;
  const click = (label: string) => {
    (Array.from(fixture.nativeElement.querySelectorAll('button')) as HTMLButtonElement[]).find(b => b.textContent!.trim() === label)!.click();
    fixture.detectChanges();
  };
  const fill = () => Object.assign(page.form, { name: ' Eva Nová ', orderNumber: 'O-1', email: 'eva@x.cz' });
  /** Completes the background captcha check. */
  const solve = () => ctx.turnstile.render.calls.mostRecent().args[1]('captcha-token');

  beforeEach(() => {
    shop = jasmine.createSpyObj('ShopPublicService', ['sendWithdrawal']);
    shop.sendWithdrawal.and.returnValue(of({ submitted_at: '2026-12-24T10:00:05Z', order_number: 'O-1' }));
    ctx = createPublicPageContext({ translations: { withdrawal } });
    TestBed.configureTestingModule({
      imports: [WithdrawalComponent],
      providers: [...ctx.providers, { provide: ShopPublicService, useValue: shop },
        { provide: ActivatedRoute, useValue: { snapshot: { queryParamMap: convertToParamMap({ order: 'O-1' }) } } }]
    });
    fixture = TestBed.createComponent(WithdrawalComponent);
    page = fixture.componentInstance;
    fixture.detectChanges();
  });

  /**
   * @description The link of the order confirmation fills in the number.
   * @input  ?order=O-1
   * @output orderNumber 'O-1'; the form is shown
   */
  it('takes the order number of the link', () => {
    expect(page.form.orderNumber).toBe('O-1');
    expect(page.step()).toBe('form');
  });

  /**
   * @description Without the mandatory data the statement is not offered for confirming.
   * @input  "Continue" with an empty form; wrong e-mail; a part of the order without a description
   * @output texts of the errors; still the form; nothing sent
   */
  it('checks the fields', () => {
    page.form.orderNumber = '';
    click('Continue');
    expect(page.errors()).toEqual(jasmine.objectContaining({ name: 'Name?', orderNumber: 'Number?', email: 'E-mail?', scope: '' }));
    fill();
    Object.assign(page.form, { email: 'eva', whole: false });
    click('Continue');
    expect(page.errors()).toEqual({ name: '', orderNumber: '', email: 'Bad e-mail', scope: 'What?' });
    expect(page.step()).toBe('form');
    expect(shop.sendWithdrawal).not.toHaveBeenCalled();
  });

  /**
   * @description Sent only by the second button, with trimmed values and the captcha; then the receipt.
   * @input  "Continue" → "Confirm withdrawal"
   * @output nothing sent after the first; then one request with scope null; the date and time shown
   */
  it('sends the statement by the second button', () => {
    fill();
    click('Continue');
    expect(page.step()).toBe('review');
    expect(text()).toContain('I withdraw');
    expect(shop.sendWithdrawal).not.toHaveBeenCalled();
    solve();
    click('Confirm withdrawal');
    expect(shop.sendWithdrawal).toHaveBeenCalledOnceWith(jasmine.objectContaining({ name: 'Eva Nová', order_number: 'O-1', email: 'eva@x.cz', scope: null, lang: 'cz' }));
    expect(Object.values(shop.sendWithdrawal.calls.mostRecent().args[0])).toContain('captcha-token');
    expect(page.step()).toBe('done');
    expect(page.submittedAtText()).toContain('2026');
    expect(text()).toContain(page.submittedAtText());
  });

  /**
   * @description Refusals: a wrong field returns to the form, anything else says it was not sent.
   * @input  422 for email; 429; 500
   * @output form + 'Check it'; review + 'Too many'; review + 'Not sent'
   */
  it('explains the refusals', () => {
    const refuse = (error: any) => {
      shop.sendWithdrawal.and.returnValue(throwError(() => error));
      page.edit(); fill(); page.review(); solve(); page.confirm();
    };
    refuse({ status: 422, error: { errors: { email: ['x'] } } });
    expect([page.step(), page.errors().email]).toEqual(['form', 'Check it']);
    refuse({ status: 429 });
    expect([page.step(), page.sendError()]).toEqual(['review', 'Too many']);
    refuse({ status: 500 });
    expect([page.step(), page.sendError(), page.sending()]).toEqual(['review', 'Not sent', false]);
  });
});
