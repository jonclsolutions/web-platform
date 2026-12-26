/**
 * @file checkout.component.ts
 * @path src/app/apps/shop/public/checkout/checkout.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manages the multi-step checkout process including form validation, coupon application, and final order submission.
 * @dependencies
 * - CartService: Provides reactive access to cart items and clearing operations.
 * - ShopPublicService: shipping / payment methods, the price of the cart (quote) and the order.
 * - AlertDialogService: Provides user feedback for submission or validation errors.
 * - CaptchaComponent: invisible bot protection of the order (Turnstile + honeypot) - the API guards
 *   the checkout like every public form (PublicFormGuard).
 */

import { Component, OnInit, ViewChild, computed, effect, inject, signal, untracked, ElementRef } from '@angular/core';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { Subject, catchError, of, switchMap } from 'rxjs';
import { FormsModule } from '@angular/forms';
import { Router, RouterLink } from '@angular/router';
import { CheckoutReminderComponent, REMINDER_STORAGE_KEY } from './checkout-reminder/checkout-reminder.component';
import { CartItem, CartService } from '../components/services/cart.service';
import { CurrencyService } from '../components/services/currency.service';
import { LegalGuaranteeComponent } from '../components/legal-guarantee/legal-guarantee.component';
import { ShopPublicService } from '../components/services/public-data.service';
import { CartQuote, QuoteRequest, PickupStore } from '../components/interfaces/cart-quote.interface';
import { ShippingMethod } from '../components/interfaces/shipping-method.interface';
import { PaymentMethod } from '../components/interfaces/payment-method.interface';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { newUuid } from '../../../../shared/utils/uuid';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { CaptchaComponent } from '../../../../shared/components/captcha/captcha.component';
import { publicFormErrorKey } from '../../../../shared/utils/public-form-errors';
import { roundCents } from '../../shared/order-totals';
import { isIco } from '../../shared/company-ids';
import { isValidPhone } from '../../shared/phone';
import { DELIVERY_COUNTRIES, countryOptions, isValidPostalCode } from '../../shared/delivery-countries';

/** Unfinished form of the checkout in the storage of the tab. */
const FORM_STORAGE_KEY = 'shop_checkout_form';
/** What is kept there: what the buyer typed; the methods are chosen by the price, the consent is given with every order. */
const KEPT_FIELDS = ['email', 'phone', 'firstName', 'lastName', 'address', 'city', 'postalCode', 'country', 'billingDiffers', 'billingAddress', 'billingCity', 'billingPostalCode', 'billingCountry', 'isCompany', 'company', 'ico', 'dic', 'pickupPoint', 'notes'] as const;

/**
 * @description Component for handling the e-shop checkout flow.
 * @usage Orchestrates form entry, data validation, pricing summaries, and final API order creation.
 * @note Every amount comes from the API (quote), calculated by the same code as the order - the page counts nothing.
 */
@Component({
  selector: 'app-checkout',
  standalone: true,
  imports: [FormsModule, RouterLink, CaptchaComponent, LegalGuaranteeComponent, CheckoutReminderComponent],
  templateUrl: './checkout.component.html',
  styleUrls: ['../shared-styles/theme.css', './checkout.component.css']
})
export class CheckoutComponent extends BasePublicComponent implements OnInit {
  protected readonly translationKey = 'checkout';
  /** Invisible bot protection (Turnstile + honeypot) - supplies the token of the order. */
  @ViewChild(CaptchaComponent) captcha!: CaptchaComponent;

  currentStep = signal(1); // 1 = Form entry, 5 = Success
  /** The last order sent to the shop and its key (purchaseKey()). */
  private purchase: { content: string; key: string } | null = null;
  isProcessing = signal(false);
  orderNumber = signal<string | null>(null);

  couponCode = '';
  /** Code sent with the quote and the order (null = none). */
  appliedCode = signal<string | null>(null);
  /** Message under the coupon field. */
  couponStatus = signal<string | null>(null);

