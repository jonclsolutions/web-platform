/**
 * @file checkout-reminder.component.spec.ts
 * @path src/app/apps/shop/public/checkout/checkout-reminder/checkout-reminder.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of CheckoutReminderComponent: nothing without a tick, one request after a pause, a changed address, unticking.
 */

import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync, tick } from '@angular/core/testing';
import { signal } from '@angular/core';
import { of, throwError } from 'rxjs';

import { CheckoutReminderComponent, REMINDER_STORAGE_KEY } from './checkout-reminder.component';
import { CartService } from '../../components/services/cart.service';
import { CurrencyService } from '../../components/services/currency.service';
import { ShopPublicService } from '../../components/services/public-data.service';
import { createPublicPageContext } from '../../../../../../testing/public-test-helpers';

describe('CheckoutReminderComponent', () => {
  let fixture: ComponentFixture<CheckoutReminderComponent>;
  let shop: jasmine.SpyObj<ShopPublicService>;
  const items = signal<any[]>([]);
  const box = () => fixture.nativeElement.querySelector('input') as HTMLInputElement;
  const type = (email: string) => { fixture.componentRef.setInput('email', email); fixture.detectChanges(); };

  beforeEach(() => {
    sessionStorage.removeItem(REMINDER_STORAGE_KEY);
    shop = jasmine.createSpyObj('ShopPublicService', ['askReminder', 'forgetReminder']);
    items.set([{ product_id: 1, product_variant_id: null, quantity: 2 }]);
    shop.askReminder.and.returnValue(of({ token: 'secret', confirmed: false }));
    shop.forgetReminder.and.returnValue(of(undefined));
    const ctx = createPublicPageContext({ translations: { checkout: { reminder_label: 'Remind me', reminder_waiting: 'Confirm it', reminder_confirmed: 'It is confirmed' } } });
    TestBed.configureTestingModule({ imports: [CheckoutReminderComponent], providers: [...ctx.providers, { provide: ShopPublicService, useValue: shop }, { provide: CartService, useValue: { cartItems: items } }] });
    TestBed.inject(CurrencyService).cartReminders.set(true);
    fixture = TestBed.createComponent(CheckoutReminderComponent);
    fixture.detectChanges();
  });

  /** @description Nothing leaves the page until the box is ticked and the address is whole. @input an address without the tick; the tick; a part of another address; a whole one @output no request; one; none; one that replaces the first */
  it('asks only with a consent', fakeAsync(() => {
    expect(box().checked).toBeFalse();
    type('eva@example.com');
    tick(2000);
    expect(shop.askReminder).not.toHaveBeenCalled();
    box().click();
    fixture.detectChanges();
    tick(2000);
    expect(shop.askReminder).toHaveBeenCalledOnceWith('eva@example.com', items(), null);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('p').textContent).toContain('Confirm it');
    type('jan@exam');
    tick(2000);
    expect(shop.askReminder).toHaveBeenCalledTimes(1);
    type('jan@example.com');
    tick(2000);
    expect(shop.askReminder.calls.mostRecent().args).toEqual(['jan@example.com', items(), 'secret']);
    discardPeriodicTasks();
  }));

  /** @description After a reload the box is ticked and the consent can be taken back; an empty cart is not sent. @input a wish, the page opened again, unticked; an empty cart @output ticked; the secret sent and forgotten; no request */
  it('remembers the wish after a reload', fakeAsync(() => {
    type('eva@example.com');
    box().click();
    fixture.detectChanges();
    tick(2000);
    fixture.destroy();
    fixture = TestBed.createComponent(CheckoutReminderComponent);
    fixture.detectChanges();
    expect(box().checked).toBeTrue();
    box().click();
    expect(shop.forgetReminder).toHaveBeenCalledOnceWith('secret');
    expect(sessionStorage.getItem(REMINDER_STORAGE_KEY)).toBeNull();
    shop.askReminder.calls.reset();
    items.set([]);
    type('eva@example.com');
    box().click();
    fixture.detectChanges();
    tick(2000);
    expect(shop.askReminder).not.toHaveBeenCalled();
    discardPeriodicTasks();
  }));

  /** @description A half-typed address may be the one of somebody else. @input the box ticked, the focus in the field of the address; the focus away; a confirmed wish @output nothing asked; asked; said on the page */
  it('waits until the address is typed', fakeAsync(() => {
    const field = document.body.appendChild(Object.assign(document.createElement('input'), { type: 'email' }));
    const focused = spyOnProperty(document, 'activeElement').and.returnValue(field);
    shop.askReminder.and.returnValue(of({ token: 'secret', confirmed: true }));
    type('eva@example.co');
    box().click();
    fixture.detectChanges();
    tick(5000);
    expect(shop.askReminder).not.toHaveBeenCalled();
    type('eva@example.com');
    focused.and.returnValue(document.body);
    tick(2000);
    expect(shop.askReminder).toHaveBeenCalledOnceWith('eva@example.com', items(), null);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('p').textContent).toContain('It is confirmed');
    field.remove();
    discardPeriodicTasks();
  }));

  /** @description Unticking deletes the address; a failure is quiet; a switched-off part shows nothing. @input the tick and back; an error; the part off @output the secret sent; no error; no box */
  it('forgets the address', fakeAsync(() => {
    type('eva@example.com');
    box().click();
    fixture.detectChanges();
    tick(2000);
    box().click();
    expect(shop.forgetReminder).toHaveBeenCalledOnceWith('secret');
    shop.askReminder.and.returnValue(throwError(() => new Error('500')));
    box().click();
    fixture.detectChanges();
    tick(2000);
    box().click();
    expect(shop.forgetReminder).toHaveBeenCalledTimes(1);
    TestBed.inject(CurrencyService).cartReminders.set(false);
    fixture.detectChanges();
    expect(box()).toBeNull();
    discardPeriodicTasks();
  }));
});
