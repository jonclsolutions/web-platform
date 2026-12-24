/**
 * @file cart.service.ts
 * @path src/app/apps/shop/public/components/services/cart.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manages the e-shop shopping cart state: item persistence (LocalStorage), quantities
 *   limited by the shown stock, totals and tax.
 * @dependencies
 * - Angular Core: For signals, computed properties, and effects to handle reactive state.
 * - HttpClient: For communicating with the checkout API endpoints.
 * - environment: Provides API configuration URLs.
 */

import { Injectable, computed, effect, inject, signal, untracked } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable } from 'rxjs';
import { environment } from '../../../../../../environments/environment';

import { CurrencyService } from './currency.service';
import { ShopPublicService } from './public-data.service';

/** Data structure for individual items within the shopping cart */
export interface CartItem {
  id: string; // Unique identifier: productId_variantId
  product_id: number;
  product_variant_id: number | null;
  product_name: string;
  variant_name: string | null;
  product_slug: string;
  product_image?: string;
  quantity: number;
  /** One piece with VAT in the currency of the cart (0 = not sold in it). */
  unit_price: number;
  total_price: number; // Derived as unit_price * quantity
  vat_rate: number;
  stock_quantity: number;
  /** The product has no price in the currency of the cart - it cannot be ordered in it. */
  not_in_currency?: boolean;
}

/** Current price of a product or a variant (line of the quote of the checkout). */
export interface CurrentPrice {
  product_id: number;
  product_variant_id: number | null;
  unit_price: number;
  price_without_vat: number;
  vat_rate: number;
  /** Why the line cannot be ordered ('no_price' = not sold in the currency). */
  problem?: string | null;
}

/** Root interface for the entire cart state */
export interface Cart {
  items: CartItem[];
  createdAt: number;
  /** Currency of the prices (carts from before the currencies: EUR). */
  currency?: string;
}

/**
 * @description Service for handling global cart operations.
 * @usage Provides a single source of truth for the cart state accessible by multiple components.
 * @note Utilizes Signals for reactive UI updates and persists state via LocalStorage. No stock
 *   reservation - the checkout checks availability.
 */
@Injectable({
  providedIn: 'root'
})
export class CartService {
  private readonly CART_STORAGE_KEY = 'shop_cart';

  private cartSignal = signal<Cart>({
    items: [],
    createdAt: Date.now()
  });

  cartItems = computed(() => this.cartSignal().items);
  /** Currency of all prices in the cart. */
  currency = computed(() => this.cartSignal().currency ?? 'EUR');
  cartCount = computed(() => this.cartItems().length);

  /** Sum of all quantities in the cart */
  totalQuantity = computed(() =>
    this.cartItems().reduce((sum, item) => sum + item.quantity, 0)
  );

  /** Sum of all item total prices */
  subtotal = computed(() =>
    this.cartItems().reduce((sum, item) => sum + item.total_price, 0)
  );

  /** Tax calculation based on item vat_rate */
  totalTax = computed(() => {
    return this.cartItems().reduce((sum, item) => {
      const priceWithoutTax = item.total_price / (1 + (item.vat_rate / 100));
      return sum + (item.total_price - priceWithoutTax);
    }, 0);
  });

  totalPrice = computed(() => this.subtotal());

  private readonly currencies = inject(CurrencyService);
  private readonly shop = inject(ShopPublicService);

  constructor(private http: HttpClient) {
    this.loadCart();

    effect(() => {
      const cart = this.cartSignal();
      this.saveCart(cart);
    });

    // Another currency on the storefront: the cart gets its prices in it.
    effect(() => {
      const wanted = this.currencies.current();
      if (wanted && this.cartCount() > 0 && untracked(() => this.currency()) !== wanted) untracked(() => this.reprice());
    });
  }

  /**
   * @description Attempts to load the cart from LocalStorage on initialization.
   * @note Carts stored by older versions (with `expiresAt` / `reservedAt`) load the same way.
   */
  private loadCart(): void {
    const stored = localStorage.getItem(this.CART_STORAGE_KEY);
    if (stored) {
      try {
        const cart = JSON.parse(stored);
        this.cartSignal.set({ items: Array.isArray(cart?.items) ? cart.items : [], createdAt: cart?.createdAt ?? Date.now(), currency: cart?.currency ?? 'EUR' });
      } catch (e) {
        console.error('Error loading cart from storage:', e);
      }
    }
  }

  private saveCart(cart: Cart): void {
    localStorage.setItem(this.CART_STORAGE_KEY, JSON.stringify(cart));
  }

