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
import { toSignal } from '@angular/core/rxjs-interop';
import { HttpClient } from '@angular/common/http';
import { Observable, catchError, map, of } from 'rxjs';
import { environment } from '../../../../../../environments/environment';

import { LocalizationService } from '../../../../../shared/services/localization.service';
import { DEFAULT_PUBLIC_LANGUAGE } from '../../../../../shared/utils/language-preference';
import { CartQuote } from '../interfaces/cart-quote.interface';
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
  /** Why the item cannot be ordered now: not sold any more / out of stock. */
  problem?: 'unavailable' | 'sold_out';
}

/** What changed in the cart since the goods were put into it. */
export interface CartChange {
  name: string;
  kind: 'price' | 'fewer' | 'sold_out' | 'unavailable';
  /** Price of a piece, or pieces, before and now. */
  from: number;
  to: number;
}

/** Current price of a product or a variant (line of the quote of the checkout). */
export interface CurrentPrice {
  product_id: number;
  product_variant_id: number | null;
  unit_price: number;
  price_without_vat: number;
  vat_rate: number;
  /** Names in the language of the page. */
  product_name?: string | null;
  variant_name?: string | null;
  /** Most pieces that can be ordered now. */
  available?: number;
  /** Why the line cannot be ordered ('no_price' = not sold in the currency). */
  problem?: string | null;
}

/** Root interface for the entire cart state */
export interface Cart {
  items: CartItem[];
  createdAt: number;
  /** Currency of the prices (carts from before the currencies: EUR). */
  currency?: string;
  /** Language of the names. */
  lang?: string;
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

  /** What can be ordered now: sold out goods and the ones not sold any more are in the cart, but in no sum. */
  private readonly orderable = computed(() => this.cartItems().filter(item => !item.problem && !item.not_in_currency));

  /** Sum of all item total prices */
  subtotal = computed(() =>
    this.orderable().reduce((sum, item) => sum + item.total_price, 0)
  );

  /** Tax calculation based on item vat_rate */
  totalTax = computed(() => {
    return this.orderable().reduce((sum, item) => {
      const priceWithoutTax = item.total_price / (1 + (item.vat_rate / 100));
      return sum + (item.total_price - priceWithoutTax);
    }, 0);
  });

  totalPrice = computed(() => this.subtotal());

  /** Something in the cart cannot be ordered. */
  blocked = computed(() => this.cartItems().some(item => item.problem || item.not_in_currency));

  private readonly currencies = inject(CurrencyService);
  private readonly shop = inject(ShopPublicService);
  private readonly localization = inject(LocalizationService);
  private readonly language = toSignal(this.localization.currentLanguage$, { initialValue: this.localization.getCurrentLanguage() });

  constructor(private http: HttpClient) {
    this.loadCart();
    // The cart changed in another tab of the browser - both show the same one, neither overwrites the other.
    window.addEventListener('storage', event => {
      if (event.key === this.CART_STORAGE_KEY || event.key === null) this.takeStored(event.newValue);
    });

    effect(() => {
      const cart = this.cartSignal();
      this.saveCart(cart);
    });

    // Another currency or language on the storefront: the cart gets its prices and names in it.
    effect(() => {
      const wanted = this.currencies.current();
      const lang = this.language();
      if (this.cartCount() > 0 && untracked(() => (wanted && this.currency() !== wanted) || (this.cartSignal().lang ?? DEFAULT_PUBLIC_LANGUAGE) !== lang)) untracked(() => this.reprice());
    });
  }

  /**
   * @description Attempts to load the cart from LocalStorage on initialization.
   * @note Carts stored by older versions (with `expiresAt` / `reservedAt`) load the same way.
   */
  private loadCart(): void {
    try {
      const stored = localStorage.getItem(this.CART_STORAGE_KEY);
      if (stored) this.takeStored(stored);
    } catch { /* a blocked storage: the cart lives until the page is closed */ }
  }

  /**
   * @description Takes over a stored cart.
   * @param stored Its JSON, null = the cart was emptied.
   */
  private takeStored(stored: string | null): void {
    try {
      const cart = stored ? JSON.parse(stored) : null;
      this.cartSignal.set({ items: Array.isArray(cart?.items) ? cart.items : [], createdAt: cart?.createdAt ?? Date.now(), currency: cart?.currency ?? 'EUR', lang: cart?.lang });
    } catch (e) {
      console.error('Error loading cart from storage:', e);
    }
  }

  private saveCart(cart: Cart): void {
    try {
      localStorage.setItem(this.CART_STORAGE_KEY, JSON.stringify(cart));
    } catch { /* a blocked or full storage: the cart lives until the page is closed */ }
  }

  /**
   * @description Most pieces of an item that can be ordered: what is in stock, at most the limit of the shop.
   * @param stock Pieces in stock.
   */
  limitOf(stock: number): number {
    return Math.min(stock, this.currencies.maxPerItem() ?? stock);
  }

