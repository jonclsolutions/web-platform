/**
 * @file order.component.spec.ts
 * @path src/app/apps/shop/public/order/order.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of OrderComponent: the link, the states of the order, the payment details and the refusals.
 * @dependencies createPublicPageContext (module shop); ShopPublicService spy
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, Router } from '@angular/router';
import { BehaviorSubject, of, throwError } from 'rxjs';

import { OrderComponent } from './order.component';
import { ShopPublicService } from '../components/services/public-data.service';
import { createPublicPageContext } from '../../../../../testing/public-test-helpers';

describe('OrderComponent', () => {
  let fixture: ComponentFixture<OrderComponent>;
  let page: OrderComponent;
  let shop: jasmine.SpyObj<ShopPublicService>;
  let fragment: BehaviorSubject<string | null>;
  let query: BehaviorSubject<any>;
  let router: jasmine.SpyObj<Router>;
  let left: jasmine.Spy;
  const texts: any = {
    title: 'Order', partly_sent_text: 'A part is coming', billing_heading: 'Billing', loading: 'Loading', missing_title: 'Not found', failed_title: 'Try later', retry_button: 'Retry', due_more_label: 'To be paid extra', due_less_label: 'We return', withdrawal_link: 'Withdraw', pay_card_button: 'Pay by card', pay_opening: 'Opening', pay_not_finished: 'Not paid', pay_not_opened: 'Try the payment later', payment_processing: 'Bank works', placed_title: 'Thank you', qr_alt: 'QR payment', withdrawn_text: 'You withdrew on', cancel_button: 'Cancel it', cancel_question: 'Really?', cancel_confirm: 'Yes', cancel_keep: 'No', cancel_money_text: 'Money goes back', change_not_possible: 'Too late', change_not_saved: 'Later', change_cancel_done: 'It is canceled', change_payment_done: 'Payment changed', due_text: 'Still to pay', payment_change_button: 'Another payment', payment_keep_button: 'Keep it',
    way: { received: 'Received', preparing: 'Preparing', on_the_way: 'On the way', ready: 'Ready', delivered: 'Delivered', picked_up: 'Picked up' },
    states: { pending: 'We have it', shipped: 'It is coming', ready: 'Pick it up', canceled: 'Canceled' }, payment: { iban: 'IBAN' }, payment_states: { pending: 'Waiting', paid: 'Paid', cod: 'You pay on delivery' },
  };
  const order = (more: any = {}) => ({
    order_number: '2026120001', created_at: '2026-12-24T10:00:00Z', status: 'pending', payment_status: 'pending', store_pickup: false, cancel_reason: null, currency: 'EUR',
    items: [{ name: 'Mug', variant: 'Blue', quantity: 2, unit_price: 10, total_price: 20 }], total_amount: 20, discount_amount: 0, shipping_amount: 0, payment_fee: 0, final_amount: 20,
    vat: [{ rate: 21, base: 16.53, vat: 3.47 }], shipping_method: 'PPL', tracking_number: null, tracking_url: null, payment_method: 'Transfer', payment_details: { iban: 'CZ65' }, payment_qr: null, can_pay_online: false, pay_online_by: null, payment_processing: false, pay_by: null,
    name: 'Eva', company: null, delivery: { address: 'Main 1', city: 'Praha', postal_code: '11000', country: 'CZ' }, billing: null, pickup_point: null, customer_note: null, withdrawal_at: null, ...more,
  }) as any;
  const text = () => fixture.nativeElement.textContent as string;
  const open = (key: string | null, answer: any, payment: string | null = null) => {
    query = new BehaviorSubject(convertToParamMap(payment ? { payment } : {}));
    fragment = new BehaviorSubject<string | null>(key);
    shop = jasmine.createSpyObj('ShopPublicService', ['getOrder', 'payOrder', 'changeOrder', 'getInvoice']);
    shop.getOrder.and.returnValue(answer);
    const ctx = createPublicPageContext({ translations: { order: texts } });
    TestBed.configureTestingModule({
      imports: [OrderComponent],
      providers: [...ctx.providers, { provide: ShopPublicService, useValue: shop },
        { provide: ActivatedRoute, useValue: { paramMap: of(convertToParamMap({ number: '2026120001' })), fragment, queryParamMap: query } }]
    });
    fixture = TestBed.createComponent(OrderComponent);
    page = fixture.componentInstance;
    router = TestBed.inject(Router) as jasmine.SpyObj<Router>;
    if (!jasmine.isSpy(router.navigate)) spyOn(router, 'navigate').and.resolveTo(true);
    left = spyOn(page as any, 'leaveTo');
    fixture.detectChanges();
  };

  /**
   * @description The order of the link is loaded with the key of the fragment; a waiting transfer shows where to pay.
   * @input  number 2026120001, fragment 'secret'
   * @output getOrder with both; goods, IBAN, state; the first step current; link to the withdrawal with the number
   */
  it('shows the order of the link', () => {
    open('secret', of(order()));
    expect(shop.getOrder).toHaveBeenCalledOnceWith('2026120001', { key: 'secret' });
    ['Mug', 'Blue', 'CZ65', 'We have it', 'Waiting'].forEach(part => expect(text()).toContain(part));
    expect(fixture.nativeElement.querySelector('[aria-current="step"]').textContent).toBe('Received');
    expect(fixture.nativeElement.querySelector('a[href*="order=2026120001"]')).not.toBeNull();
  });

  /**
   * @description The difference of an order changed after it had been paid.
   * @input  due 5, −5
   * @output what is to be paid extra; what the shop returns
   */
  it('shows the difference of a changed order', () => {
    open('secret', of(order({ payment_status: 'paid', amount_due: 5 })));
    expect(text()).toContain('To be paid extra');
    TestBed.resetTestingModule();
    open('secret', of(order({ payment_status: 'paid', amount_due: -5 })));
    expect(text()).toContain('We return');
  });

  /**
   * @description A paid order whose price went up asks for the difference only; cash on delivery is not waited for; a free canceled order returns nothing.
   * @input  paid, to pay 5 of 20, by card and by transfer; pays_on_handover; canceled and paid without refund_expected
   * @output the text and the button with 5, the row of the transfer with 5; "You pay on delivery"; no note about the money
   */
  it('asks only for what is to be paid', () => {
    open('k', of(order({ payment_status: 'paid', amount_to_pay: 5, can_pay_online: true })));
    expect(text()).toContain('Still to pay');
    expect(fixture.nativeElement.querySelector('button.btn-main').textContent).toMatch(/\D5\D/);
    const rows = [...fixture.nativeElement.querySelectorAll('section:nth-of-type(2) dl div')].map((row: any) => row.textContent);
    expect(rows.at(-1)).not.toContain('20');
    TestBed.resetTestingModule();
    open('k', of(order({ pays_on_handover: true, payment_details: null })));
    expect(text()).toContain('You pay on delivery');
    TestBed.resetTestingModule();
    open('k', of(order({ status: 'canceled', payment_status: 'paid', refund_expected: false })));
    expect(text()).not.toContain('Money goes back');
  });

  /**
   * @description The address of the document stands under the delivery one only when it is another one.
   * @input  an order without it; with it; picked up in the shop by a company
   * @output one address; both; only the one of the document
   */
  it('shows the address of the document', () => {
    const billing = { address: 'Dlouhá 5', city: 'Brno', postal_code: '602 00', country: 'CZ' };
    open('secret', of(order()));
    expect(text()).toContain('Main 1');
    expect(text()).not.toContain('Billing');
    TestBed.resetTestingModule();
    open('secret', of(order({ billing })));
    ['Main 1', 'Billing', 'Dlouhá 5', '602 00 Brno'].forEach(part => expect(text()).toContain(part));
    TestBed.resetTestingModule();
    open('secret', of(order({ billing, delivery: null, store_pickup: true })));
    expect([text().includes('Main 1'), text().includes('Dlouhá 5')]).toEqual([false, true]);
  });

  /**
   * @description The button opens the payment page; a failure is explained, an order paid meanwhile is loaded again.
   * @input  can_pay_online; payOrder gives an address, then 502, then 409
   * @output leaves for the address once; "Try the payment later" and a working button; the order loaded again
   */
  it('pays by card', () => {
    open('k', of(order({ can_pay_online: true, payment_details: null })));
    const button = () => fixture.nativeElement.querySelector('button.btn-main') as HTMLButtonElement;
    expect(button().textContent).toContain('Pay by card');
    shop.payOrder.and.returnValue(of('https://pay.example/1'));
    button().click();
    page.pay();
    fixture.detectChanges();
    expect(shop.payOrder).toHaveBeenCalledOnceWith('2026120001', 'k');
    expect(left).toHaveBeenCalledOnceWith('https://pay.example/1');
    expect([button().disabled, button().textContent?.trim()]).toEqual([true, 'Opening']);

    page.paying.set(false);
    shop.payOrder.and.returnValue(throwError(() => ({ status: 502 })));
    page.pay();
    fixture.detectChanges();
    expect(text()).toContain('Try the payment later');
    expect(button().disabled).toBeFalse();

    shop.payOrder.and.returnValue(throwError(() => ({ status: 409 })));
    shop.getOrder.and.returnValue(of(order({ payment_status: 'paid', payment_details: null })));
    page.pay();
    fixture.detectChanges();
    expect(text()).toContain('Paid');
    expect(button()).toBeNull();
  });

  /**
   * @description Right after the checkout the payment page opens by itself, once: Back shows the order.
   * @input  history.state {placed, pay}; an order that can be paid; the page restored by the button Back
   * @output leaves for the payment; the state of the history without pay; the order loaded again, the button works
   */
  it('goes on to the payment after the checkout', () => {
    history.replaceState({ placed: true, pay: true }, '');
    const answer = of(order({ can_pay_online: true }));
    open(null, answer);
    shop.payOrder.and.returnValue(of('https://pay.example/2'));
    fragment.next('k');
    expect(left).toHaveBeenCalledOnceWith('https://pay.example/2');
    expect(history.state.pay).toBeFalse();
    window.dispatchEvent(Object.assign(new Event('pageshow'), { persisted: true }));
    expect([page.paying(), shop.getOrder.calls.count(), left.calls.count()]).toEqual([false, 2, 1]);
    history.replaceState(null, '');
  });

  /**
   * @description Back from the payment page: the order is loaded by the token of the payment, the address keeps only the lasting link.
   * @input  ?payment=tok: paid; given up; the bank still works; a wrong token
   * @output "Thank you"; "Not paid" with the button; "Bank works" without it; "Not found"; navigation with the key, no second request
   */
  it('shows how the payment ended', () => {
    open(null, of({ ...order({ payment_status: 'paid', payment_details: null }), order_key: 'secret' }), 'tok');
    expect(shop.getOrder).toHaveBeenCalledOnceWith('2026120001', { payment: 'tok' });
    expect(router.navigate).toHaveBeenCalledWith(['/shop/order', '2026120001'], { fragment: 'secret', replaceUrl: true });
    expect(text()).toContain('Thank you');
    fragment.next('secret');
    query.next(convertToParamMap({}));
    expect(shop.getOrder.calls.allArgs().filter(([, secret]) => 'key' in secret)).toEqual([]);

    const back = (more: object) => {
      shop.getOrder.and.returnValue(of({ ...order({ payment_details: null, ...more }), order_key: 'secret' }));
      query.next(convertToParamMap({ payment: 'tok' }));
      fixture.detectChanges();
    };
    back({ can_pay_online: true });
    expect(text()).toContain('Not paid');
    expect(text()).not.toContain('Thank you');
    back({ payment_processing: true });
    expect(text()).toContain('Bank works');
    expect(fixture.nativeElement.querySelector('button.btn-main')).toBeNull();
    shop.getOrder.and.returnValue(throwError(() => ({ status: 404 })));
    query.next(convertToParamMap({ payment: 'wrong' }));
    expect(page.state()).toBe('missing');
  });

  /**
   * @description An order sent in parts lists its parcels with their goods and tracking.
   * @input  a part sent: 1 mug, number A 1 with the link; a parcel without a number
   * @output its own sentence; the goods of both; one link
   */
  it('shows the parcels', () => {
    open('secret', of(order({ status: 'processing', partly_sent: true, parcels: [
      { sent_at: '2026-12-25T10:00:00Z', tracking_number: 'A 1', tracking_url: 'https://carrier.example/?id=A', items: [{ name: 'Mug', variant: 'Blue', quantity: 1 }] },
      { sent_at: '2026-12-26T10:00:00Z', tracking_number: null, tracking_url: null, items: [{ name: 'Book', variant: null, quantity: 1 }] },
    ] })));
    expect(text()).toContain('A part is coming');
    expect(text()).toContain('1 × Mug – Blue');
    expect(text()).toContain('1 × Book');
    expect(fixture.nativeElement.querySelectorAll('.parcels a').length).toBe(1);
  });

  /**
   * @description The QR code of a transfer is shown with its download, and only when the shop sent one.
   * @input  payment_qr a PNG; null
   * @output picture with a text and a download link; no picture
   */
  it('shows the QR code of a transfer', () => {
    open('k', of(order({ payment_qr: 'data:image/png;base64,AAAA' })));
    const image = fixture.nativeElement.querySelector('.qr img') as HTMLImageElement;
    expect([image.getAttribute('src'), image.alt]).toEqual(['data:image/png;base64,AAAA', 'QR payment']);
    const link = fixture.nativeElement.querySelector('.qr a') as HTMLAnchorElement;
    expect([link.download, link.getAttribute('href')]).toEqual(['qr-2026120001.png', 'data:image/png;base64,AAAA']);
    page.order.set(order());
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.qr')).toBeNull();
  });

  /**
   * @description Pickup in the store is ready, not on the way; a canceled order has no way and no withdrawal; the date of a sent
   *   withdrawal replaces the link.
   * @input  shipped with store_pickup; canceled with a reason; pending with withdrawal_at
   * @output "Ready" and "Pick it up"; the reason, no steps; the text instead of the link
   */
  it('explains the states', () => {
    open('k', of(order({ status: 'shipped', store_pickup: true, payment_details: null })));
    expect(page.way(page.order()!).map(s => [s.text, s.done, s.current])).toEqual([['Received', true, false], ['Preparing', true, false], ['Ready', false, true], ['Picked up', false, false]]);
    expect(text()).toContain('Pick it up');
    page.order.set(order({ status: 'canceled', cancel_reason: 'Sold out' }));
    fixture.detectChanges();
    expect(text()).toContain('Sold out');
    expect(fixture.nativeElement.querySelector('.way')).toBeNull();
    expect(text()).not.toContain('Withdraw');
    page.order.set(order({ withdrawal_at: '2026-12-25T10:00:00Z' }));
    fixture.detectChanges();
    expect(text()).toContain('You withdrew on');
  });

  /**
   * @description A link without its key is not asked for at all; a wrong one looks the same; a failure can be tried again.
   * @input  no fragment; 404; 500 then the button
   * @output "Not found" without a request; "Not found"; "Try later", then the order
   */
  it('explains wrong links and failures', () => {
    open(null, of(order()));
    expect(shop.getOrder).not.toHaveBeenCalled();
    expect(text()).toContain('Not found');
    shop.getOrder.and.returnValue(throwError(() => ({ status: 404 })));
    fragment.next('wrong');
    fixture.detectChanges();
    expect(text()).toContain('Not found');
    shop.getOrder.and.returnValue(throwError(() => ({ status: 500 })));
    fragment.next('right');
    fixture.detectChanges();
    expect(text()).toContain('Try later');
    shop.getOrder.and.returnValue(of(order()));
    (fixture.nativeElement.querySelector('button.btn-main') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(page.state()).toBe('shown');
  });

  /**
   * @description The buyer cancels the order after a question; when the shop was faster, the page says so and shows the present state.
   * @input  can_cancel of a paid order: asked, kept, asked, confirmed; the same with 409 and with 500
   * @output no request before the answer; changeOrder(number, key, null); canceled with the note about the money; "Too late" and the order loaded again; "Later"
   */
  it('cancels the order', () => {
    const click = (name: string) => {
      [...fixture.nativeElement.querySelectorAll('button')].find((b: any) => b.textContent.trim() === name)!.click();
      fixture.detectChanges();
    };
    open('k', of(order({ can_cancel: true, payment_status: 'paid', refund_on_cancel: true })));
    expect(text()).not.toContain('Withdraw');
    click('Cancel it');
    expect(text()).toContain('Really?');
    expect(text()).toContain('Money goes back');
    click('No');
    expect(shop.changeOrder).not.toHaveBeenCalled();
    shop.changeOrder.and.returnValue(of(order({ status: 'canceled', payment_status: 'paid', refund_expected: true })));
    click('Cancel it');
    click('Yes');
    expect(shop.changeOrder).toHaveBeenCalledOnceWith('2026120001', 'k', null);
    expect(text()).toContain('Canceled');
    expect(text()).toContain('Money goes back');
    expect(fixture.nativeElement.querySelector('#order-change[role="status"]').textContent).toContain('It is canceled');

    for (const [status, note, loads] of [[409, 'Too late', 2], [500, 'Later', 2]] as const) {
      shop.changeOrder.and.returnValue(throwError(() => ({ status })));
      page.change(null);
      fixture.detectChanges();
      expect(text()).toContain(note);
      expect(shop.getOrder).toHaveBeenCalledTimes(loads);
    }
  });

  /**
   * @description An unpaid order offers other payments with the price of the whole order.
   * @input  two choices; opened, kept, opened, the second one chosen
   * @output nothing offered before; the total with the fee; changeOrder(number, key, 7); the order with the new payment, the choices closed
   */
  it('changes the payment', () => {
    open('k', of(order({ payment_choices: [{ id: 5, name: 'Card', fee: 0, total: 20 }, { id: 7, name: 'Cash', fee: 2, total: 22 }] })));
    const choices = () => [...fixture.nativeElement.querySelectorAll('.choices button')] as HTMLButtonElement[];
    expect(choices().length).toBe(0);
    page.asking.set('payment');
    fixture.detectChanges();
    expect(choices()[1].textContent).toContain('22');
    shop.changeOrder.and.returnValue(of(order({ payment_method: 'Cash', payment_choices: [] })));
    choices()[1].click();
    fixture.detectChanges();
    expect(shop.changeOrder).toHaveBeenCalledOnceWith('2026120001', 'k', 7);
    expect([text().includes('Cash'), choices().length, page.asking()]).toEqual([true, 0, '']);
  });

  /**
   * @description Documents of the order can be saved; a failure is said on the page.
   * @input  an order without documents; with one; an error
   * @output no card; getInvoice with the key of the link, the PDF named by the number; the message
   */
  it('saves the documents of the order', () => {
    open('secret', of(order()));
    expect(text()).not.toContain('Documents');
    TestBed.resetTestingModule();
    texts.invoices_heading = 'Documents';
    texts.invoice_failed = 'Try to save it later';
    open('secret', of(order({ invoices: [{ id: 7, number: 'FV/1', title: 'Invoice', issued_on: '2026-12-26' }] })));
    expect(text()).toContain('Documents');
    const names: string[] = [];
    spyOn(HTMLAnchorElement.prototype, 'click').and.callFake(function (this: HTMLAnchorElement) { names.push(this.download); });
    shop.getInvoice.and.returnValue(of(new Blob(['x'])));
    fixture.nativeElement.querySelector('.invoices button').click();
    expect(shop.getInvoice).toHaveBeenCalledOnceWith('2026120001', 'secret', 7);
    expect([names, page.loadingInvoice()]).toEqual([['FV-1.pdf'], null]);
    shop.getInvoice.and.returnValue(throwError(() => ({ status: 500 })));
    page.downloadInvoice({ id: 7, number: 'FV/1' });
    fixture.detectChanges();
    expect(text()).toContain('Try to save it later');
  });
});
