/**
 * @file order.component.ts
 * @path src/app/apps/shop/public/order/order.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page of an order for its buyer (/shop/order/<number>#<key>): how far it is, where to pay, the parcel, the goods and
 *   the amounts. The buyer comes from the checkout or by the link in the e-mails, without signing in.
 * @note The key is the fragment of the address: browsers never send it to a server, the page passes it in the body of
 *   its request. The route has no maintenance guard - the goods are already ordered.
 * @dependencies BasePublicComponent (texts `order`, site settings), ShopPublicService
 */

import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { combineLatest, fromEvent, finalize } from 'rxjs';
import { filter, takeUntil } from 'rxjs/operators';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { countryName } from '../../shared/delivery-countries';
import { PublicOrder } from '../components/interfaces/public-order.interface';
import { OrderReviewsComponent } from './order-reviews/order-reviews.component';
import { ShopPublicService } from '../components/services/public-data.service';
import { saveBlob } from '../../../../shared/utils/save-blob';

/** Way of an order as the buyer sees it: the states of the shop that belong to each step. */
const WAY: { key: string; states: string[] }[] = [
  { key: 'received', states: ['pending', 'confirmed'] },
  { key: 'preparing', states: ['processing'] },
  { key: 'on_the_way', states: ['shipped'] },
  { key: 'delivered', states: ['delivered'] },
];

/**
 * @description Page of one order.
 * @usage Route `order/:number` of the e-shop; `history.state.placed` = the buyer has just finished the checkout, `.pay` = and pays by card;
 *   `?payment=` = back from the payment page.
 */