  /**
   * @description Adds a product to the cart or increments quantity if already present.
   * @param product The base product object.
   * @param variant Optional specific variant selected.
   * @param quantity Quantity to add.
   */
  addItem(product: any, variant: any | null, quantity: number = 1): void {
    const itemId = this.generateItemId(product.id, variant?.id);
    const existingItem = this.cartItems().find(i => i.id === itemId);

    // A variant without its own price has the price of its product.
    const activePrices = variant?.prices ?? product.prices;
    const unitPrice = activePrices ? activePrices['price_with_vat'] : 0;
    const currency = activePrices?.currency ?? this.currency();
    const vatRate = activePrices ? activePrices['vat_rate'] : (variant?.vat_rate || product.vat_rate || 21);

    if (unitPrice <= 0) {
      console.error('Critical Error: Product cannot be added without a valid price.', { product, variant });
      return;
    }

    const variantName = variant ? variant.variant_name : null;
    const stockQuantity = variant ? (variant.stock_quantity ?? 2) : (product.stock_quantity ?? 2);

    const productImage = variant?.images?.[0]?.url ||
                         product.images?.find((img: any) => img.is_primary)?.url ||
                         product.images?.[0]?.url ||
                         'assets/images/placeholder-product.png';

    if (existingItem) {
      this.updateItemQuantity(itemId, existingItem.quantity + quantity);
    } else {
      const finalQty = Math.min(quantity, stockQuantity);

      const newItem: CartItem = {
        id: itemId,
        product_id: product.id,
        product_variant_id: variant?.id || null,
        product_name: product.name,
        variant_name: variantName,
        product_image: productImage,
        quantity: finalQty,
        product_slug: product.slug,
        unit_price: unitPrice,
        total_price: unitPrice * finalQty,
        vat_rate: vatRate,
        stock_quantity: stockQuantity
      };

      const cart = this.cartSignal();
      const other = cart.items.length > 0 && this.currency() !== currency;
      this.cartSignal.set({ ...cart, currency, items: [...cart.items, newItem] });
      if (other) this.reprice(); // one cart, one currency
    }
  }

  /**
   * @description Updates quantity for an existing cart item and adjusts total_price.
   * @param itemId Unique cart identifier.
   * @param quantity New requested quantity.
   */
  updateItemQuantity(itemId: string, quantity: number): void {
    if (quantity <= 0) {
      this.removeItem(itemId);
      return;
    }

    const cart = this.cartSignal();
    const updatedItems = cart.items.map(item => {
      if (item.id === itemId) {
        const finalQty = Math.min(quantity, item.stock_quantity);
        return {
          ...item,
          quantity: finalQty,
          total_price: item.unit_price * finalQty
        };
      }
      return item;
    });

    this.cartSignal.set({ ...cart, items: updatedItems });
  }

  /** @description Asks the API for the prices of the cart in the current currency. */
  private reprice(): void {
    const items = this.cartItems().map(item => ({ product_id: Number(item.product_id), product_variant_id: item.product_variant_id ? Number(item.product_variant_id) : null, quantity: Number(item.quantity) }));
    this.shop.getQuote({ items, currency: this.currencies.current() }).subscribe({
      next: quote => this.applyPrices(quote.lines, quote.currency),
      error: error => console.error('Error loading the prices of the cart:', error)
    });
  }

  /**
   * @description Puts the prices of now into the cart (the checkout asks for them). Lines without an
   *   answer stay as they are, goods not sold in the currency are marked.
   * @param prices Current prices of the products / variants.
   * @param currency Their currency.
   */
  applyPrices(prices: CurrentPrice[], currency: string): void {
    const cart = this.cartSignal();
    const items = cart.items.map(item => {
      const price = prices.find(p => Number(p.product_id) === Number(item.product_id) && Number(p.product_variant_id ?? 0) === Number(item.product_variant_id ?? 0));
      if (!price || price.problem === 'unavailable') return item;
      return {
        ...item, unit_price: price.unit_price, vat_rate: price.vat_rate, total_price: price.unit_price * item.quantity, not_in_currency: price.problem === 'no_price'
      };
    });
    this.cartSignal.set({ ...cart, currency, items });
  }

  /**
   * @description Removes an item from the cart.
   * @param itemId Unique cart identifier.
   */
  removeItem(itemId: string): void {
    const cart = this.cartSignal();
    this.cartSignal.set({ ...cart, items: cart.items.filter(item => item.id !== itemId) });
  }

  /**
   * @description Wipes cart state and storage.
   */
  clear(): void {
    this.cartSignal.set({
      items: [],
      createdAt: Date.now(),
      currency: this.currency()
    });
    localStorage.removeItem(this.CART_STORAGE_KEY);
  }

  private generateItemId(productId: number, variantId: number | null): string {
    return `${productId}_${variantId || 'novariant'}`;
  }

  /**
   * @description Payment simulation of dev / test systems (VT-16) - needs the `payment_token`
   * that create-order returned to the buyer (`meta.payment_token`).
   * @param orderId Order to pay.
   * @param paymentToken Token of that order.
   * @returns Answer of the API.
   */
  simulatePayment(orderId: number, paymentToken: string): Observable<any> {
    return this.http.post(`${environment.base_api_url}/shop/checkout/simulate-payment`, { order_id: orderId, payment_token: paymentToken });
  }
}