  /** Price of the cart from the API - every amount on the page (null = not loaded yet). */
  quote = signal<CartQuote | null>(null);
  /** loading = a newer price is on its way (the shown one may be old), error = it could not be loaded. */
  quoteState = signal<'loading' | 'ready' | 'error'>('loading');
  private readonly quoteRequests = new Subject<void>();
  private readonly currencies = inject(CurrencyService);
  /** The e-shop has discount coupons. */
  readonly coupons = this.currencies.coupons;
  /** The invoice comes by e-mail - the buyer has to know (and agree by ordering) that it is electronic. */
  readonly invoicesByEmail = this.currencies.invoicesByEmail;
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);

  shippingMethods = signal<ShippingMethod[]>([]);
  /** Countries some active shipping method delivers to (a method without countries: everywhere). */
  deliveryCountries = computed(() => {
    const codes = new Set<string>();
    for (const method of this.shippingMethods()) {
      (method.countries?.length ? method.countries : DELIVERY_COUNTRIES).forEach(code => codes.add(code));
    }
    return DELIVERY_COUNTRIES.filter(code => codes.has(code));
  });
  /** Offered shipping methods (country of the delivery) with their prices for this cart. */
  visibleShippingMethods = computed(() => (this.quote()?.shipping_methods ?? []).flatMap(offer => {
    const method = this.shippingMethods().find(m => m.id === offer.id);
    return method ? [{ ...method, price: offer.price, missing: offer.missing_to_free }] : [];
  }));
  paymentMethods = signal<PaymentMethod[]>([]);
  /** Payment methods that go with the chosen shipping, with their fees. */
  visiblePaymentMethods = computed(() => (this.quote()?.payment_methods ?? []).flatMap(offer => {
    const method = this.paymentMethods().find(m => m.id === offer.id);
    return method ? [{ ...method, fee: offer.fee }] : [];
  }));

  formData = {
    email: '',
    firstName: '',
    lastName: '',
    phone: '',
    /** Buying on a company: the company name, IČO (both required then) and DIČ (U-03). */
    isCompany: false,
    company: '',
    ico: '',
    dic: '',
    address: '',
    city: '',
    postalCode: '',
    country: 'CZ',
    /** The document has another address than the delivery one. */
    billingDiffers: false,
    billingAddress: '',
    billingCity: '',
    billingPostalCode: '',
    billingCountry: '',
    shippingMethodId: null as number | null,
    paymentMethodId: null as number | null,
    /** Pickup point of the carrier (only for a method that needs one). */
    pickupPoint: '',
    /** Store of the shop the goods are picked up in. */
    pickupStoreId: null as number | null,
    notes: '',
    agreeToTerms: false
  };

  errors: { [key: string]: string } = {
    email: '',
    phone: '',
    firstName: '',
    lastName: '',
    address: '',
    city: '',
    postalCode: '',
    country: '',
    billingAddress: '',
    billingCity: '',
    billingPostalCode: '',
    billingCountry: '',
    shippingMethodId: '',
    paymentMethodId: '',
    pickupPoint: '',
    pickupStore: '',
    company: '',
    ico: '',
    dic: '',
    notes: '',
    agreeToTerms: ''
  };

  /** Price that changed - of the goods since they were put into the cart, or the total since it was shown; the text stands above the order button. */
  priceChange = signal<{ from: number; to: number; goods?: boolean } | null>(null);

  /** Language of the page - the texts of the goods follow it. */
  private readonly language = toSignal(this.currentLanguage$);

  constructor(
    public cartService: CartService,
    private shopPublicService: ShopPublicService,
    private router: Router,
    private alertDialogService: AlertDialogService
  ) {
    super();
    this.quoteRequests.pipe(
      switchMap(() => this.shopPublicService.getQuote(this.quoteRequest()).pipe(catchError(() => of(null)))),
      takeUntilDestroyed()
    ).subscribe(quote => this.takeQuote(quote));
    // Another currency: other prices, methods and fees.
    let first = true;
    effect(() => {
      this.currencies.chosen();
      if (!first && this.currentStep() !== 5) untracked(() => this.refreshQuote());
      first = false;
    });
    // Another language: the names of the methods (the cart renames its goods itself).
    let shown = this.language();
    effect(() => {
      const language = this.language();
      if (language !== shown) untracked(() => { this.loadShippingMethods(); this.loadPaymentMethods(); });
      shown = language;
    });
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.restoreForm();
    if (this.cartService.cartCount() === 0) {
      this.router.navigate(['/shop/cart']);
      return;
    }
    this.loadShippingMethods();
    this.loadPaymentMethods();
  }

  /** @description The unfinished form from before a reload (this tab only, gone with it or with the order). */
  private restoreForm(): void {
    try {
      const stored = JSON.parse(sessionStorage.getItem(FORM_STORAGE_KEY) ?? 'null');
      for (const field of KEPT_FIELDS) {
        if (stored && typeof stored[field] === typeof this.formData[field]) Object.assign(this.formData, { [field]: stored[field] });
      }
    } catch { /* a blocked storage or other content: an empty form */ }
  }

  /** @description Keeps the unfinished form for a reload - never the consent. */
  keepForm(): void {
    try {
      sessionStorage.setItem(FORM_STORAGE_KEY, JSON.stringify(Object.fromEntries(KEPT_FIELDS.map(field => [field, this.formData[field]]))));
    } catch { /* a blocked storage: a reload starts with an empty form */ }
  }

  /** @description The order was placed: its data do not stay in the browser. */
  private forgetForm(): void {
    try {
      sessionStorage.removeItem(FORM_STORAGE_KEY);
      sessionStorage.removeItem(REMINDER_STORAGE_KEY); // the next purchase needs a new consent
    } catch { /* nothing is stored there */ }
  }

  /** @description Asks the API for the price of the cart; only the newest answer counts. */
  refreshQuote(): void {
    this.quoteState.set('loading');
    this.quoteRequests.next();
  }

  /** @description The cart and the choices of the buyer to be priced. */
  private quoteRequest(): QuoteRequest {
    return {
      items: this.cartService.cartItems().map(item => ({
        product_id: Number(item.product_id), product_variant_id: item.product_variant_id ? Number(item.product_variant_id) : null, quantity: Number(item.quantity)
      })),
      country: this.formData.country || null,
      shipping_method_id: this.formData.shippingMethodId,
      payment_method_id: this.formData.paymentMethodId,
      coupon_code: this.appliedCode(),
      currency: this.currencies.chosen()
    };
  }

  /**
   * @description Takes over a price from the API: the offered methods it is for, the prices of now into the
   *   cart (a difference from the prices the buyer saw there is said) and the coupon.
   * @param quote The answer, null = it could not be loaded.
   */
  private takeQuote(quote: CartQuote | null): void {
    if (!quote) {
      this.quoteState.set('error');
      return;
    }
    const before = roundCents(this.cartService.subtotal());
    const sameCurrency = this.cartService.currency() === quote.currency;
    this.cartService.applyPrices(quote.lines, quote.currency);
    const now = roundCents(this.cartService.subtotal());
    if (sameCurrency && before !== now && !this.priceChange()) this.priceChange.set({ from: before, to: now, goods: true });

    this.formData.shippingMethodId = quote.shipping_method_id;
    this.formData.paymentMethodId = quote.payment_method_id;
    this.quote.set(quote);
    this.quoteState.set('ready');
    if (quote.coupon) this.takeCoupon(quote.coupon);
    if (this.formData.shippingMethodId) this.errors['shippingMethodId'] = '';
    if (this.formData.paymentMethodId) this.errors['paymentMethodId'] = '';
    // The only store is chosen, one that is not offered any more is forgotten.
    const stores = this.stores();
    if (stores.length === 1) this.formData.pickupStoreId = stores[0].id;
    else if (!stores.some(store => store.id === this.formData.pickupStoreId)) this.formData.pickupStoreId = null;
    if (!stores.length || this.formData.pickupStoreId) this.errors['pickupStore'] = '';
    if (!this.needsPickupPoint()) this.errors['pickupPoint'] = '';
    if (!this.needsAddress()) this.errors['address'] = this.errors['city'] = this.errors['postalCode'] = '';
    if (!this.hasBilling()) this.clearBillingErrors();
  }

  /**
   * @description Message of the coupon; a coupon that does not apply is taken off the order.
   * @param coupon Coupon of the quote.
   */
  private takeCoupon(coupon: NonNullable<CartQuote['coupon']>): void {
    if (!coupon.problem) {
      this.couponStatus.set((this.t?.coupon_applied ?? '').replace('{code}', coupon.code));
      return;
    }
    const reason = (this.t?.coupon_problems?.[coupon.problem] ?? this.t?.coupon_invalid ?? '').replace('{amount}', this.formatPrice(coupon.min_order_amount ?? 0));
    this.couponStatus.set((this.t?.coupon_error ?? '').replace('{message}', reason));
    this.appliedCode.set(null);
  }

  /** @description Whether the chosen shipping method needs a pickup point of the carrier. */
  needsPickupPoint(): boolean {
    return !!this.shippingMethods().find(m => m.id === this.formData.shippingMethodId)?.requires_pickup_point;
  }

  /** @description Stores to choose from: only for goods picked up in the shop. */
  stores(): PickupStore[] {
    return this.needsDelivery() ? [] : this.quote()?.pickup_stores ?? [];
  }

  /** @description The buyer chose a store. */
  selectStore(id: number): void {
    this.formData.pickupStoreId = id;
    this.errors['pickupStore'] = '';
  }

  /** @description Whether the goods are delivered (not picked up in the shop). */
  needsDelivery(): boolean {
    return this.shippingMethods().find(m => m.id === this.formData.shippingMethodId)?.shipping_type !== 'store';
  }

  /** @description Whether the order needs an address: goods picked up in the shop do not, only a company gives it for its document. */
  needsAddress(): boolean {
    return this.formData.isCompany || this.needsDelivery();
  }

  /** @description Whether the buyer gives another address for the document (goods picked up in the shop have only that one). */
  hasBilling(): boolean {
    return this.formData.billingDiffers && this.needsDelivery();
  }

  /** @description Turns the other address of the document on and off; it starts in the country of the delivery. */
  toggleBilling(): void {
    this.formData.billingCountry ||= this.formData.country;
    if (!this.hasBilling()) this.clearBillingErrors();
    if (this.errors['ico']) this.validateField('ico');
  }

  /**
   * @description Another country of the document: the shape of its postal code and of the IČO is checked again.
   * @param code ISO code of the country.
   */
  selectBillingCountry(code: string): void {
    this.formData.billingCountry = code;
    if (this.formData.billingPostalCode) this.validateField('billingPostalCode');
    if (this.errors['ico']) this.validateField('ico');
    this.keepForm();
  }

  /** @description Countries of the document as options: the EU, wherever the shop delivers. */
  billingCountryChoices(): { code: string; name: string }[] {
    return countryOptions(DELIVERY_COUNTRIES, this.localizationService.getCurrentLanguage());
  }

  private clearBillingErrors(): void {
    this.errors['billingAddress'] = this.errors['billingCity'] = this.errors['billingPostalCode'] = this.errors['billingCountry'] = '';
  }

  /** @description Line of the quote of an item of the cart. */
  private lineOf(item: CartItem) {
    return this.quote()?.lines.find(l => l.product_id === Number(item.product_id) && Number(l.product_variant_id ?? 0) === Number(item.product_variant_id ?? 0));
  }

  /** @description Whether nothing of the item can be ordered - it is in no sum, so it shows no price. */
  isGone(item: CartItem): boolean {
    const line = this.lineOf(item);
    return !!line?.problem && line.total === 0;
  }

  /** @description Why a line of the cart cannot be ordered ('' = it can). */
  lineProblem(item: CartItem): string {
    const line = this.lineOf(item);
    if (line?.problem === 'out_of_stock' && !line.available) return this.t?.line_problems?.sold_out ?? '';
    return line?.problem ? (this.t?.line_problems?.[line.problem] ?? line.problem).replace('{count}', String(line.available)) : '';
  }

  /** @description Whether every line of the cart can be ordered. */
  canOrder(): boolean {
    return !this.quote()?.lines.some(line => line.problem);
  }

  /**
   * @description Delivery time of a shipping method ("1–3"), '' when it is not filled in.
   * @param method Shipping method.
   */
  deliveryDays(method: ShippingMethod): string {
    const { delivery_days_min: min, delivery_days_max: max } = method;
    const days = [min, max].filter((day): day is number => typeof day === 'number');
    if (!days.length) return '';
    return (this.t?.delivery_days ?? '').replace('{days}', [...new Set(days)].join('–'));
  }

  /**
   * @description Fetches available shipping options and selects the default.
   */
  loadShippingMethods(): void {
    this.shopPublicService.getShippingMethods().subscribe({
      next: (response) => {
        this.shippingMethods.set(response ?? []);
        // Czechia when a method delivers there, else the first country with a method.
        const countries = this.deliveryCountries();
        this.selectCountry(countries.includes(this.formData.country) ? this.formData.country : countries[0] ?? '');
      },
      error: (e) => console.error('Error loading shipping methods:', e)
    });
  }

  /**
   * @description Fetches the names and icons of the payment methods (which of them are offered says the quote).
   */
  loadPaymentMethods(): void {
    this.shopPublicService.getPaymentMethods().subscribe({
      next: (response) => {
        this.paymentMethods.set(response ?? []);
      },
      error: (e) => console.error('Error loading payment methods:', e)
    });
  }

  /**
   * @description Changes the delivery country and asks for the offered methods and prices (the chosen
   *   shipping method stays when it delivers there, otherwise the API takes the first one that does);
   *   the postal code is checked again for the shape of the country.
   * @param code ISO code of the country ('' = none available).
   */
  selectCountry(code: string): void {
    this.formData.country = code;
    this.refreshQuote();
    if (this.formData.postalCode) this.validateField('postalCode');
    if (this.errors['phone']) this.validateField('phone');
    if (this.errors['ico']) this.validateField('ico');
    this.keepForm();
    this.validateField('country');
  }

  /** @description Delivery countries as options sorted by their name in the language of the page. */
  countryChoices(): { code: string; name: string }[] {
    return countryOptions(this.deliveryCountries(), this.localizationService.getCurrentLanguage());
  }

  /**
   * @description Chooses a shipping method - its price, the payments that go with it and the total follow.
   * @param id The method identifier.
   */
  selectShippingMethod(id: number): void {
    this.formData.shippingMethodId = id;
    this.validateField('shippingMethodId');
    this.refreshQuote();
  }

  /**
   * @description Chooses a payment method (it may have a fee).
   * @param id The method identifier.
   */
  selectPaymentMethod(id: number): void {
    this.formData.paymentMethodId = id;
    this.validateField('paymentMethodId');
    this.refreshQuote();
  }

  /**
   * @description Validates individual form fields for correct formatting and mandatory presence.
   * @param field The field key to validate.
   */
  validateField(field: string): void {
    switch (field) {
      case 'email':
        if (!this.formData.email) {
          this.errors['email'] = this.t?.errors?.email_required;
        } else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(this.formData.email)) {
          this.errors['email'] = this.t?.errors?.email_invalid;
        } else {
          this.errors['email'] = '';
        }
        break;

      case 'phone':
        if (!this.formData.phone) {
          this.errors['phone'] = this.t?.errors?.phone_required;
        } else if (!isValidPhone(this.formData.phone, this.formData.country)) {
          this.errors['phone'] = this.t?.errors?.phone_invalid;
        } else {
          this.errors['phone'] = '';
        }
        break;

      case 'firstName':
        if (!this.formData.firstName) {
          this.errors['firstName'] = this.t?.errors?.first_name_required;
        } else if (/\d/.test(this.formData.firstName)) {
          this.errors['firstName'] = this.t?.errors?.first_name_digits;
        } else {
          this.errors['firstName'] = '';
        }
        break;

      case 'lastName':
        if (!this.formData.lastName) {
          this.errors['lastName'] = this.t?.errors?.last_name_required;
        } else if (/\d/.test(this.formData.lastName)) {
          this.errors['lastName'] = this.t?.errors?.last_name_digits;
        } else {
          this.errors['lastName'] = '';
        }
        break;

      case 'address':
      case 'billingAddress':
        this.errors[field] = !(field === 'address' ? this.needsAddress() : this.hasBilling()) ? ''
          : !this.formData[field].trim() ? this.t?.errors?.address_required
          : this.formData[field].length > 255 ? this.t?.errors?.address_too_long : '';
        break;

      case 'city':
      case 'billingCity':
        this.errors[field] = !(field === 'city' ? this.needsAddress() : this.hasBilling()) ? ''
          : !this.formData[field].trim() ? this.t?.errors?.city_required
          : this.formData[field].length > 100 ? this.t?.errors?.city_too_long : '';
        break;

      case 'postalCode':
      case 'billingPostalCode': {
        const delivery = field === 'postalCode';
        const code = this.formData[field].trim();
        this.errors[field] = !(delivery ? this.needsAddress() : this.hasBilling()) ? ''
          : !code ? this.t?.errors?.postal_code_required
          : code.length > 10 ? this.t?.errors?.postal_code_too_long
          : !isValidPostalCode(code, delivery ? this.formData.country : this.formData.billingCountry) ? this.t?.errors?.postal_code_invalid : '';
        break;
      }

      case 'country':
        this.errors['country'] = !this.formData.country ? this.t?.errors?.country_required : '';
        break;

      case 'shippingMethodId':
        this.errors['shippingMethodId'] = !this.formData.shippingMethodId ? this.t?.errors?.shipping_required : '';
        break;

      case 'paymentMethodId':
        this.errors['paymentMethodId'] = !this.formData.paymentMethodId ? this.t?.errors?.payment_required : '';
        break;

      case 'pickupPoint':
        this.errors['pickupPoint'] = this.needsPickupPoint() && !this.formData.pickupPoint.trim() ? this.t?.errors?.pickup_point_required : '';
        break;

      case 'pickupStore':
        this.errors['pickupStore'] = this.stores().length && !this.formData.pickupStoreId ? this.t?.errors?.store_required : '';
        break;

      case 'agreeToTerms':
        this.errors['agreeToTerms'] = !this.formData.agreeToTerms ? this.t?.errors?.terms_required : '';
        break;

      // Company data only when buying on a company; IČO / DIČ checked like the API (spaces ignored).
      case 'company':
        this.errors['company'] = this.formData.isCompany && !this.formData.company.trim() ? this.t?.errors?.company_required : '';
        break;

      case 'ico': {
        const ico = this.normalizedId(this.formData.ico);
        this.errors['ico'] = !this.formData.isCompany ? ''
          : !ico ? this.t?.errors?.ico_required
          : !(['CZ', 'SK'].includes(this.hasBilling() ? this.formData.billingCountry : this.formData.country) ? isIco(ico) : /^[A-Z0-9]{2,20}$/.test(ico)) ? this.t?.errors?.ico_invalid : '';
        break;
      }

      case 'dic': {
        const dic = this.normalizedId(this.formData.dic);
        this.errors['dic'] = this.formData.isCompany && dic && !/^[A-Z]{2}[A-Z0-9]{2,12}$/.test(dic) ? this.t?.errors?.dic_invalid : '';
        break;
      }

      case 'notes':
        this.errors['notes'] = this.formData.notes.length > 1000 ? this.t?.errors?.notes_too_long : '';
        break;
    }
  }

  /**
   * @description IČO / DIČ as the API stores them: without spaces, upper case (null when empty).
   * @param value Typed value.
   */
  private normalizedId(value: string): string | null {
    const id = value.replace(/\s+/g, '').toUpperCase();
    return id === '' ? null : id;
  }

  /**
   * @description Switches buying on a company; switching it off clears the errors of the
   *   company fields (their values stay typed, but are not sent).
   */
  toggleCompany(): void {
    if (!this.formData.isCompany) {
      this.errors['company'] = this.errors['ico'] = this.errors['dic'] = '';
      if (!this.needsAddress()) this.errors['address'] = this.errors['city'] = this.errors['postalCode'] = '';
    }
  }

  validateAllFields(): boolean {
    Object.keys(this.errors).forEach(field => this.validateField(field));
    return !Object.values(this.errors).some(errorMsg => errorMsg !== '');
  }

  /** @description Tries the typed coupon - the quote says whether it applies and why not. */
  applyCoupon(): void {
    const code = this.couponCode.trim();
    if (!code) return;
    this.couponStatus.set(null);
    this.appliedCode.set(code);
    this.refreshQuote();
  }

  /** @description Takes the coupon off the order, another one can be typed. */
  removeCoupon(): void {
    this.couponCode = '';
    this.couponStatus.set(null);
    this.appliedCode.set(null);
    this.refreshQuote();
  }

  /** @description Moves the cursor to the first field with an error, so that the buyer (and a screen reader) knows what to correct. */
  private focusFirstError(): void {
    setTimeout(() => this.host.nativeElement.querySelector<HTMLElement>('.is-invalid, .is-invalid-container input')?.focus());
  }

  /**
   * @description Submits order data to the backend API.
   * @note Performs final sanity checks on pricing before transmission to ensure data integrity.
   */
  simulatePayment(): void {
    if (!this.validateAllFields()) {
      this.alertDialogService.open(this.t?.alerts?.form_incomplete_title, this.t?.alerts?.form_incomplete_message, 'warning');
      this.focusFirstError();
      return;
    }

    // The order is for the total on the screen - without it (or with a line that cannot be ordered) nothing is sent.
    const quote = this.quote();
    if (!quote || this.quoteState() !== 'ready' || this.ordersClosed()) return;
    if (!this.canOrder()) {
      this.alertDialogService.open(this.t?.alerts?.stock_title, this.t?.alerts?.stock_message, 'danger');
      return;
    }

    this.isProcessing.set(true);
    this.priceChange.set(null);

    const payload = {
      email: this.formData.email,
      first_name: this.formData.firstName,
      last_name: this.formData.lastName,
      phone: this.formData.phone,
      is_company: this.formData.isCompany,
      company: this.formData.isCompany ? this.formData.company.trim() || null : null,
      ico: this.formData.isCompany ? this.normalizedId(this.formData.ico) : null,
      dic: this.formData.isCompany ? this.normalizedId(this.formData.dic) : null,
      address: this.needsAddress() ? this.formData.address : null,
      city: this.needsAddress() ? this.formData.city : null,
      postal_code: this.needsAddress() ? this.formData.postalCode : null,
      country: this.formData.country,
      ...(this.hasBilling() ? {
        billing_address: this.formData.billingAddress.trim(),
        billing_city: this.formData.billingCity.trim(),
        billing_postal_code: this.formData.billingPostalCode.trim(),
        billing_country: this.formData.billingCountry
      } : {}),
      payment_method_id: Number(this.formData.paymentMethodId),
      shipping_method_id: Number(this.formData.shippingMethodId),
      pickup_point: this.needsPickupPoint() ? this.formData.pickupPoint.trim() : null,
      ...(this.stores().length ? { pickup_warehouse_id: this.formData.pickupStoreId } : {}),
      coupon_code: this.appliedCode(),
      currency: quote.currency,
      total_amount: quote.totals.final_amount,
      notes: this.formData.notes.trim() || null,
      // Language of the storefront - the confirmation e-mail of the order is sent in it.
      lang: this.localizationService.getCurrentLanguage(),
      // Consent with the terms and conditions - the API stores it with the order (time + wording).
      terms_accepted: this.formData.agreeToTerms,
      items: this.quoteRequest().items
    };

    // The token of the background captcha check (usually ready already) and the honeypot value
    // go with the order - the API refuses an order without them (PublicFormGuard).
    this.captcha.nextToken()
      .pipe(switchMap(token => this.shopPublicService.createOrder({ ...payload, checkout_key: this.purchaseKey(payload), ...this.captcha.fields(token) })))
      .subscribe({
        next: (response) => {
          this.orderNumber.set(response.order_number);
          this.cartService.clear();
          this.forgetForm();
          this.currentStep.set(5);
          this.isProcessing.set(false);
          // The page of the order has its own address: a reload shows it again, with where to pay. A card payment goes on from there,
          // so the button Back of the payment page leads to the order and not to an empty checkout.
          if (response.order_key) {
            this.router.navigate(['/shop/order', response.order_number], { fragment: response.order_key, state: { placed: true, pay: !!response.pay_online }, replaceUrl: true });
          }
        },
        error: (e) => {
          console.error('Error creating the order:', e);
          // The token is single-use - the server consumed it, the next attempt needs a new one.
          this.captcha.reset();
          const guard = publicFormErrorKey(e);
          if (guard) {
            // Refusals of the bot protection: a failed captcha, or the quota of orders per e-mail.
            this.alertDialogService.open(this.t?.alerts?.error_title, guard === 'captcha'
              ? (this.t?.alerts?.captcha_failed ?? this.t?.alerts?.order_failed_message)
              : (this.t?.alerts?.email_limit ?? this.t?.alerts?.too_many_requests), 'danger');
          } else if (e?.status === 409 && e.error?.error_code === 'SHOP_PRICE_CHANGED') {
            this.showChangedPrice(quote.totals.final_amount, e.error.totals.final_amount);
          } else if (e?.status === 422 && e.error?.error_code === 'SHOP_COUPON_REFUSED') {
            this.showRefusedCoupon(e.error.reason);
          } else if (e.status === 422 && e.error?.errors) {
            const backendErrors = e.error.errors;
            Object.keys(backendErrors).forEach(key => {
              // Translated texts instead of the English API messages (finding #53).
              if (key.startsWith('items.')) {
                this.alertDialogService.open(this.t?.alerts?.stock_title, this.t?.alerts?.stock_message, 'danger');
              } else {
                const camelKey = key.replace(/_([a-z])/g, (g) => g[1].toUpperCase());
                if (this.errors.hasOwnProperty(camelKey)) {
                  this.errors[camelKey] = this.t?.errors?.invalid_value;
                }
              }
            });
            this.focusFirstError();
          } else {
            const errorMsg = e?.status === 422 ? this.t?.alerts?.order_rejected_message
              : e?.status === 429 ? this.t?.alerts?.too_many_requests
              : this.t?.alerts?.order_failed_message;
            this.alertDialogService.open(this.t?.alerts?.error_title, errorMsg, 'danger');
          }
          this.isProcessing.set(false);
        }
      });
  }

  /** @description Whether nothing can be ordered - the shop has no published terms or privacy policy. */
  ordersClosed(): boolean {
    return this.quote()?.orders_open === false;
  }

  /**
   * @description Key of the purchase: the same order sent again (the answer was lost, the network failed) keeps its key, so the
   *   shop answers with the order it already has. A changed order is another purchase.
   * @param payload Body of the order without the captcha.
   */
  private purchaseKey(payload: object): string {
    const content = JSON.stringify(payload);
    if (this.purchase?.content !== content) this.purchase = { content, key: newUuid() };
    return this.purchase.key;
  }

  /**
   * @description The price changed since the total was shown and nothing was ordered: says both totals
   *   and loads the prices of now, so the summary shows them for the next click.
   * @param from Total the buyer ordered for.
   * @param to Total of now.
   */
  private showChangedPrice(from: number, to: number): void {
    this.priceChange.set({ from, to });
    this.alertDialogService.open(this.t?.alerts?.price_changed_title, this.priceChangeText(), 'warning');
    this.refreshQuote();
  }

  /**
   * @description The coupon does not apply (used by the customer already, used up meanwhile): nothing was ordered, the reason stands at the coupon and the
   *   price without it is loaded for the next click.
   * @param reason Reason of the API.
   */
  private showRefusedCoupon(reason: string): void {
    const text = this.t?.coupon_problems?.[reason] ?? this.t?.coupon_invalid ?? '';
    this.couponStatus.set((this.t?.coupon_error ?? '').replace('{message}', text));
    this.appliedCode.set(null);
    this.alertDialogService.open(this.t?.alerts?.price_changed_title, `${text} ${this.t?.alerts?.coupon_removed ?? ''}`.trim(), 'warning');
    this.refreshQuote();
  }

  /** @description A VAT rate in the language of the page ("25,5"). */
  rateText(rate: number): string {
    return rate.toLocaleString(this.localizationService.getCurrentLanguage() === 'cz' ? 'cs-CZ' : 'en-GB');
  }

  /** @description Text of the changed total with both amounts ('' = nothing changed). */
  priceChangeText(): string {
    const change = this.priceChange();
    if (!change) return '';
    return ((change.goods ? this.t?.alerts?.goods_price_changed : this.t?.alerts?.price_changed_message) ?? '').replace('{from}', this.formatPrice(change.from)).replace('{to}', this.formatPrice(change.to));
  }

  finishCheckout(): void {
    this.router.navigate(['/shop']);
  }

  formatPrice(price: number): string {
    return this.formatMoney(price, this.quote()?.currency ?? this.cartService.currency());
  }
}
