/**
 * @file public-data.service.spec.ts
 * @path src/app/apps/shop/public/components/services/public-data.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ShopPublicService (storefront API): query building for products,
 *   the no_pagination lists, product detail, price of the cart, order creation and the
 *   translated error messages (network, 404, 422 with / without API message, 500, other).
 * @dependencies
 * - HttpTestingController; LocalizationService stub (getText returns the key).
 */

import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';

import { ShopPublicService } from './public-data.service';
import { LocalizationService } from '../../../../../shared/services/localization.service';
import { environment } from '../../../../../../environments/environment';

const API = `${environment.base_api_url}/shop/public`;

describe('ShopPublicService', () => {
  let service: ShopPublicService;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), { provide: LocalizationService, useValue: { getCurrentLanguage: () => 'en', getText: (k: string) => k === 'api_errors.network' ? 'Network: {message}' : k } }]
    });
    service = TestBed.inject(ShopPublicService);
    http = TestBed.inject(HttpTestingController);
  });
  afterEach(() => http.verify());

  /**
   * @description Product list sends only non-empty filters and returns the page `{data, meta}`;
   *   lists use no_pagination; detail, quote and order go to their endpoints; everything but the
   *   page returns the payload (`data`) of the envelope (finding #6). The language of the page goes with every question.
   * @input getProducts({page 2, search '', category_id null, x undefined, sort 'price'}); lists; detail 'mug'; quote; order.
   * @output ?page=2&sort=price&lang=en (page kept); ?no_pagination=true ×3 (lists); /products/mug {id 1}; POST checkout/quote → the price; POST create-order → payload.
   */
  it('calls the storefront endpoints', () => {
    let page: any;
    service.getProducts({ page: 2, search: '', category_id: null, x: undefined, sort: 'price' }).subscribe(p => (page = p));
    http.expectOne(`${API}/products?page=2&sort=price&lang=en`).flush({ data: [], meta: { total: 0 } });
    expect(page).toEqual({ data: [], meta: { total: 0 } });
    service.getProducts().subscribe();
    http.expectOne(`${API}/products?lang=en`).flush({ data: [] });

    const lists: any[] = [];
    service.getCategories().subscribe(r => lists.push(r));
    service.getShippingMethods().subscribe(r => lists.push(r));
    service.getPaymentMethods().subscribe(r => lists.push(r));
    for (const list of ['categories', 'shipping-methods', 'payment-methods']) {
      http.expectOne(`${API}/${list}?no_pagination=true&lang=en`).flush({ data: [list] });
    }
    expect(lists).toEqual([['categories'], ['shipping-methods'], ['payment-methods']]);

    let detail: any;
    service.getProductDetail('mug').subscribe(d => (detail = d));
    http.expectOne(`${API}/products/mug?lang=en`).flush({ data: { id: 1 }, meta: { pickup_stores: [{ id: 5 }], related: [{ id: 6 }] } });
    expect(detail).toEqual({ id: 1, pickup_stores: [{ id: 5 }], parameters: [], downloads: [], related: [{ id: 6 }], reviews: null });
    expect(service.productFileUrl(1, 7)).toBe(`${API}/products/1/files/7?lang=en`);

    let reviews: any;
    service.getReviews(1, 2).subscribe(r => (reviews = r));
    http.expectOne(`${API}/products/1/reviews?page=2`).flush({ data: [{ id: 3 }], meta: { current_page: 2, last_page: 3 } });
    expect(reviews).toEqual({ reviews: [{ id: 3 }], more: true });
    service.sendReview('2026', 'secret', { product_id: 1, name: 'Mug', rating: 4, author: ' ', content: ' Good ' }).subscribe();
    const review = http.expectOne(`${API}/orders/2026/review`);
    expect(review.request.body).toEqual({ key: 'secret', product_id: 1, rating: 4, author: null, content: 'Good' });
    review.flush({ data: {} });

    let token: any; let cart: any;
    service.askReminder('eva@example.com', [{ product_id: 1, product_variant_id: null, quantity: 2, product_name: 'Mug' } as any], 'old').subscribe(r => (token = r));
    const ask = http.expectOne(`${API}/cart-reminders`);
    expect(ask.request.body).toEqual({ email: 'eva@example.com', consent: true, items: [{ product_id: 1, product_variant_id: null, quantity: 2 }], replaces: 'old', lang: 'en' });
    ask.flush({ data: { token: 'new', confirmed: false } });
    let confirmed: any;
    service.confirmReminder('link').subscribe(r => (confirmed = r));
    const click = http.expectOne(`${API}/cart-reminders/confirm`);
    expect(click.request.body).toEqual({ token: 'link' });
    click.flush({ data: { confirmed: true } });
    service.getReminderCart('new').subscribe(r => (cart = r));
    http.expectOne(`${API}/cart-reminders/cart`).flush({ data: [{ product_id: 1 }] });
    service.forgetReminder('new').subscribe();
    http.expectOne(`${API}/cart-reminders/forget`).flush(null);
    expect([token, confirmed, cart]).toEqual([{ token: 'new', confirmed: false }, true, [{ product_id: 1 }]]);

    let quote: any; let created: any;
    service.getQuote({ items: [], coupon_code: 'SAVE' }).subscribe(r => (quote = r));
    const priced = http.expectOne(`${environment.base_api_url}/shop/checkout/quote`);
    expect(priced.request.body).toEqual({ items: [], coupon_code: 'SAVE', lang: 'en' });
    priced.flush({ data: { lines: [] } });
    service.createOrder({ a: 1 }).subscribe(r => (created = r));
    const order = http.expectOne(`${environment.base_api_url}/shop/checkout/create-order`);
    expect(order.request.method).toBe('POST');
    order.flush({ data: { order_number: 'O-1' }, meta: { order_key: 'secret' } });
    expect([quote, created]).toEqual([{ lines: [] }, { order_number: 'O-1', order_key: 'secret', pay_online: false }]);

    let shownOrder: any;
    service.getOrder('O-1', { key: 'secret' }).subscribe(r => (shownOrder = r));
    const shown = http.expectOne(`${API}/orders/O-1`);
    expect([shown.request.method, shown.request.body]).toEqual(['POST', { key: 'secret' }]);
    shown.flush({ data: { status: 'pending' }, meta: { order_key: 'secret' } });
    expect(shownOrder).toEqual({ status: 'pending', order_key: 'secret' });

    let address = '';
    service.payOrder('O-1', 'secret').subscribe(r => (address = r));
    const paid = http.expectOne(`${API}/orders/O-1/pay`);
    expect(paid.request.body).toEqual({ key: 'secret' });
    paid.flush({ data: { url: 'https://pay.example' } });
    expect(address).toBe('https://pay.example');

    let pdf: Blob | undefined;
    service.getInvoice('O-1', 'secret', 7).subscribe(r => (pdf = r));
    const file = http.expectOne(`${API}/orders/O-1/invoices/7`);
    expect([file.request.method, file.request.body, file.request.responseType]).toEqual(['POST', { key: 'secret' }, 'blob']);
    file.flush(new Blob(['x']));
    expect(pdf!.size).toBe(1);
  });

  /**
   * @description The withdrawal from the contract is sent as it is and the receipt is unwrapped.
   * @input  sendWithdrawal({ order_number: 'O-1' }); answer { data: { submitted_at, order_number } }
   * @output POST shop/public/withdrawals with the body; the receipt
   */
  it('sends a withdrawal', () => {
    let receipt: any;
    service.sendWithdrawal({ order_number: 'O-1' }).subscribe(r => (receipt = r));
    const request = http.expectOne(`${API}/withdrawals`);
    expect([request.request.method, request.request.body]).toEqual(['POST', { order_number: 'O-1' }]);
    request.flush({ data: { submitted_at: '2026-12-24T10:00:00Z', order_number: 'O-1' } });
    expect(receipt).toEqual({ submitted_at: '2026-12-24T10:00:00Z', order_number: 'O-1' });
  });

  /**
   * @description Errors become an Error with a translated message.
   * @input Network ErrorEvent; 404; 422 with message; 422 without; 429; 500; 403.
   * @output 'Network: offline'; 'api_errors.not_found'; 'api_errors.quantity_unavailable' twice (the English API
   *   message is not shown, finding #53); 'api_errors.too_many_requests'; 'api_errors.server'; 'api_errors.generic'.
   */
  it('maps errors to translated messages', () => {
    spyOn(console, 'error');
    const message = (flush: (req: any) => void) => {
      let msg = '';
      service.getProductDetail(1).subscribe({ error: (e: Error) => (msg = e.message) });
      flush(http.expectOne(`${API}/products/1?lang=en`));
      return msg;
    };
    expect(message(r => r.error(new ErrorEvent('error', { message: 'offline' })))).toBe('Network: offline');
    expect(message(r => r.flush({}, { status: 404, statusText: 'x' }))).toBe('api_errors.not_found');
    expect(message(r => r.flush({ message: 'Out of stock' }, { status: 422, statusText: 'x' }))).toBe('api_errors.quantity_unavailable');
    expect(message(r => r.flush({}, { status: 429, statusText: 'x' }))).toBe('api_errors.too_many_requests');
    expect(message(r => r.flush({}, { status: 422, statusText: 'x' }))).toBe('api_errors.quantity_unavailable');
    expect(message(r => r.flush({}, { status: 500, statusText: 'x' }))).toBe('api_errors.server');
    expect(message(r => r.flush({}, { status: 403, statusText: 'x' }))).toBe('api_errors.generic');
  });
});