  /**
   * @description Adds a product to the cart or increments quantity if already present.
   * @param product The base product object.
   * @param variant Optional specific variant selected.
   * @param quantity Quantity to add.
   * @returns Pieces really added - fewer when there are not so many in stock or the shop limits them.
   */
  addItem(product: any, variant: any | null, quantity: number = 1): number {
    const itemId = this.generateItemId(product.id, variant?.id);
    const existingItem = this.cartItems().find(i => i.id === itemId);

    // A variant without its own price has the price of its product.
    const activePrices = variant?.prices ?? product.prices;
    const unitPrice = activePrices ? activePrices['price_with_vat'] : 0;
    const currency = activePrices?.currency ?? this.currency();
    const vatRate = activePrices ? activePrices['vat_rate'] : (variant?.vat_rate || product.vat_rate || 21);

    if (unitPrice <= 0) {
      console.error('Critical Error: Product cannot be added without a valid price.', { product, variant });
      return 0;
    }

    const variantName = variant ? variant.variant_name : null;
    const stockQuantity = variant ? (variant.stock_quantity ?? 2) : (product.stock_quantity ?? 2);

    const productImage = variant?.images?.[0]?.url ||
                         product.images?.find((img: any) => img.is_primary)?.url ||
                         product.images?.[0]?.url ||
                         'assets/images/placeholder-product.png';

    if (existingItem) {
      // The stock of now, the cart may be older.
      this.cartSignal.update(cart => ({ ...cart, items: cart.items.map(item => (item.id === itemId ? { ...item, stock_quantity: stockQuantity, problem: undefined } : item)) }));
      const wanted = Math.min(existingItem.quantity + quantity, Math.max(existingItem.quantity, this.limitOf(stockQuantity)));
      this.updateItemQuantity(itemId, wanted);
      return wanted - existingItem.quantity;
    } else {
      const finalQty = Math.min(quantity, this.limitOf(stockQuantity));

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
      this.cartSignal.set({ ...cart, currency, lang: cart.items.length ? cart.lang : this.language(), items: [...cart.items, newItem] });
      if (other) this.reprice(); // one cart, one currency
      return finalQty;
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
        const finalQty = Math.min(quantity, this.limitOf(item.stock_quantity));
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

  /**
   * @description The opened cart gets the prices and the stock of now; pieces that are not in stock any more are taken off.
   * @returns What changed; [] also when the prices could not be loaded (the checkout checks them again).
   */
  refresh(): Observable<CartChange[]> {
    const before = this.cartItems();
    if (!before.length) return of([]);
    const currency = this.currency();
    return this.askPrices().pipe(
      map(quote => {
        this.applyPrices(quote.lines, quote.currency);
        const changes: CartChange[] = [];
        for (const old of before) {
          const item = this.cartItems().find(other => other.id === old.id);
          if (!item) continue;
          const tell = (kind: CartChange['kind'], from: number, to: number) => changes.push({ name: [item.product_name, item.variant_name].filter(Boolean).join(' – '), kind, from, to });
          if (item.problem) {
            if (item.problem !== old.problem) tell(item.problem, old.quantity, 0);
            continue;
          }
          if (currency === quote.currency && !item.not_in_currency && !old.not_in_currency && Math.round(old.unit_price * 100) !== Math.round(item.unit_price * 100)) tell('price', old.unit_price, item.unit_price);
          const most = this.limitOf(item.stock_quantity);
          if (item.quantity > most) {
            tell('fewer', item.quantity, most);
            this.updateItemQuantity(item.id, most);
          }
        }
        return changes;
      }),
      catchError(error => {
        console.error('Error loading the prices of the cart:', error);
        return of([]);
      })
    );
  }

  /** @description Price of the cart in the current currency. */
  private askPrices(): Observable<CartQuote> {
    const items = this.cartItems().map(item => ({ product_id: Number(item.product_id), product_variant_id: item.product_variant_id ? Number(item.product_variant_id) : null, quantity: Number(item.quantity) }));
    return this.shop.getQuote({ items, currency: this.currencies.current() });
  }

  /** @description Asks the API for the prices of the cart in the current currency. */
  private reprice(): void {
    this.askPrices().subscribe({
      next: quote => this.applyPrices(quote.lines, quote.currency),
      error: error => console.error('Error loading the prices of the cart:', error)
    });
  }

  /**
   * @description Puts the prices of now into the cart (the checkout asks for them). Lines without an
   *   answer stay as they are, goods that cannot be ordered are marked.
   * @param prices Current prices of the products / variants.
   * @param currency Their currency.
   */
  applyPrices(prices: CurrentPrice[], currency: string): void {
    const cart = this.cartSignal();
    const items = cart.items.map(item => {
      const price = prices.find(p => Number(p.product_id) === Number(item.product_id) && Number(p.product_variant_id ?? 0) === Number(item.product_variant_id ?? 0));
      if (!price) return item;
      if (price.problem === 'unavailable') return { ...item, problem: 'unavailable' as const };
      return {
        ...item, problem: price.available === 0 ? 'sold_out' as const : undefined, product_name: price.product_name ?? item.product_name, variant_name: price.variant_name ?? item.variant_name, stock_quantity: price.available ?? item.stock_quantity, unit_price: price.unit_price, vat_rate: price.vat_rate, total_price: price.unit_price * item.quantity, not_in_currency: price.problem === 'no_price'
      };
    });
    this.cartSignal.set({ ...cart, currency, lang: this.language(), items });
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
   * @description Puts a removed item back where it was (nothing when it is in the cart again).
   * @param item The removed item.
   * @param index Its place.
   */
  restoreItem(item: CartItem, index: number): void {
    const cart = this.cartSignal();
    if (cart.items.some(other => other.id === item.id)) return;
    this.cartSignal.set({ ...cart, items: [...cart.items.slice(0, index), item, ...cart.items.slice(index)] });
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
    try {
      localStorage.removeItem(this.CART_STORAGE_KEY);
    } catch { /* a blocked storage has nothing to remove */ }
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
