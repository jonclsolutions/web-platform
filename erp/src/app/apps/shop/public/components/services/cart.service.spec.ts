/**
 * @file cart.service.spec.ts
 * @path src/app/apps/shop/public/components/services/cart.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of CartService: adding products / variants (price with VAT
 *   required, image fallbacks, stock cap, merge of the same item), quantity changes, removal,
 *   totals incl. VAT, persistence in localStorage (restored also from old carts with the removed
 *   reservation fields, broken JSON ignored), clear, no reservation timer (finding #42) and the
 *   payment simulation request.
 * @dependencies
 * - HttpTestingController; real localStorage ('shop_cart' cleared around tests); fakeAsync for
 *   the effect that saves the cart.
 */

import { TestBed, discardPeriodicTasks, fakeAsync, tick } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';

import { CartService } from './cart.service';
import { CurrencyService } from './currency.service';
import { environment } from '../../../../../../environments/environment';

describe('CartService', () => {
  let service: CartService;
  const prices = (withVat: number, vat = 21) => ({ price_with_vat: withVat, price_without_vat: withVat / (1 + vat / 100), vat_rate: vat });
  const product = (over: any = {}) => ({ id: 1, name: 'Mug', slug: 'mug', stock_quantity: 5, prices: prices(12.1), images: [], ...over });

  /** Creates the service (reads the stored cart) and flushes the save effect. */
  function create(): CartService {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
    const s = TestBed.inject(CartService);
    TestBed.tick();
    return s;
  }
  const stored = () => JSON.parse(localStorage.getItem('shop_cart')!);

  beforeEach(() => localStorage.removeItem('shop_cart'));
  afterEach(() => localStorage.removeItem('shop_cart'));

  /**
   * @description New product: price / VAT from the product, image fallbacks (primary → first →
   *   placeholder), quantity capped by stock, totals; saved; no reservation fields (finding #42).
   * @input addItem(mug, null, 7) with stock 5 and a primary image; product without images.
   * @output quantity 5, total 60.5, image of the primary, id '1_novariant'; placeholder; stored items.
   */
  it('adds products with price, image and stock cap', fakeAsync(() => {
    service = create();
    service.addItem(product({ images: [{ url: 'a.jpg' }, { url: 'p.jpg', is_primary: true }] }), null, 7);
    const item = service.cartItems()[0];
    expect([item.id, item.quantity, item.total_price, item.product_image, item.vat_rate]).toEqual(['1_novariant', 5, 60.5, 'p.jpg', 21]);
    expect('reservedAt' in item).toBeFalse();
    expect('expiresAt' in (service as any).cartSignal()).toBeFalse();

    service.addItem(product({ id: 2, images: [{ url: 'first.jpg' }] }), null);
    service.addItem(product({ id: 3, images: undefined, stock_quantity: undefined }), null);
    expect(service.cartItems().map(i => i.product_image)).toEqual(['p.jpg', 'first.jpg', 'assets/images/placeholder-product.png']);
    expect(service.cartItems()[2].stock_quantity).toBe(2);
    expect(service.cartCount()).toBe(3);
    expect(service.totalQuantity()).toBe(7);
    TestBed.tick();
    expect(stored().items.length).toBe(3);
    discardPeriodicTasks();
  }));

  /**
   * @description Variants use their own price, VAT, stock and image; the same item added again
   *   is merged (capped by stock); a missing / zero price is refused.
   * @input Variant 9 (price 24.2, VAT 10, stock 3, image); add it twice (2 + 2); product without prices.
   * @output id '1_9', unit 24.2, vat 10, image v.jpg, quantity 3 (cap); refused + console.error.
   */
  it('handles variants, merging and missing prices', fakeAsync(() => {
    service = create();
    const variant = { id: 9, variant_name: 'Blue', stock_quantity: 3, prices: prices(24.2, 10), images: [{ url: 'v.jpg' }] };
    service.addItem(product(), variant, 2);
    service.addItem(product(), variant, 2);
    const item = service.cartItems()[0];
    expect([item.id, item.unit_price, item.vat_rate, item.product_image, item.variant_name, item.quantity]).toEqual(['1_9', 24.2, 10, 'v.jpg', 'Blue', 3]);
    expect(service.cartCount()).toBe(1);

    spyOn(console, 'error');
    service.addItem(product({ id: 5, prices: null }), null);
    service.addItem(product({ id: 6 }), { id: 1, prices: { price_with_vat: 0, vat_rate: 21 } });
    expect(service.cartCount()).toBe(1);
    expect(console.error).toHaveBeenCalledTimes(2);
    discardPeriodicTasks();
  }));

  /**
   * @description Quantity update (capped by stock), 0 removes, remove the last item; totals and VAT.
   * @input 2 items (12.10 VAT 21 ×2, 11 VAT 10 ×1); update to 9; update to 0; remove the last.
   * @output subtotal 35.2; tax 4.2 + 1; capped at 5; item removed; empty cart.
   */
  it('updates quantities, removes items and computes totals', fakeAsync(() => {
    service = create();
    service.addItem(product(), null, 2);
    service.addItem(product({ id: 2, prices: prices(11, 10) }), null, 1);
    expect(service.subtotal()).toBeCloseTo(35.2, 5);
    expect(service.totalPrice()).toBeCloseTo(35.2, 5);
    expect(service.totalTax()).toBeCloseTo(4.2 + 1, 5);

    service.updateItemQuantity('1_novariant', 9);
    expect(service.cartItems()[0].quantity).toBe(5);
    expect(service.cartItems()[0].total_price).toBeCloseTo(60.5, 5);
    service.updateItemQuantity('1_novariant', 0);
    expect(service.cartItems().map(i => i.id)).toEqual(['2_novariant']);
    service.updateItemQuantity('missing', 3);
    service.removeItem('2_novariant');
    expect(service.cartCount()).toBe(0);
    discardPeriodicTasks();
  }));

  /**
   * @description The stored cart is restored - also an old one with the removed `expiresAt` in the
   *   past (no "expiry" any more, finding #42); broken JSON or a cart without items is ignored;
   *   clear() empties memory and storage.
   * @input Stored cart; stored old cart with expiresAt in the past; clear(); stored {}; '{broken'.
   * @output Items restored twice; storage without the item after clear; empty; empty + console.error.
   */
  it('restores, ignores broken data and clears the cart', fakeAsync(() => {
    const item = { id: '1_novariant', quantity: 1, total_price: 10, vat_rate: 21, unit_price: 10, stock_quantity: 3 };
    localStorage.setItem('shop_cart', JSON.stringify({ items: [item], expiresAt: Date.now() + 60000, createdAt: 1 }));
    service = create();
    expect(service.cartCount()).toBe(1);
    discardPeriodicTasks();

    TestBed.resetTestingModule();
    localStorage.setItem('shop_cart', JSON.stringify({ items: [item], expiresAt: Date.now() - 1, createdAt: 1 }));
    service = create();
    expect(service.cartCount()).toBe(1);
    service.clear();
    expect(service.cartCount()).toBe(0);
    expect(localStorage.getItem('shop_cart')).not.toContain('1_novariant');
    discardPeriodicTasks();

    TestBed.resetTestingModule();
    localStorage.setItem('shop_cart', '{}');
    service = create();
    expect(service.cartCount()).toBe(0);
    discardPeriodicTasks();

    TestBed.resetTestingModule();
    spyOn(console, 'error');
    localStorage.setItem('shop_cart', '{broken');
    service = create();
    expect(service.cartCount()).toBe(0);
    expect(console.error).toHaveBeenCalled();
    discardPeriodicTasks();
  }));

  /**
   * @description The prices of now from the checkout replace the stored ones (shop audit
   *   2026-12-24, N-02): matched by the product and the variant, the totals follow, other lines stay.
   * @input Mug ×2 at 12.1, its variant 9 ×1 at 24.2, product 3; new prices of the mug 36 / 12 % and of variant 9: 20.
   * @output totals 72 / 20 / 12.1; vat of the mug 12; saved in the storage.
   */
  it('takes over the current prices', fakeAsync(() => {
    service = create();
    service.addItem(product(), null, 2);
    service.addItem(product(), { id: 9, variant_name: 'Blue', stock_quantity: 3, prices: prices(24.2) }, 1);
    service.addItem(product({ id: 3 }), null, 1);
    service.applyPrices([
      { product_id: 1, product_variant_id: null, unit_price: 36, price_without_vat: 32.14, vat_rate: 12 },
      { product_id: 1, product_variant_id: 9, unit_price: 20, price_without_vat: 16.53, vat_rate: 21 }
    ], 'EUR');
    expect(service.cartItems().map(i => [i.unit_price, i.total_price, i.vat_rate])).toEqual([[36, 72, 12], [20, 20, 21], [12.1, 12.1, 21]]);
    expect(service.subtotal()).toBeCloseTo(104.1, 5);
    TestBed.tick();
    expect(stored().items[0].unit_price).toBe(36);
    discardPeriodicTasks();
  }));

  /**
   * @description No reservation timer runs any more (finding #42) - nothing is scheduled.
   * @input create(); add an item; flush timers.
   * @output no pending periodic timer (fakeAsync would fail on leftovers otherwise).
   */
  it('runs no reservation timer', fakeAsync(() => {
    service = create();
    service.addItem(product(), null);
    tick(60_000);
    expect(service.cartCount()).toBe(1);
  }));

  /**
   * @description Payment simulation posts the order id and its payment token to the checkout endpoint.
   * @input simulatePayment(7, 'tok').
   * @output POST …/shop/checkout/simulate-payment {order_id: 7, payment_token: 'tok'}.
   */
  it('requests the payment simulation', fakeAsync(() => {
    service = create();
    service.simulatePayment(7, 'tok').subscribe();
    const req = TestBed.inject(HttpTestingController).expectOne(`${environment.base_api_url}/shop/checkout/simulate-payment`);
    expect(req.request.body).toEqual({ order_id: 7, payment_token: 'tok' });
    req.flush({});
    discardPeriodicTasks();
  }));

  /**
   * @description One cart has one currency: another one chosen on the storefront loads the prices of the cart in it;
   *   goods without a price in it are marked, a product added in the other currency joins the repriced cart.
   * @input Mug at 12.1 EUR; the visitor chooses CZK; the quote answers 300 CZK; then a product without a CZK price.
   * @output quote asked with currency CZK; cart in CZK, 300 and saved; not_in_currency with price 0; a failed quote is logged.
   */
  it('follows the chosen currency', fakeAsync(() => {
    service = create();
    const http = TestBed.inject(HttpTestingController);
    const currencies = TestBed.inject(CurrencyService);
    const quote = () => http.expectOne(request => request.url.endsWith('/shop/checkout/quote'));
    const answer = (price: number, problem: string | null = null) => ({ data: { currency: 'CZK', lines: [{ product_id: 1, product_variant_id: null, unit_price: price, price_without_vat: 0, vat_rate: 21, problem }] } });
    service.addItem(product(), null, 2);
    expect(service.currency()).toBe('EUR');

    currencies.options.set(['EUR', 'CZK']);
    currencies.choose('CZK');
    TestBed.tick();
    const request = quote();
    expect(request.request.body.currency).toBe('CZK');
    request.flush(answer(300));
    TestBed.tick();
    expect([service.currency(), service.subtotal(), stored().currency]).toEqual(['CZK', 600, 'CZK']);

    service.addItem(product({ id: 2, prices: { ...prices(10), currency: 'EUR' } }), null);
    quote().flush(answer(0, 'no_price'));
    expect([service.cartItems()[0].unit_price, service.cartItems()[0].not_in_currency]).toEqual([0, true]);

    spyOn(console, 'error');
    currencies.choose('EUR');
    TestBed.tick();
    http.match(r => r.url.endsWith('/shop/checkout/quote')).forEach(r => r.flush(null, { status: 500, statusText: 'x' }));
    expect(console.error).toHaveBeenCalled();
    localStorage.removeItem('shop_currency');
    discardPeriodicTasks();
  }));
});
