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
import { takeUntil } from 'rxjs/operators';
import { CurrencyService } from '../components/services/currency.service';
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
  /** What changed since the goods were put into the cart. */
  readonly changes = signal<CartChange[]>([]);

  /** @description The prices and the stock of now, before the customer decides by them. */
  protected override onInit(): void {
    this.cartService.refresh().pipe(takeUntil(this.destroy$)).subscribe(changes => this.changes.set(changes));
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
