/**
 * @file checkout-reminder.component.ts
 * @path src/app/apps/shop/public/checkout/checkout-reminder/checkout-reminder.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Offer of one reminder of an unfinished purchase. Nothing is sent to the shop until the customer ticks it; unticking deletes the address again. The shop first
 *   asks the mailbox for a confirmation.
 * @note The secret of the wish stays in the tab of the browser, so that the box is ticked after a reload and the consent can be taken back as easily as it was given.
 * @dependencies ShopPublicService (cart-reminders), CartService, CurrencyService (settings of the e-shop)
 */

import { ChangeDetectionStrategy, Component, DestroyRef, computed, effect, inject, input, signal, untracked } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { Subject, catchError, debounceTime, of, switchMap } from 'rxjs';

import { BasePublicComponent } from '../../../../../public/base-public.component';
import { CartService } from '../../components/services/cart.service';
import { CurrencyService } from '../../components/services/currency.service';
import { ShopPublicService } from '../../components/services/public-data.service';

/** Key of the storage of the tab: the secret of the stored wish. The checkout deletes it with the finished order. */
export const REMINDER_STORAGE_KEY = 'shop_cart_reminder';
/** Pause after the last change of the address or the cart. */
const PAUSE = 1500;

/**
 * @description Checkbox below the e-mail of the checkout.
 * @usage <app-checkout-reminder [email]="formData.email" />
 */
@Component({
  selector: 'app-checkout-reminder',
  standalone: true,
  template: `
    @if (used()) {
      <label class="reminder">
        <input type="checkbox" name="cart_reminder" [checked]="wanted()" (change)="toggle()">
        <span>{{ t?.reminder_label }} <small>{{ t?.reminder_note }}</small></span>
      </label>
      <p role="status">@if (wanted() && state()) { {{ t?.['reminder_' + state()] }} }</p>
    }`,
  // The look of the other boxes of the checkout (.terms-checkbox).
  styles: `
    .reminder { display: flex; align-items: flex-start; gap: 10px; margin-top: 1rem; font-size: 0.8rem; line-height: 1.4; color: #525252; cursor: pointer; }
    input { appearance: none; flex: none; display: grid; place-content: center; width: 16px; height: 16px; margin: 2px 3px 3px 4px; border: 1px solid #737373; border-radius: 0; background: #fff; }
    input:checked { border-color: #171717; background: #171717; }
    input:checked::before { content: '✓'; font-size: 0.75rem; font-weight: 700; color: #fff; }
    input:focus-visible { outline: 2px solid #171717; outline-offset: 2px; }
    small { display: block; font-size: inherit; }
    p { margin: 6px 0 0 33px; font-size: 0.8rem; font-weight: 600; line-height: 1.4; color: #171717; }
    p:empty { margin: 0; }
  `,
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class CheckoutReminderComponent extends BasePublicComponent {
  protected readonly translationKey = 'checkout';

  readonly email = input('');
  readonly used = inject(CurrencyService).cartReminders;
  /** Secret of the stored wish. */
  private token = CheckoutReminderComponent.stored();
  readonly wanted = signal(!!this.token);
  /** The shop has the wish: it waits for the confirmation / it is confirmed. */
  readonly state = signal<'' | 'waiting' | 'confirmed'>('');
  /** A whole address, '' = not yet. */
  private readonly address = computed(() => (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(this.email().trim()) ? this.email().trim() : ''));

  private readonly shop = inject(ShopPublicService);
  private readonly cart = inject(CartService);
  private readonly changes = new Subject<void>();

  constructor() {
    super();
    this.changes.pipe(
      debounceTime(PAUSE),
      // The purchase must not suffer: a failure is quiet, the next change tries again.
      switchMap(() => {
        // The address is still being typed - a part of it may be the address of somebody else.
        if (document.activeElement?.getAttribute('type') === 'email') {
          this.changes.next();
          return of(null);
        }
        return this.wanted() && this.address() && this.cart.cartItems().length ? this.shop.askReminder(this.address(), this.cart.cartItems(), this.token).pipe(catchError(() => of(null))) : of(null);
      }),
      takeUntilDestroyed(inject(DestroyRef))
    ).subscribe(stored => {
      if (!stored) return;
      this.keep(stored.token);
      this.state.set(stored.confirmed ? 'confirmed' : 'waiting');
      if (!this.wanted()) this.forget(); // unticked meanwhile
    });
    effect(() => {
      this.address();
      this.cart.cartItems();
      if (this.wanted()) untracked(() => this.changes.next());
    });
  }

  /** @description The customer wants the reminder, or not any more. */
  toggle(): void {
    this.wanted.update(wanted => !wanted);
    if (!this.wanted()) this.forget();
  }

  /** @description Deletes the address from the shop. */
  private forget(): void {
    this.state.set('');
    if (!this.token) return;
    this.shop.forgetReminder(this.token).subscribe({ error: () => undefined });
    this.keep(null);
  }

  /** @description Remembers the secret until the tab is closed. */
  private keep(token: string | null): void {
    this.token = token;
    try {
      token ? sessionStorage.setItem(REMINDER_STORAGE_KEY, token) : sessionStorage.removeItem(REMINDER_STORAGE_KEY);
    } catch { /* a blocked storage: the box starts empty after a reload */ }
  }

  private static stored(): string | null {
    try {
      return sessionStorage.getItem(REMINDER_STORAGE_KEY);
    } catch {
      return null;
    }
  }
}
