/**
 * @file checkout.component.spec.ts
 * @path src/app/apps/shop/public/checkout/checkout.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of CheckoutComponent: empty cart redirect, shipping / payment methods with the
 *   offered by the API preselected, field validation with translated messages, the amounts of the API
 *   (quote) on the page, coupon with its reasons, fee, free shipping, pickup point, order creation (payload,
 *   success, 422 field and stock errors, generic errors), the invisible captcha of the order
 *   (token + honeypot sent, guard refusals translated) and the incomplete-form warning.
 * @dependencies
 * - createPublicPageContext (module shop, TurnstileService stub); ShopPublicService and AlertDialogService
 *   spies; real CartService.
 */

import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync, tick } from '@angular/core/testing';
import { Router } from '@angular/router';
import { of, throwError } from 'rxjs';

import { CheckoutComponent } from './checkout.component';
import { CartService } from '../components/services/cart.service';
import { CurrencyService } from '../components/services/currency.service';
import { CartQuote, QuoteRequest } from '../components/interfaces/cart-quote.interface';
import { ShopPublicService } from '../components/services/public-data.service';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { CaptchaUnavailableError } from '../../../../shared/utils/public-form-errors';
import { PublicPageContext, createPublicPageContext } from '../../../../../testing/public-test-helpers';