@Component({
  selector: 'app-shop-order',
  standalone: true,
  imports: [RouterLink, OrderReviewsComponent],
  templateUrl: './order.component.html',
  styleUrls: ['../shared-styles/theme.css', './order.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class OrderComponent extends BasePublicComponent {
  protected readonly translationKey = 'order';
  protected override readonly loadSiteSettings = true;

  private readonly shop = inject(ShopPublicService);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);

  /** loading, shown, missing = wrong or expired link, failed = the shop did not answer. */
  readonly state = signal<'loading' | 'shown' | 'missing' | 'failed'>('loading');
  readonly order = signal<PublicOrder | null>(null);
  /** The buyer has just placed the order. */
  readonly placed = signal(false);
  /** Key of the payment detail that was just copied. */
  readonly copied = signal('');
  /** The payment page is being opened. */
  readonly paying = signal(false);
  /** What the buyer should know about the payment: came back without paying / the page could not be opened. */
  readonly payNotice = signal<'' | 'not_finished' | 'not_opened'>('');
  /** Opened part of the page: other payments / the question before the cancellation. */
  readonly asking = signal<'' | 'payment' | 'cancel'>('');
  /** A change of the order is being saved. */
  readonly changing = signal(false);
  /** What the change ended with: canceled / another payment / it is not possible any more / the shop did not answer. */
  readonly changeNotice = signal<'' | 'cancel_done' | 'payment_done' | 'not_possible' | 'not_saved'>('');
  number = '';
  key = '';
  /** The payment page opens by itself right after the checkout. */
  private payAtOnce = false;

  /** @description Loads the order of the address; another link of the same page loads the other one. */
  protected override onInit(): void {
    const state = globalThis.history?.state as { placed?: boolean; pay?: boolean } | null;
    this.placed.set(!!state?.placed);
    this.payAtOnce = !!state?.pay;
    // Only once: Back from the payment page must show the order, not open the payment again.
    if (this.payAtOnce) globalThis.history.replaceState({ ...state, placed: false, pay: false }, '');
    combineLatest([this.route.paramMap, this.route.fragment, this.route.queryParamMap]).pipe(takeUntil(this.destroy$)).subscribe(([params, fragment, query]) => {
      const number = params.get('number') ?? '';
      const payment = query.get('payment');
      if (payment) { this.number = number; this.comeBack(payment); return; }
      // The order was already loaded by the way back, only its address was completed.
      if (this.state() === 'shown' && number === this.number && fragment === this.key) return;
      this.number = number;
      this.key = fragment ?? '';
      this.load();
    });
    // A page restored by the button Back is not loaded again - the buttons must work and the state must be the present one.
    fromEvent<PageTransitionEvent>(globalThis.window, 'pageshow').pipe(filter(event => event.persisted), takeUntil(this.destroy$)).subscribe(() => {
      this.paying.set(false);
      this.load();
    });
  }

  /**
   * @description The buyer is back from the payment page: shows how it ended and leaves only the lasting link in the address.
   * @param payment Token of that payment.
   */
  private comeBack(payment: string): void {
    this.state.set('loading');
    this.shop.getOrder(this.number, { payment }).pipe(takeUntil(this.destroy$)).subscribe({
      next: order => {
        this.key = order.order_key ?? '';
        this.show(order);
        this.placed.set(order.payment_status === 'paid');
        this.payNotice.set(order.can_pay_online ? 'not_finished' : '');
        this.router.navigate(['/shop/order', this.number], { fragment: this.key, replaceUrl: true });
      },
      error: error => this.state.set(error?.status === 404 ? 'missing' : 'failed'),
    });
  }

  /** @description Shows a loaded order. */
  private show(order: PublicOrder): void {
    this.order.set(order);
    this.state.set('shown');
  }

  /** @description Opens the payment page of the gateway. */
  pay(): void {
    if (this.paying()) return;
    this.paying.set(true);
    this.payNotice.set('');
    this.shop.payOrder(this.number, this.key).pipe(takeUntil(this.destroy$)).subscribe({
      next: url => this.leaveTo(url),
      error: error => {
        this.paying.set(false);
        // 409 = paid or canceled meanwhile, the page shows it.
        if (error?.status === 409) this.load(); else this.payNotice.set('not_opened');
      },
    });
  }

  /**
   * @description Cancels the order, or changes its payment.
   * @param paymentMethodId Chosen payment, null = cancel the order.
   */
  change(paymentMethodId: number | null): void {
    if (this.changing()) return;
    this.changing.set(true);
    this.changeNotice.set('');
    this.shop.changeOrder(this.number, this.key, paymentMethodId).pipe(takeUntil(this.destroy$)).subscribe({
      next: order => {
        this.changing.set(false);
        this.asking.set('');
        this.payNotice.set('');
        this.placed.set(false);
        this.changeNotice.set(paymentMethodId === null ? 'cancel_done' : 'payment_done');
        this.show(order);
        this.focusNotice();
      },
      error: error => {
        this.changing.set(false);
        this.asking.set('');
        this.changeNotice.set(error?.status === 409 ? 'not_possible' : 'not_saved');
        // The shop was faster: the page shows the present state.
        if (error?.status === 409) this.load();
        this.focusNotice();
      },
    });
  }

  /** Document being loaded, and whether the last one could not be. */
  readonly loadingInvoice = signal<number | null>(null);
  readonly invoiceFailed = signal(false);

  /** @description Saves the PDF of a document. */
  downloadInvoice(invoice: { id: number; number: string }): void {
    if (this.loadingInvoice() !== null) return;
    this.loadingInvoice.set(invoice.id);
    this.invoiceFailed.set(false);
    this.shop.getInvoice(this.number, this.key, invoice.id).pipe(finalize(() => this.loadingInvoice.set(null)), takeUntil(this.destroy$)).subscribe({
      next: blob => saveBlob(blob, `${invoice.number.replace(/[^A-Za-z0-9_-]+/g, '-')}.pdf`),
      error: () => this.invoiceFailed.set(true),
    });
  }

  /** @description The button of the change is gone: the eyes and the screen reader go to its result at the top of the page. */
  private focusNotice(): void {
    setTimeout(() => globalThis.document?.getElementById('order-change')?.focus());
  }

  /** @description Money the shop waits for now. */
  toPay(order: PublicOrder): number {
    return order.amount_to_pay ?? order.final_amount;
  }

  /** @description Whether a paid order waits for the difference after a higher price. */
  isDifference(order: PublicOrder): boolean {
    return order.payment_status === 'paid' && (order.amount_to_pay ?? 0) > 0;
  }

  /** @description State of the payment; cash on delivery is not waited for. */
  paymentText(order: PublicOrder): string {
    return (order.payment_processing ? this.t?.payment_processing : this.t?.payment_states?.[order.pays_on_handover ? 'cod' : order.payment_status]) ?? '';
  }

  /** @description Leaves the shop for the payment page. */
  protected leaveTo(url: string): void {
    globalThis.location.assign(url);
  }

  /** @description Asks for the order (also the button "try again"). */
  load(): void {
    if (!this.number || !this.key) { this.state.set('missing'); return; }
    this.state.set('loading');
    this.shop.getOrder(this.number, { key: this.key }).pipe(takeUntil(this.destroy$)).subscribe({
      next: order => {
        this.show(order);
        if (this.payAtOnce && order.can_pay_online) this.pay();
        this.payAtOnce = false;
      },
      error: error => this.state.set(error?.status === 404 ? 'missing' : 'failed'),
    });
  }

  /** @description Whether the order goes its way (not canceled, not returned). */
  onWay(order: PublicOrder): boolean {
    return order.status !== 'canceled' && order.status !== 'returned';
  }

  /** @description Steps of the way: done, current or waiting. */
  way(order: PublicOrder): { text: string; done: boolean; current: boolean }[] {
    const now = WAY.findIndex(step => step.states.includes(order.status));
    // Goods for the pickup in the store do not travel.
    const pickup: Record<string, string> = order.store_pickup ? { on_the_way: 'ready', delivered: 'picked_up' } : {};
    return WAY.map((step, index) => ({
      text: this.t?.way?.[pickup[step.key] ?? step.key] ?? '', done: index < now, current: index === now,
    }));
  }

  /** @description Sentence about the state of the order. */
  stateText(order: PublicOrder): string {
    return this.t?.states?.[order.status === 'shipped' && order.store_pickup ? 'ready' : order.status] ?? '';
  }

  /** @description Payment details of a bank transfer as rows (label, value). */
  paymentRows(order: PublicOrder): { key: string; label: string; value: string }[] {
    return Object.entries(order.payment_details ?? {}).map(([key, value]) => ({ key, label: this.t?.payment?.[key] ?? key, value }));
  }

  /** @description Copies a value for the bank application. */
  copy(key: string, value: string): void {
    globalThis.navigator?.clipboard?.writeText(value).then(() => this.copied.set(key), () => undefined);
  }

  /** @description An amount in the currency of the order. */
  money(value: number, order: PublicOrder): string {
    return this.formatMoney(value, order.currency);
  }

  /** @description A VAT rate in the language of the page ("25,5"). */
  rate(value: number): string {
    return value.toLocaleString(this.locale);
  }

  /** @description Name of a country in the language of the page. */
  country(code: string | null): string {
    return countryName(code, this.localizationService.getCurrentLanguage());
  }

  /** @description A day with the time in the language of the page. */
  dayTime(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString(this.locale, { day: 'numeric', month: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : '';
  }

  /** @description A day in the language of the page. */
  day(iso: string | null): string {
    return iso ? new Date(iso).toLocaleDateString(this.locale, { day: 'numeric', month: 'numeric', year: 'numeric' }) : '';
  }

  /** Locale of the numbers and dates. */
  private get locale(): string {
    const lang = this.localizationService.getCurrentLanguage();
    return lang === 'cz' ? 'cs-CZ' : lang === 'en' ? 'en-GB' : lang;
  }
}
