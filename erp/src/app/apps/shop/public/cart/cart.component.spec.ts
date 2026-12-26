/**
 * @file cart.component.spec.ts
 * @path src/app/apps/shop/public/cart/cart.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of CartComponent: quantity buttons (min 1, stock cap, unknown item), removal
 *   with a way back, net total, checkout navigation and the EUR price format; renders the items.
 * @dependencies
 * - createPublicPageContext (public area of the e-shop); real CartService (localStorage cleared).
 */

import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync, tick } from '@angular/core/testing';
import { Router } from '@angular/router';
import { of, throwError } from 'rxjs';

import { CartComponent } from './cart.component';
import { CurrencyService } from '../components/services/currency.service';
import { ShopPublicService } from '../components/services/public-data.service';
import { CartChange, CartService } from '../components/services/cart.service';
import { PublicPageContext, createPublicPageContext } from '../../../../../testing/public-test-helpers';
import { SHOP_PUBLIC_AREA } from '../shop-public.routes';

describe('CartComponent', () => {
  let ctx: PublicPageContext;
  let fixture: ComponentFixture<CartComponent>;
  let page: CartComponent;
  let cart: CartService;

  /** What the refresh of the cart finds. */
  let changes: CartChange[] = [];

  /** Creates the page with a cart of one mug (12.10 EUR incl. 21 % VAT, stock 3, quantity 2). */
  function create(): void {
    localStorage.removeItem('shop_cart');
    ctx = createPublicPageContext({ area: SHOP_PUBLIC_AREA, translations: { cart: { total_label: 'Total with VAT', total_label_no_vat: 'Total only', removed_text: 'Removed: {name}', removed_undo: 'Undo', changed_price: '{name}: {from} -> {to}', changed_fewer: '{name}: {to} left', blocked: 'Remove it' } } });
    TestBed.configureTestingModule({ imports: [CartComponent], providers: [...ctx.providers] });
    cart = TestBed.inject(CartService);
    cart.addItem({ id: 1, name: 'Mug', slug: 'mug', stock_quantity: 3, prices: { price_with_vat: 12.1, price_without_vat: 10, vat_rate: 21 } }, null, 2);
    spyOn(cart, 'refresh').and.returnValue(of(changes));
    fixture = TestBed.createComponent(CartComponent);
    page = fixture.componentInstance;
    fixture.detectChanges();
  }
  afterEach(() => localStorage.removeItem('shop_cart'));

  /**
   * @description Links of the reminder e-mail; the secret leaves the address of the page.
   * @input `#forget=` with a cart; `#confirm=` that works and that does not; `#reminder=` with a cart; with an empty one: a mug, a cup without its variant, goods that are gone; a link that does not work.
   * @output the address deleted; both said; the present cart stays; only the mug is back; the cart stays empty with the text.
   */
  it('opens the links of the reminder', () => {
    const secret = 'a'.repeat(40);
    const mug = { id: 1, name: 'Mug', slug: 'mug', stock_quantity: 3, prices: { price_with_vat: 12.1, vat_rate: 21 } };
    create();
    const shop = TestBed.inject(ShopPublicService);
    const forget = spyOn(shop, 'forgetReminder').and.returnValue(of(undefined));
    const load = spyOn(shop, 'getReminderCart').and.returnValue(of([{ product_id: 1, product_variant_id: null, quantity: 2 }, { product_id: 2, product_variant_id: 9, quantity: 1 }, { product_id: 3, product_variant_id: null, quantity: 1 }]));
    spyOn(shop, 'getProductDetail').and.callFake((id: any) => (id === 3 ? throwError(() => ({ status: 404 })) : of({ ...mug, id, variants: [] })));
    const hash = spyOnProperty(page as any, 'location').and.returnValue({ hash: `#forget=${secret}`, pathname: globalThis.location.pathname, search: globalThis.location.search });
    const replace = spyOn(globalThis.history, 'replaceState');
    (page as any).openLink();
    expect(forget).toHaveBeenCalledOnceWith(secret);
    expect([page.linkNotice(), replace.calls.count()]).toEqual(['forgotten', 1]);

    const confirm = spyOn(shop, 'confirmReminder').and.returnValue(of(true));
    hash.and.returnValue({ hash: `#confirm=${secret}`, pathname: '/', search: '' });
    (page as any).openLink();
    expect([confirm.calls.mostRecent().args[0], page.linkNotice()]).toEqual([secret, 'confirmed']);
    confirm.and.returnValue(of(false));
    (page as any).openLink();
    expect(page.linkNotice()).toBe('expired');

    hash.and.returnValue({ hash: `#reminder=${secret}`, pathname: '/', search: '' });
    (page as any).openLink();
    expect(load).not.toHaveBeenCalled();
    cart.removeItem('1_novariant');
    (page as any).openLink();
    expect(cart.cartItems().map(item => [item.product_id, item.quantity])).toEqual([[1, 2]]);
    expect(page.linkNotice()).toBe('back');
    cart.removeItem('1_novariant');
    load.and.returnValue(of([]));
    (page as any).openLink();
    expect(page.linkNotice()).toBe('gone');
  });

  /**
   * @description A seller who is no VAT payer: no row without VAT and the total does not speak about VAT.
   * @input withVat false; the texts with and without VAT.
   * @output "Total" only.
   */
  it('shows no VAT of a seller without VAT', () => {
    create();
    const texts = () => fixture.nativeElement.querySelector('.cart-summary-card').textContent;
    TestBed.inject(CurrencyService).withVat.set(true);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.tax-value')).not.toBeNull();
    TestBed.inject(CurrencyService).withVat.set(false);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.tax-value')).toBeNull();
    expect(texts()).toContain('Total only');
  });

  /**
   * @description Items rendered; + up to stock, − down to 1; unknown id ignored quietly (no
   *   debug output in the customer's console); net total.
   * @input increase ×2 (stock 3); decrease ×3; increase 'missing'.
   * @output 3 + max reached; 1 (not 0); no console output, quantity unchanged; total 12.10 → net 10.
   */
  it('changes quantities within the stock', fakeAsync(() => {
    create();
    expect(ctx.localization.setModule).toHaveBeenCalledWith('shop');
    expect(fixture.nativeElement.textContent).toContain('Mug');
    page.increaseQuantity('1_novariant');
    page.increaseQuantity('1_novariant');
    expect(cart.cartItems()[0].quantity).toBe(3);
    expect(page.isMaxStockReached(cart.cartItems()[0])).toBeTrue();
    expect(page.isMaxStockReached(null as any)).toBeFalse();

    page.decreaseQuantity('1_novariant');
    page.decreaseQuantity('1_novariant');
    page.decreaseQuantity('1_novariant');
    page.decreaseQuantity('missing');
    expect(cart.cartItems()[0].quantity).toBe(1);
    spyOn(console, 'error');
    page.increaseQuantity('missing');
    expect(console.error).not.toHaveBeenCalled();
    expect(cart.cartItems()[0].quantity).toBe(1);
    expect(page.totalPriceWithoutTax()).toBeCloseTo(10, 5);
    discardPeriodicTasks();
  }));

  /**
   * @description An item is removed at once and can be put back; the focus goes to the offer; checkout navigation; price format.
   * @input remove the mug; put it back; remove an unknown one; proceedToCheckout(); formatPrice(1234.5).
   * @output an empty cart with 'Removed: Mug' and the focused button; the mug again, no offer; navigate(['/shop/checkout']); '1 234,50 €'.
   */
  it('removes items with a way back and goes to checkout', fakeAsync(() => {
    create();
    page.removeItem('missing');
    expect(page.removed()).toBeNull();
    page.removeItem('1_novariant');
    fixture.detectChanges();
    tick();
    expect(cart.cartCount()).toBe(0);
    expect(fixture.nativeElement.querySelector('.cart-removed').textContent).toContain('Removed: Mug');
    expect(document.activeElement!.textContent).toBe('Undo');
    page.undoRemove();
    fixture.detectChanges();
    expect([cart.cartItems()[0].quantity, page.removed()]).toEqual([2, null]);
    page.undoRemove();
    expect(cart.cartCount()).toBe(1);

    const router = TestBed.inject(Router);
    spyOn(router, 'navigate').and.resolveTo(true);
    page.proceedToCheckout();
    expect(router.navigate).toHaveBeenCalledWith(['/shop/checkout']);
    expect(page.formatPrice(1234.5).replace(/\s/g, ' ')).toBe('1 234,50 €');
    discardPeriodicTasks();
  }));

  /**
   * @description The changes since the last visit are listed; goods that cannot be ordered stop the way to the checkout.
   * @input A dearer mug and fewer pieces; the mug sold out.
   * @output both sentences; the button disabled with the reason.
   */
  it('tells what changed', fakeAsync(() => {
    changes = [{ name: 'Mug', kind: 'price', from: 3, to: 12 }, { name: 'Cup', kind: 'fewer', from: 5, to: 2 }];
    create();
    changes = [];
    const texts = [...fixture.nativeElement.querySelectorAll('.cart-changes li')].map((li: any) => li.textContent.replace(/\s/g, ' '));
    expect(texts).toEqual(['Mug: 3,00 € -> 12,00 €', 'Cup: 2 left']);
    const button = () => fixture.nativeElement.querySelector('.cart-actions button') as HTMLButtonElement;
    expect(button().disabled).toBeFalse();
    cart.applyPrices([{ product_id: 1, product_variant_id: null, unit_price: 12.1, price_without_vat: 10, vat_rate: 21, available: 0 }], 'EUR');
    fixture.detectChanges();
    expect(button().disabled).toBeTrue();
    expect(fixture.nativeElement.querySelector('#cart-blocked').textContent).toContain('Remove it');
    discardPeriodicTasks();
  }));
});