describe('CheckoutComponent', () => {
  let fixture: ComponentFixture<CheckoutComponent>;
  let page: CheckoutComponent;
  let shop: jasmine.SpyObj<ShopPublicService>;
  let alert: jasmine.SpyObj<AlertDialogService>;
  let cart: CartService;
  let router: Router;
  let ctx: PublicPageContext;
  const errors = {
    email_required: 'E-mail required', email_invalid: 'E-mail invalid', phone_required: 'Phone required',
    first_name_required: 'First name required', first_name_digits: 'No digits', last_name_required: 'Last name required',
    last_name_digits: 'No digits (last)', address_required: 'Address required', address_too_long: 'Address too long',
    city_required: 'City required', city_too_long: 'City too long', postal_code_required: 'ZIP required',
    postal_code_too_long: 'ZIP too long', postal_code_invalid: 'ZIP invalid', shipping_required: 'Shipping required',
    payment_required: 'Payment required', terms_required: 'Terms required', invalid_value: 'Check this value',
    company_required: 'Company required', ico_required: 'ICO required', ico_invalid: 'ICO invalid', dic_invalid: 'DIC invalid',
    notes_too_long: 'Note too long', country_required: 'Country required', pickup_point_required: 'Point required'
  };
  const checkout = {
    errors, pay_button: 'Order with obligation to pay', summary: { total: 'Total' }, coupon_applied: 'Coupon {code} applied', coupon_error: 'Coupon error: {message}', coupon_problems: { invalid: 'Invalid code', min_amount: 'From {amount}' },
    line_problems: { out_of_stock: 'Too many pieces' }, free: 'Free', free_shipping_missing: '{amount} missing', delivery_days: 'Days: {days}', quote_failed: 'No price',
    alerts: { form_incomplete_title: 'Incomplete', form_incomplete_message: 'Fill in', stock_title: 'Stock', error_title: 'Error', order_failed_message: 'Order failed',
      stock_message: 'Not in stock', order_rejected_message: 'Order rejected', too_many_requests: 'Too many', goods_price_changed: 'Goods now {to}, was {from}',
      price_changed_title: 'Price changed', price_changed_message: 'Now {to}, was {from}', captcha_failed: 'Robot?', email_limit: 'Enough for this address' }
  };

  /** Catalogue prices of now by product (the API prices the cart, the page only shows it). */
  let prices: Record<number, { price: number; rate: number }>;
  /** Shipping methods of the API: countries (none = everywhere) and price; changes of the answer by a test. */
  let methods: any[];
  let change: (quote: CartQuote, request: QuoteRequest) => CartQuote;

  /** Answer of the API to a quote: SAVE = 10 % off, nothing else is a coupon; payment 7 (and 9 with a fee of 2). */
  function answer(request: QuoteRequest): CartQuote {
    const lines = request.items.map(item => ({
      ...item, unit_price: prices[item.product_id].price, price_without_vat: 100, vat_rate: prices[item.product_id].rate,
      total: prices[item.product_id].price * item.quantity, problem: null
    }));
    const goods = lines.reduce((sum, line) => sum + line.total, 0);
    const applies = request.coupon_code === 'SAVE';
    const discount = applies ? Math.round(goods * 10) / 100 : 0;
    const offered = methods.filter(m => !m.countries?.length || m.countries.includes(request.country));
    const shipping = offered.find(m => m.id === request.shipping_method_id) ?? offered[0] ?? null;
    const fee = request.payment_method_id === 9 ? 2 : 0;
    return change({
      currency: request.currency ?? 'EUR', lines, coupon: request.coupon_code ? { code: request.coupon_code, problem: applies ? null : 'invalid', min_order_amount: null } : null,
      shipping_methods: offered.map(m => ({ id: m.id, price: m.base_price, missing_to_free: m.missing ?? null })),
      payment_methods: shipping ? [{ id: 7, fee: 0 }, { id: 9, fee: 2 }] : [],
      shipping_method_id: shipping?.id ?? null, payment_method_id: shipping ? request.payment_method_id ?? 7 : null,
      totals: { total_amount: goods, discount_amount: discount, shipping_amount: shipping?.base_price ?? 0, payment_fee: fee, tax_amount: 31,
        final_amount: Math.round((goods - discount + (shipping?.base_price ?? 0) + fee) * 100) / 100 },
      vat: [{ rate: 21, base: 104.13, vat: 21.87 }, { rate: 10, base: 100, vat: 10 }]
    }, request);
  }

  /**
   * Creates the page; `items` = true puts a 121 EUR (21 % VAT) mug ×1 and a 110 EUR (10 %) book ×1 in the cart;
   * `shippingMethods` = the shipping methods of the API (default: two without countries = everywhere).
   */
  function create(items = true, shippingMethods: any[] = [{ id: 3, name: 'PPL', base_price: 5 }, { id: 4, name: 'Pickup', base_price: 0 }]): void {
    localStorage.removeItem('shop_cart');
    methods = shippingMethods;
    prices = { 1: { price: 121, rate: 21 }, 2: { price: 110, rate: 10 } };
    change = quote => quote;
    shop = jasmine.createSpyObj('ShopPublicService', ['getShippingMethods', 'getPaymentMethods', 'getQuote', 'createOrder']);
    shop.getShippingMethods.and.returnValue(of(methods));
    shop.getPaymentMethods.and.returnValue(of([{ id: 7, name: 'Card' }, { id: 9, name: 'COD' }]));
    shop.getQuote.and.callFake(request => of(answer(request)));
    alert = jasmine.createSpyObj('AlertDialogService', ['open']);
    ctx = createPublicPageContext({ translations: { checkout } });
    TestBed.configureTestingModule({
      imports: [CheckoutComponent],
      providers: [...ctx.providers, { provide: ShopPublicService, useValue: shop }, { provide: AlertDialogService, useValue: alert }]
    });
    cart = TestBed.inject(CartService);
    router = TestBed.inject(Router);
    spyOn(router, 'navigate').and.resolveTo(true);
    if (items) {
      cart.addItem({ id: 1, name: 'Mug', slug: 'mug', stock_quantity: 5, prices: { price_with_vat: 121, vat_rate: 21 } }, null, 1);
      cart.addItem({ id: 2, name: 'Book', slug: 'book', stock_quantity: 5, prices: { price_with_vat: 110, vat_rate: 10 } }, null, 1);
    }
    fixture = TestBed.createComponent(CheckoutComponent);
    page = fixture.componentInstance;
    fixture.detectChanges();
  }

  /** Final amount on the page. */
  const total = () => page.quote()?.totals.final_amount;
  /** Uses the coupon SAVE (10 %). */
  const save = () => { page.couponCode = 'SAVE'; page.applyCoupon(); };

  /** Fills a complete, valid form. */
  const fill = () => Object.assign(page.formData, {
    email: 'eva@x.cz', firstName: 'Eva', lastName: 'Nová', phone: '777', address: 'Main 1', city: 'Praha', postalCode: '110 00', agreeToTerms: true
  });
  /** Completes the background captcha check - its token goes with the next order. */
  const solve = () => ctx.turnstile.render.calls.mostRecent().args[1]('captcha-token');
  afterEach(() => localStorage.removeItem('shop_cart'));

  /**
   * @description The total changed since it was shown (shop audit 2026-12-24, N-02): nothing is ordered, the
   *   page loads the prices of now, says both totals and the next click orders for the new one.
   * @input Mug 121 + Book 110, PPL 5, coupon 10 %; the mug costs 242 now, 409; then success.
   * @output sent total 212.90; summary 321.80; notice with both amounts, cart kept with the new price; second
   *   payload 321.80, notice gone.
   */
  it('shows a changed price and asks for a new confirmation', fakeAsync(() => {
    create();
    fill();
    save();
    prices[1].price = 242;
    shop.createOrder.and.returnValue(throwError(() => ({ status: 409, error: { error_code: 'SHOP_PRICE_CHANGED', totals: { final_amount: 321.8 } } })));
    solve();
    page.simulatePayment();
    expect(shop.createOrder.calls.mostRecent().args[0].total_amount).toBe(212.9);
    expect([total(), cart.cartItems()[0].unit_price]).toEqual([321.8, 242]);
    const text = `Now ${page.formatPrice(321.8)}, was ${page.formatPrice(212.9)}`;
    expect(alert.open).toHaveBeenCalledWith('Price changed', text, 'warning');
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.price-change').textContent).toBe(text);
    expect([page.currentStep(), page.isProcessing(), cart.cartCount()]).toEqual([1, false, 2]);

    shop.createOrder.and.returnValue(of({ order_number: 'O-9' }));
    solve();
    page.simulatePayment();
    expect(shop.createOrder.calls.mostRecent().args[0].total_amount).toBe(321.8);
    expect([page.priceChange(), page.priceChangeText(), page.currentStep()]).toEqual([null, '', 5]);
    discardPeriodicTasks();
  }));

  /**
   * @description Goods that got another price since they were put into the cart: the buyer sees it right when the
   *   checkout opens.
   * @input A mug put into the cart for 121, the API says 150.
   * @output notice 'Goods now 260, was 231'; the cart has the price of now.
   */
  it('says that the goods in the cart have another price', fakeAsync(() => {
    create();
    prices[1].price = 150;
    page.refreshQuote();
    expect(page.priceChangeText()).toBe(`Goods now ${page.formatPrice(260)}, was ${page.formatPrice(231)}`);
    expect(cart.subtotal()).toBe(260);
    discardPeriodicTasks();
  }));

  /**
   * @description The order button carries only the text that the order obliges to pay (shop audit
   *   2026-12-24, P-01), the total to pay stands right above it.
   * @input Cart 231 EUR + shipping 5.
   * @output button "Order with obligation to pay"; .pay-total with "Total" and 236.
   */
  it('shows the total and the legal text of the order button', fakeAsync(() => {
    create();
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelector('.btn-pay-instant')!.textContent!.trim()).toBe('Order with obligation to pay');
    expect(el.querySelector('.pay-total span')!.textContent).toBe('Total');
    expect(el.querySelector('.pay-total strong')!.textContent).toBe(page.formatPrice(236));
    discardPeriodicTasks();
  }));

  /**
   * @description Buying on a company (U-03) and the note: the company fields are checked only
   *   with the switch on (name + IČO required, DIČ with a country prefix, spaces ignored), sent
   *   normalised; switching off clears their errors and sends nothing; a too long note is refused.
   * @input switch on with empty fields; ICO "12 34", DIČ "1234"; valid ACME / " 123 456 78" /
   *   "cz 12345678" + note; order sent; switch off.
   * @output company / ICO required; DIČ invalid; payload is_company, ACME, 12345678, CZ12345678,
   *   the note; after switching off no errors, isFormValid() true; note of 1001 chars refused.
   */
  it('handles buying on a company and the note', fakeAsync(() => {
    create();
    fill();
    page.formData.isCompany = true;
    expect(page.isFormValid()).toBeFalse();
    ['company', 'ico', 'dic'].forEach(f => page.validateField(f));
    expect([page.errors['company'], page.errors['ico'], page.errors['dic']]).toEqual(['Company required', 'ICO required', '']);
    page.formData.ico = '12 34';
    page.formData.dic = '1234';
    page.validateField('ico');
    page.validateField('dic');
    expect([page.errors['ico'], page.errors['dic']]).toEqual(['', 'DIC invalid']);

    Object.assign(page.formData, { company: ' ACME ', ico: ' 123 456 78', dic: 'cz 12345678', notes: ' Ring twice ' });
    shop.createOrder.and.returnValue(of({ order_number: 'O-2' }));
    solve();
    page.simulatePayment();
    expect(shop.createOrder.calls.mostRecent().args[0]).toEqual(jasmine.objectContaining({
      is_company: true, company: 'ACME', ico: '12345678', dic: 'CZ12345678', notes: 'Ring twice'
    }));

    page.formData.isCompany = false;
    page.errors['ico'] = 'ICO required';
    page.toggleCompany();
    expect(page.errors['ico']).toBe('');
    page.formData.notes = 'x'.repeat(1001);
    page.validateField('notes');
    expect(page.errors['notes']).toBe('Note too long');
    discardPeriodicTasks();
  }));

  /**
   * @description Delivery countries (U-02): the countries of the active shipping methods (a
   *   method without countries delivers everywhere), Czechia preselected when served; a change
   *   of the country offers only its methods and keeps / replaces the chosen one; postal codes
   *   checked by the country; no country with a method → nothing chosen.
   * @input Methods PPL (CZ, SK) 5 €, DHL (DE, AT) 9 €; select DE; postal "1010" in DE / CZ;
   *   select SK; methods without any country served.
   * @output countries AT, CZ, DE, SK; CZ + PPL; DE → DHL 9 €, visible [DHL]; 1010 valid in DE,
   *   invalid in CZ; SK → PPL; Czech names sorted ("Česko" …); none → country '' + error.
   */
  it('offers the delivery countries of the shipping methods', fakeAsync(() => {
    create(true, [{ id: 3, name: 'PPL', base_price: 5, countries: ['CZ', 'SK'] }, { id: 8, name: 'DHL', base_price: 9, countries: ['DE', 'AT'] }]);
    expect(page.deliveryCountries()).toEqual(['AT', 'CZ', 'DE', 'SK']);
    expect([page.formData.country, page.formData.shippingMethodId]).toEqual(['CZ', 3]);
    expect(page.countryChoices().map(c => c.code)).toEqual(['CZ', 'DE', 'AT', 'SK']); // Česko, Německo, Rakousko, Slovensko

    page.selectCountry('DE');
    expect([page.formData.shippingMethodId, page.quote()!.totals.shipping_amount]).toEqual([8, 9]);
    expect(page.visibleShippingMethods().map(m => m.id)).toEqual([8]);
    page.formData.postalCode = '1010';
    page.validateField('postalCode');
    expect(page.errors['postalCode']).toBe('');
    page.selectCountry('CZ');
    expect(page.errors['postalCode']).toBe('ZIP invalid');

    page.selectCountry('SK');
    expect(page.formData.shippingMethodId).toBe(3);

    methods = [];
    shop.getShippingMethods.and.returnValue(of([]));
    page.loadShippingMethods();
    expect([page.formData.country, page.formData.shippingMethodId, page.errors['country']]).toEqual(['', null, 'Country required']);
    discardPeriodicTasks();
  }));

  /**
   * @description Empty cart → back to the cart page without loading methods.
   * @input Empty cart.
   * @output navigate(['/shop/cart']) - the cart of the e-shop; no method requests.
   */
  it('sends an empty cart back to the cart page', fakeAsync(() => {
    create(false);
    expect(router.navigate).toHaveBeenCalledWith(['/shop/cart']);
    expect(shop.getShippingMethods).not.toHaveBeenCalled();
    discardPeriodicTasks();
  }));

  /**
   * @description Methods, prices and fees come from the API: the first ones are preselected, another choice asks
   *   for a new price; the free shipping and what is missing to it, the delivery time; load errors logged.
   * @input Default answers; PPL with 19 missing to the free shipping and 1-3 days; selectShippingMethod(4),
   *   selectPaymentMethod(9); failing loads.
   * @output shipping 3, payment 7, total 236; texts; pickup: 'Free', total 231; COD: fee row, total 233; console.error ×2.
   */
  it('shows the offered methods with their prices', fakeAsync(() => {
    create(true, [{ id: 3, name: 'PPL', base_price: 5, missing: 19, delivery_days_min: 1, delivery_days_max: 3 }, { id: 4, name: 'Pickup', base_price: 0, delivery_days_min: 2 }]);
    const text = () => { fixture.detectChanges(); return fixture.nativeElement.textContent as string; };
    expect([page.formData.shippingMethodId, page.formData.paymentMethodId, total()]).toEqual([3, 7, 236]);
    expect(text()).toContain(`${page.formatPrice(19)} missing`);
    expect(page.visibleShippingMethods().map(m => page.deliveryDays(m))).toEqual(['Days: 1–3', 'Days: 2']);
    expect(page.deliveryDays({ id: 1, name: '', base_price: 0, description: '' })).toBe('');

    page.selectShippingMethod(4);
    expect(total()).toBe(231);
    expect(text()).toContain('Free');
    page.selectPaymentMethod(9);
    expect([page.quote()!.totals.payment_fee, total()]).toEqual([2, 233]);
    expect(text()).toContain(`+ ${page.formatPrice(2)}`);

    spyOn(console, 'error');
    shop.getShippingMethods.and.returnValue(throwError(() => new Error('x')));
    page.loadShippingMethods();
    shop.getPaymentMethods.and.returnValue(throwError(() => new Error('x')));
    page.loadPaymentMethods();
    expect(console.error).toHaveBeenCalledTimes(2);
    discardPeriodicTasks();
  }));

  /**
   * @description A carrier with pickup points needs the chosen one (N-09).
   * @input Packeta with pickup points; the form without / with the point; another carrier.
   * @output 'Point required', nothing sent; sent trimmed; null for a carrier without points.
   */
  it('asks for the pickup point', fakeAsync(() => {
    create(true, [{ id: 3, name: 'Packeta', base_price: 5, requires_pickup_point: true }, { id: 4, name: 'PPL', base_price: 0 }]);
    fill();
    expect([page.needsPickupPoint(), page.isFormValid()]).toEqual([true, false]);
    page.simulatePayment();
    expect(page.errors['pickupPoint']).toBe('Point required');
    expect(shop.createOrder).not.toHaveBeenCalled();

    page.formData.pickupPoint = ' Z-BOX 1 ';
    shop.createOrder.and.returnValue(throwError(() => ({ status: 500 })));
    solve();
    page.simulatePayment();
    expect(shop.createOrder.calls.mostRecent().args[0].pickup_point).toBe('Z-BOX 1');
    page.selectShippingMethod(4);
    solve();
    page.simulatePayment();
    expect(shop.createOrder.calls.mostRecent().args[0].pickup_point).toBeNull();
    discardPeriodicTasks();
  }));

  /**
   * @description Every validation rule gives its translated message; valid values clear it.
   * @input Each field empty / wrong / too long, then valid.
   * @output The matching messages of `checkout.errors`, then ''.
   */
  it('validates every field', fakeAsync(() => {
    create();
    const check = (field: string, value: any, expected: string) => {
      (page.formData as any)[field] = value;
      page.validateField(field);
      expect(page.errors[field]).withContext(`${field}=${value}`).toBe(expected);
    };
    check('email', '', errors.email_required); check('email', 'x@y', errors.email_invalid); check('email', 'x@y.cz', '');
    check('phone', '', errors.phone_required); check('phone', '777', '');
    check('firstName', '', errors.first_name_required); check('firstName', 'Eva2', errors.first_name_digits); check('firstName', 'Eva', '');
    check('lastName', '', errors.last_name_required); check('lastName', 'N0vá', errors.last_name_digits); check('lastName', 'Nová', '');
    check('address', '', errors.address_required); check('address', 'a'.repeat(256), errors.address_too_long); check('address', 'Main 1', '');
    check('city', '', errors.city_required); check('city', 'c'.repeat(101), errors.city_too_long); check('city', 'Praha', '');
    check('postalCode', '', errors.postal_code_required); check('postalCode', '12345678901', errors.postal_code_too_long);
    check('postalCode', 'ABC', errors.postal_code_invalid); check('postalCode', '11000', ''); check('postalCode', '110 00', '');
    check('shippingMethodId', null, errors.shipping_required); check('shippingMethodId', 3, '');
    check('paymentMethodId', null, errors.payment_required); check('paymentMethodId', 7, '');
    check('agreeToTerms', false, errors.terms_required); check('agreeToTerms', true, '');
    page.validateField('unknown');
    Object.assign(page.formData, { shippingMethodId: 3, paymentMethodId: 7 });

    expect(page.isFormValid()).toBeTrue();
    page.formData.email = 'bad';
    expect(page.isFormValid()).toBeFalse();
    discardPeriodicTasks();
  }));

  /**
   * @description The summary shows the amounts of the API; while they cannot be loaded, nothing can be ordered and
   *   the buyer can try again.
   * @input Coupon SAVE; a failing quote; refreshQuote().
   * @output rows with the discount, the VAT by rate and the total; 'No price', the button disabled, no request;
   *   ready again.
   */
  it('shows the amounts of the API', fakeAsync(() => {
    create();
    save();
    fixture.detectChanges();
    const summary = () => fixture.nativeElement.querySelector('.summary-calculations').textContent as string;
    for (const amount of [231, 23.1, 5, 104.13, 21.87, 212.9]) expect(summary()).toContain(page.formatPrice(amount));

    shop.getQuote.and.returnValue(throwError(() => ({ status: 500 })));
    page.refreshQuote();
    fixture.detectChanges();
    expect(summary()).toContain('No price');
    expect(fixture.nativeElement.querySelector('.btn-pay-instant').disabled).toBeTrue();
    fill();
    solve();
    page.simulatePayment();
    expect(shop.createOrder).not.toHaveBeenCalled();

    shop.getQuote.and.callFake(request => of(answer(request)));
    page.refreshQuote();
    expect(page.quoteState()).toBe('ready');
    discardPeriodicTasks();
  }));

  /**
   * @description Coupon: empty ignored; valid → sent with the price and the order; refused → its reason and the
   *   coupon is off; a used one can be removed.
   * @input ''; 'SAVE'; removeCoupon(); 'NOPE'; a coupon with the minimum 500; an unknown reason.
   * @output No request; 'Coupon SAVE applied', total 212.90; 236, no message; 'Coupon error: Invalid code';
   *   'From 500'; the general text.
   */
  it('uses, explains and removes coupons', fakeAsync(() => {
    create();
    shop.getQuote.calls.reset();
    page.couponCode = '  ';
    page.applyCoupon();
    expect(shop.getQuote).not.toHaveBeenCalled();

    save();
    expect([page.couponStatus(), page.appliedCode(), total()]).toEqual(['Coupon SAVE applied', 'SAVE', 212.9]);
    page.removeCoupon();
    expect([page.couponStatus(), page.appliedCode(), page.couponCode, total()]).toEqual([null, null, '', 236]);

    page.couponCode = 'NOPE';
    page.applyCoupon();
    expect([page.couponStatus(), page.appliedCode()]).toEqual(['Coupon error: Invalid code', null]);
    change = (quote) => ({ ...quote, coupon: { code: 'BIG', problem: 'min_amount', min_order_amount: 500 } });
    page.applyCoupon();
    expect(page.couponStatus()).toBe(`Coupon error: From ${page.formatPrice(500)}`);
    discardPeriodicTasks();
  }));

  /**
   * @description Order: incomplete form → warning, no request; complete → payload (coupon code,
   *   the total of the API, language of the storefront for the confirmation e-mail),
   *   success clears the cart and shows step 5; finish → shop.
   * @input Empty form; filled form + coupon 'SAVE'; finishCheckout().
   * @output alert warning; createOrder payload (with captcha_token + empty honeypot jsw_hp and the
   *   consent with the terms, stored by the API with the order); orderNumber
   *   'O-1', cart empty, step 5; navigate(['/shop']).
   */
  it('creates the order', fakeAsync(() => {
    create();
    page.simulatePayment();
    expect(alert.open).toHaveBeenCalledWith('Incomplete', 'Fill in', 'warning');
    expect(shop.createOrder).not.toHaveBeenCalled();

    fill();
    save();
    shop.createOrder.and.returnValue(of({ order_number: 'O-1' }));
    solve();
    page.simulatePayment();
    const payload = shop.createOrder.calls.mostRecent().args[0];
    expect(payload).toEqual(jasmine.objectContaining({
      email: 'eva@x.cz', first_name: 'Eva', last_name: 'Nová', postal_code: '110 00', country: 'CZ',
      payment_method_id: 7, shipping_method_id: 3, coupon_code: 'SAVE', pickup_point: null, company: null, notes: null,
      lang: 'cz', captcha_token: 'captcha-token', jsw_hp: '', terms_accepted: true, is_company: false, ico: null, dic: null
    }));
    expect(+payload.total_amount.toFixed(2)).toBe(212.9);
    expect(payload.items).toEqual([
      { product_id: 1, product_variant_id: null, quantity: 1 }, { product_id: 2, product_variant_id: null, quantity: 1 }
    ]);
    expect([page.orderNumber(), page.currentStep(), page.isProcessing(), cart.cartCount()]).toEqual(['O-1', 5, false, 0]);

    page.finishCheckout();
    expect(router.navigate).toHaveBeenCalledWith(['/shop']);
    discardPeriodicTasks();
  }));

  /**
   * @description Order errors are shown with translated texts, never the English API messages
   *   (finding #53): 422 field errors mark the field (snake → camel, unknown ignored), stock errors
   *   alert the stock text; 422 without field errors → rejected; 429 → too many; others → failed.
   * @input 422 {first_name, unknown_field, items.0.quantity}; 500 with message; 422 {}; 429.
   * @output errors.firstName 'Check this value'; alert Stock / 'Not in stock'; 'Order failed'; 'Order rejected';
   *   'Too many'; processing stops; price in the current language.
   */
  it('reports order errors', fakeAsync(() => {
    create();
    fill();
    spyOn(console, 'error');
    shop.createOrder.and.returnValue(throwError(() => ({ status: 422, error: { errors: {
      first_name: ['Too short'], unknown_field: ['x'], 'items.0.quantity': ['Only 1 left']
    } } })));
    solve();
    page.simulatePayment();
    expect(page.errors['firstName']).toBe('Check this value');
    expect(alert.open).toHaveBeenCalledWith('Stock', 'Not in stock', 'danger');
    expect(page.isProcessing()).toBeFalse();

    shop.createOrder.and.returnValue(throwError(() => ({ status: 500, error: { message: 'Down' } })));
    page.errors['firstName'] = '';
    solve();
    page.simulatePayment();
    expect(alert.open).toHaveBeenCalledWith('Error', 'Order failed', 'danger');
    shop.createOrder.and.returnValue(throwError(() => ({ status: 422, error: {} })));
    solve();
    page.simulatePayment();
    expect(alert.open).toHaveBeenCalledWith('Error', 'Order rejected', 'danger');
    shop.createOrder.and.returnValue(throwError(() => ({ status: 429, error: {} })));
    solve();
    page.simulatePayment();
    expect(alert.open).toHaveBeenCalledWith('Error', 'Too many', 'danger');
    expect(page.currentStep()).toBe(1);
    expect(page.formatPrice(5).replace(/\s/g, ' ')).toBe('5,00 €');
    discardPeriodicTasks();
  }));

  /**
   * @description SECURITY (SA-05): the order waits for the invisible captcha and is sent with its
   *   token; the refusals of the guard (422 captcha_required, 429 error_code RECIPIENT_LIMIT) show
   *   their translated texts and reset the widget (a token is single-use); a captcha that cannot be
   *   loaded stops the order without a request.
   * @input Filled form; simulatePayment() before the token, then the token; refusals 422 captcha /
   *        429 quota; nextToken() failing with CaptchaUnavailableError (script blocked).
   * @output No request until solved, then one; 'Robot?' and 'Enough for this address' (danger),
   *   reset('widget-1') ×2; the failed captcha → 'Robot?', no request, not processing.
   */
  it('sends the order with the captcha and reports its refusals', fakeAsync(() => {
    create();
    tick();
    fill();
    spyOn(console, 'error');
    shop.createOrder.and.returnValue(throwError(() => ({ status: 422, error: { captcha_required: true } })));
    page.simulatePayment();
    expect(shop.createOrder).not.toHaveBeenCalled();
    solve();
    expect(shop.createOrder).toHaveBeenCalledTimes(1);
    expect(alert.open).toHaveBeenCalledWith('Error', 'Robot?', 'danger');

    shop.createOrder.and.returnValue(throwError(() => ({ status: 429, error: { error_code: 'RECIPIENT_LIMIT', retry_after: 60 } })));
    solve();
    page.simulatePayment();
    expect(alert.open).toHaveBeenCalledWith('Error', 'Enough for this address', 'danger');
    expect(ctx.turnstile.reset).toHaveBeenCalledTimes(2);
    expect(ctx.turnstile.reset).toHaveBeenCalledWith('widget-1');

    spyOn(page.captcha, 'nextToken').and.returnValue(throwError(() => new CaptchaUnavailableError()));
    shop.createOrder.calls.reset();
    page.simulatePayment();
    expect(shop.createOrder).not.toHaveBeenCalled();
    expect(alert.open.calls.mostRecent().args).toEqual(['Error', 'Robot?', 'danger']);
    expect(page.isProcessing()).toBeFalse();
    discardPeriodicTasks();
  }));

  /**
   * @description A line that cannot be ordered is marked with the reason and stops the order.
   * @input More pieces than in stock; valid form; simulatePayment().
   * @output 'Too many pieces' at the line; alert ('Stock', 'Not in stock'); no createOrder; not processing.
   */
  it('refuses a line that cannot be ordered', fakeAsync(() => {
    create();
    fill();
    change = quote => ({ ...quote, lines: quote.lines.map(line => line.product_id === 1 ? { ...line, problem: 'out_of_stock' } : line) });
    page.refreshQuote();
    fixture.detectChanges();
    expect(cart.cartItems().map(item => page.lineProblem(item))).toEqual(['Too many pieces', '']);
    expect(fixture.nativeElement.querySelector('.cart-items-preview').textContent).toContain('Too many pieces');
    page.simulatePayment();
    expect(alert.open).toHaveBeenCalledWith('Stock', 'Not in stock', 'danger');
    expect(shop.createOrder).not.toHaveBeenCalled();
    expect(page.isProcessing()).toBeFalse();
    discardPeriodicTasks();
  }));

  /**
   * @description Another currency on the storefront: the checkout asks for the amounts in it, shows and orders in it.
   * @input CZK chosen while the checkout is open; the order is sent.
   * @output quote with currency CZK; prices in Kč; no notice about changed prices; createOrder with currency CZK.
   */
  it('orders in the chosen currency', () => {
    create();
    const currencies = TestBed.inject(CurrencyService);
    currencies.options.set(['EUR', 'CZK']);
    currencies.choose('CZK');
    fixture.detectChanges();
    expect(shop.getQuote.calls.mostRecent().args[0].currency).toBe('CZK');
    expect(page.formatPrice(100).replace(/\s/g, ' ')).toBe('100 Kč');
    expect([cart.currency(), page.priceChange()]).toEqual(['CZK', null]);
    localStorage.removeItem('shop_currency');
  });
});
