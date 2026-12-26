/**
 * @file cart.component.ts
 * @path src/app/apps/shop/public/cart/cart.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shopping cart page of the public e-shop (items, quantities, totals).
 */

import { Component, ElementRef, inject, signal, ChangeDetectionStrategy } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { RouterModule, Router, RouterLink } from '@angular/router';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { forkJoin, of } from 'rxjs';
import { catchError, map, switchMap, takeUntil } from 'rxjs/operators';
import { CurrencyService } from '../components/services/currency.service';
import { ShopPublicService } from '../components/services/public-data.service';
import { CartChange, CartService, CartItem } from '../components/services/cart.service';

@Component({
  selector: 'app-cart',
  standalone: true,
  imports: [FormsModule, RouterModule, RouterLink],
  templateUrl: './cart.component.html',
  styleUrls: ['../shared-styles/theme.css', '../shared-styles/quantity.css', './cart.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class CartComponent extends BasePublicComponent {

  protected readonly translationKey = 'cart';

  private router = inject(Router);
  /** The prices are with VAT (false = the seller is no VAT payer). */
  readonly withVat = inject(CurrencyService).withVat;
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  /** The last removed item - it can be put back. */
  readonly removed = signal<{ item: CartItem; index: number } | null>(null);
  public cartService = inject(CartService);
  /** What the link of a reminder e-mail did: the cart is back / the link does not work / the wish is confirmed / it cannot be any more / the address is deleted / it could not be done. */
  readonly linkNotice = signal<'' | 'back' | 'gone' | 'confirmed' | 'expired' | 'forgotten' | 'failed'>('');
  private readonly shop = inject(ShopPublicService);
  /** What changed since the goods were put into the cart. */
  readonly changes = signal<CartChange[]>([]);

  /** @description The prices and the stock of now, before the customer decides by them. */
  protected override onInit(): void {
    this.openLink();
    this.cartService.refresh().pipe(takeUntil(this.destroy$)).subscribe(changes => this.changes.set(changes));
  }

  /**
   * @description Links of the reminder e-mails: `#confirm=` confirms the wish, `#reminder=` puts its goods into an empty cart (another device), `#forget=` deletes the address.
   *   The secret does not stay in the address of the page.
   */
  private openLink(): void {
    const [, what, token] = /^#(reminder|confirm|forget)=([A-Za-z0-9]{40})$/.exec(this.location.hash) ?? [];
    if (!token) return;
    globalThis.history.replaceState(globalThis.history.state, '', this.location.pathname + this.location.search);
    if (what === 'forget') {
      this.shop.forgetReminder(token).pipe(takeUntil(this.destroy$)).subscribe({ next: () => this.linkNotice.set('forgotten'), error: () => this.linkNotice.set('failed') });
    } else if (what === 'confirm') {
      this.shop.confirmReminder(token).pipe(takeUntil(this.destroy$)).subscribe({ next: confirmed => this.linkNotice.set(confirmed ? 'confirmed' : 'expired'), error: () => this.linkNotice.set('failed') });
    } else if (!this.cartService.cartCount()) {
      this.shop.getReminderCart(token).pipe(
        // Goods that are not sold any more are left out.
        switchMap(items => (items.length ? forkJoin(items.map(item => this.shop.getProductDetail(item.product_id).pipe(map(product => ({ item, product })), catchError(() => of(null))))) : of([]))),
        takeUntil(this.destroy$)
      ).subscribe({
        next: found => {
          for (const goods of found) {
            const variant = goods?.item.product_variant_id ? goods.product.variants?.find((one: any) => one.id === goods.item.product_variant_id) : null;
            if (goods && (variant || !goods.item.product_variant_id)) this.cartService.addItem(goods.product, variant, goods.item.quantity);
          }
          this.linkNotice.set(this.cartService.cartCount() ? 'back' : 'gone');
        },
        error: () => this.linkNotice.set('failed')
      });
    }
  }

  /** @description Address of the page (a test gives another one). */
  protected get location(): { hash: string; pathname: string; search: string } {
    return globalThis.location;
  }

  /** @description Sentence about a change. */
  changeText(change: CartChange): string {
    const amount = (value: number) => (change.kind === 'price' ? this.formatPrice(value) : String(value));
    return (this.t?.[`changed_${change.kind}`] ?? '').replace('{name}', change.name).replace('{from}', amount(change.from)).replace('{to}', amount(change.to));
  }

  /**
   * @description Calculates the total price of all items in the cart excluding tax.
   */
  totalPriceWithoutTax(): number {
    const total = this.cartService.totalPrice();
    const tax = this.cartService.totalTax();
    return total - tax;
  }

  /**
   * @description Decrements the quantity of a specific cart item if it is above the minimum (1).
   */
  decreaseQuantity(itemId: string): void {
    const item = this.cartService.cartItems().find(i => i.id === itemId);
    if (item && Number(item.quantity) > 1) {
      this.cartService.updateItemQuantity(itemId, Number(item.quantity) - 1);
      this.cdr.markForCheck();
    }
  }

  /**
   * @description Increments the quantity of a specific cart item, respecting inventory limits.
   */
  increaseQuantity(itemId: string): void {
    const item = this.cartService.cartItems().find(i => i.id === itemId);

    if (!item) return; // removed meanwhile (another tab) - nothing to increase

    const quantity = Number(item.quantity);
    if (this.isMaxStockReached(item)) {
      return;
    }

    this.cartService.updateItemQuantity(itemId, quantity + 1);
    this.cdr.markForCheck();
  }

  /**
   * @description Checks if the requested quantity for a product has reached its available stock or the limit of the shop.
   */
  isMaxStockReached(item: CartItem): boolean {
    if (!item) return false;
    return Number(item.quantity) >= this.cartService.limitOf(Number(item.stock_quantity));
  }

  /**
   * @description Removes an item at once and offers to put it back; the focus goes to that offer (the button that had it is gone).
   * @param itemId Cart item id.
   */
  removeItem(itemId: string): void {
    const index = this.cartService.cartItems().findIndex(item => item.id === itemId);
    if (index < 0) return;
    this.removed.set({ item: this.cartService.cartItems()[index], index });
    this.cartService.removeItem(itemId);
    setTimeout(() => this.host.nativeElement.querySelector<HTMLElement>('.cart-removed button')?.focus());
  }

  /** @description The removed item back to the cart. */
  undoRemove(): void {
    const removed = this.removed();
    if (removed) this.cartService.restoreItem(removed.item, removed.index);
    this.removed.set(null);
  }

  /**
   * @description Navigates the user to the checkout process.
   */
  proceedToCheckout(): void {
    this.router.navigate(['/shop/checkout']);
  }

  /**
   * @description Formats a numeric price in the currency of the cart.
   */
  formatPrice(price: number): string {
    return this.formatMoney(price, this.cartService.currency());
  }
}
