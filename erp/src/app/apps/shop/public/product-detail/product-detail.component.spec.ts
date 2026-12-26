/**
 * @file product-detail.component.spec.ts
 * @path src/app/apps/shop/public/product-detail/product-detail.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ProductDetailComponent: product loaded by the route slug, images (variant /
 *   primary / first / placeholder), variants with own price and stock, quantity limits, adding to
 *   the cart (unavailable / over-stock alerts, "added" flash) and the in-cart state.
 * @dependencies
 * - createPublicPageContext; ShopPublicService spy; real CartService; ActivatedRoute paramMap Subject; AlertDialogService spied.
 */

import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync, tick } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, ParamMap, Router } from '@angular/router';
import { BehaviorSubject, of, throwError } from 'rxjs';

import { SeoService } from '../../../../shared/services/seo.service';
import { ProductDetailComponent } from './product-detail.component';
import { ShopPublicService } from '../components/services/public-data.service';
import { CurrencyService } from '../components/services/currency.service';
import { CartService } from '../components/services/cart.service';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { createPublicPageContext } from '../../../../../testing/public-test-helpers';

describe('ProductDetailComponent', () => {
  let fixture: ComponentFixture<ProductDetailComponent>;
  let page: ProductDetailComponent;
  let shop: jasmine.SpyObj<ShopPublicService>;
  let params$: BehaviorSubject<ParamMap>;
  let cart: CartService;
  let router: Router;
  const t = { not_in_currency: 'Not in this currency', errors: { unavailable: 'Sold out', max_stock: 'Max {count}', alert_title: 'Cannot add' } };
  const simple = { id: 1, name: 'Mug', slug: 'mug', stock_quantity: 2, prices: { price_with_vat: 12.1, price_without_vat: 10, vat_rate: 21 },
    images: [{ url: 'a.jpg' }, { url: 'p.jpg', is_primary: true }, { url: 'v.jpg', variant_id: 9 }] };
  const withVariants = { ...simple, id: 2, variants: [
    { id: 9, variant_name: 'Blue', stock_quantity: 0, prices: { price_with_vat: 20, price_without_vat: 16.5 }, images: [{ url: 'v.jpg' }] },
    { id: 10, variant_name: 'Red', stock_quantity: 5, prices: { price_with_vat: 22 }, images: [] }
  ] };

  /** Creates the page; the route starts with slug 'mug'. */
  function create(detail: any = simple): void {
    localStorage.removeItem('shop_cart');
    shop = jasmine.createSpyObj('ShopPublicService', ['getProductDetail', 'productFileUrl', 'getReviews']);
    shop.getReviews.and.returnValue(of({ reviews: [], more: false }));
    shop.productFileUrl.and.callFake((product: number, file: number) => `files/${product}/${file}`);
    shop.getProductDetail.and.callFake(() => (typeof detail === 'function' ? detail() : of(detail)));
    params$ = new BehaviorSubject(convertToParamMap({ slugOrId: 'mug' }));
    const ctx = createPublicPageContext({ translations: { product_detail: t, product_card: {} } });
    TestBed.configureTestingModule({
      imports: [ProductDetailComponent],
      providers: [...ctx.providers, { provide: ShopPublicService, useValue: shop }, { provide: ActivatedRoute, useValue: { paramMap: params$ } }]
    });
    router = TestBed.inject(Router);
    if (!jasmine.isSpy(router.navigate)) spyOn(router, 'navigate').and.resolveTo(true);
    cart = TestBed.inject(CartService);
    fixture = TestBed.createComponent(ProductDetailComponent);
    page = fixture.componentInstance;
    fixture.detectChanges();
  }
  afterEach(() => localStorage.removeItem('shop_cart'));

  /**
   * @description Simple product: primary image active, general images without variant images,
   *   prices, stock; a route without slug is ignored; detail of another slug on change.
   * @input slug 'mug'; paramMap without slug; slug 'cup'.
   * @output activeImage p.jpg; generalImages a, p; 12.1 / 10; stock 2; second request 'cup'.
   */
  it('loads a simple product', fakeAsync(() => {
    create();
    expect(shop.getProductDetail).toHaveBeenCalledWith('mug');
    expect(page.activeImage()).toBe('p.jpg');
    expect(page.generalImages().map((i: any) => i.url)).toEqual(['a.jpg', 'p.jpg']);
    expect([page.currentPrice(), page.priceWithoutVat(), page.currentStock(), page.isAvailable()]).toEqual([12.1, 10, 2, true]);
    expect(page.isLoading()).toBeFalse();
    page.setActiveImage('a.jpg');
    expect(page.activeImage()).toBe('a.jpg');

    params$.next(convertToParamMap({}));
    params$.next(convertToParamMap({ slugOrId: 'cup' }));
    expect(shop.getProductDetail.calls.allArgs()).toEqual([['mug'], ['cup']]);
    discardPeriodicTasks();
  }));

  /**
   * @description An address the product had before (or its number) turns into the present one without loading the product twice.
   * @input slug 'mug' of the route; the API answers with 'red-mug'; the route follows.
   * @output One navigation that replaces the address; one request.
   */
  it('moves to the present address', fakeAsync(() => {
    create({ ...simple, slug: 'red-mug' });
    expect(router.navigate).toHaveBeenCalledOnceWith(['/shop/products', 'red-mug'], { replaceUrl: true, queryParamsHandling: 'preserve', preserveFragment: true });
    params$.next(convertToParamMap({ slugOrId: 'red-mug' }));
    expect(shop.getProductDetail).toHaveBeenCalledTimes(1);
    discardPeriodicTasks();
  }));

  /**
   * @description Parameters, files, reviews and related goods are shown only when the goods have some.
   * @input Goods without them; with two parameters, a file of 1.2 MB, one related product and reviews.
   * @output No section; a list, a link with the type and the size, a card of the catalogue, the average with the section of the reviews.
   */
  it('shows parameters, files, reviews and related goods', fakeAsync(() => {
    create();
    const all = (selector: string) => [...fixture.nativeElement.querySelectorAll(selector)] as HTMLElement[];
    expect(all('.product-parameters, .product-files, .product-related').length).toBe(0);
    TestBed.resetTestingModule();
    create({ ...simple, parameters: [{ name: 'Material', value: 'cotton' }, { name: 'Size', value: '1 l' }], downloads: [{ id: 7, name: 'Care', type: 'pdf', size: 1258291 }], related: [{ id: 5, name: 'Cup', slug: 'cup', prices: {} }], reviews: { average: 4, count: 3 } });
    expect(all('.product-parameters dt').map(e => e.textContent)).toEqual(['Material', 'Size']);
    expect(all('.product-files a')[0].getAttribute('href')).toBe('files/1/7');
    expect(all('.product-files span')[0].textContent).toMatch(/PDF, 1[.,]2 MB/);
    expect(all('.product-related app-product-builder').length).toBe(1);
    expect(all('.product-rating')[0].textContent).toContain('4');
    expect(all('app-product-reviews').length).toBe(1);
    discardPeriodicTasks();
  }));

  /**
   * @description Images without primary → first; none → placeholder; failed load logged.
   * @input images [first]; images []; request error.
   * @output first.jpg; placeholder; isLoading false + console.error.
   */
  it('falls back for images and failed loads', fakeAsync(() => {
    create({ ...simple, images: [{ url: 'first.jpg' }] });
    expect(page.activeImage()).toBe('first.jpg');
    TestBed.resetTestingModule();
    create({ ...simple, images: undefined, prices: undefined, stock_quantity: undefined });
    expect(page.activeImage()).toBe('assets/images/placeholder-product.png');
    expect([page.currentPrice(), page.priceWithoutVat(), page.currentStock()]).toEqual([0, 0, 0]);
    TestBed.resetTestingModule();
    spyOn(console, 'error');
    create(() => throwError(() => new Error('404')));
    expect(page.isLoading()).toBeFalse();
    expect(console.error).toHaveBeenCalled();
    discardPeriodicTasks();
  }));

  /**
   * @description Variants: the sold out one chosen by hand (own image / price / stock), switching via the
   *   select (unknown id ignored), variant without images → product primary image; prices.
   * @input Product with Blue (stock 0) and Red; change to 10; change to 99.
   * @output Blue, v.jpg, 20 / 16.5, unavailable; Red, p.jpg, 22, stock 5; still Red; getVariantPrice.
   */
  it('selects variants', fakeAsync(() => {
    create(withVariants);
    page.onVariantChange({ target: { value: '9' } } as any);
    expect(page.selectedVariant().variant_name).toBe('Blue');
    expect([page.activeImage(), page.currentPrice(), page.priceWithoutVat(), page.isAvailable()]).toEqual(['v.jpg', 20, 16.5, false]);
    expect(page.variantImages().length).toBe(1);

    page.onVariantChange({ target: { value: '10' } } as any);
    expect([page.selectedVariant().variant_name, page.activeImage(), page.currentPrice(), page.currentStock()]).toEqual(['Red', 'p.jpg', 22, 5]);
    page.onVariantChange({ target: { value: '99' } } as any);
    expect(page.selectedVariant().id).toBe(10);
    expect(page.getVariantPrice(withVariants.variants[1]).replace(/\s/g, ' ')).toBe('22,00 €');
    expect(page.getVariantPrice({}).replace(/\s/g, ' ')).toBe('12,10 €'); // the price of the product
    discardPeriodicTasks();
  }));

  /**
   * @description Quantity between 1 and the stock; a smaller stock after a variant switch
   *   lowers the selected quantity.
   * @input Red (stock 5): increase ×6; decrease ×6; switch to a variant with stock 2 at quantity 5.
   * @output 5; 1; 2.
   */
  it('keeps the quantity within the stock', fakeAsync(() => {
    create(withVariants);
    page.onVariantChange({ target: { value: '10' } } as any);
    for (let i = 0; i < 6; i++) page.increaseQuantity();
    expect(page.selectedQuantity()).toBe(5);
    for (let i = 0; i < 6; i++) page.decreaseQuantity();
    expect(page.selectedQuantity()).toBe(1);

    for (let i = 0; i < 4; i++) page.increaseQuantity();
    page.selectVariant({ id: 11, stock_quantity: 2, prices: { price_with_vat: 5 }, images: [] });
    fixture.detectChanges();
    expect(page.selectedQuantity()).toBe(2);
    discardPeriodicTasks();
  }));

  /**
   * @description Add to cart: unavailable and over-stock messages in the app's alert dialog (was the
   *   native window.alert, finding #45), success adds the item, flashes "added" for 2 s and marks the
   *   item as in the cart.
   * @input Blue (stock 0) add; Red with quantity 7 forced, twice; an empty cart and Red quantity 2 add.
   * @output dialog ('Cannot add', 'Sold out'); ('Cannot add', 'Max 5') with 5 pieces in the cart, both times; no window.alert; cart item '2_10' ×2,
   *   addedToCart true → false, isInCart.
   */
  it('adds the selection to the cart', fakeAsync(() => {
    create(withVariants);
    page.onVariantChange({ target: { value: '9' } } as any);
    const nativeAlert = spyOn(window, 'alert');
    const alertSpy = spyOn(TestBed.inject(AlertDialogService), 'open');
    page.addToCart();
    expect(alertSpy).toHaveBeenCalledWith('Cannot add', 'Sold out', 'warning');

    page.onVariantChange({ target: { value: '10' } } as any);
    expect(page.isInCart()).toBeFalse();
    page.selectedQuantity.set(7);
    page.addToCart();
    expect(alertSpy).toHaveBeenCalledWith('Cannot add', 'Max 5', 'warning');
    expect(cart.cartItems()[0].quantity).toBe(5);
    alertSpy.calls.reset();
    page.addToCart();
    expect([alertSpy.calls.count(), cart.cartItems()[0].quantity]).toEqual([1, 5]);
    cart.clear();
    page.addedToCart.set(false);
    expect(nativeAlert).not.toHaveBeenCalled();

    page.selectedQuantity.set(2);
    page.addToCart();
    expect(cart.cartItems().map(i => [i.id, i.quantity])).toEqual([['2_10', 2]]);
    expect(page.addedToCart()).toBeTrue();
    expect(page.isInCart()).toBeTrue();
    expect(page.currentCartItemId()).toBe('2_10');
    tick(2000);
    expect(page.addedToCart()).toBeFalse();
    page.product.set(null);
    expect(page.currentCartItemId()).toBe('');
    discardPeriodicTasks();
  }));

  /**
   * @description Another currency loads the same product with its prices and keeps the chosen variant; goods without
   *   a price in it say so and cannot be bought.
   * @input Red chosen; CZK with prices; then a product without prices.
   * @output request for the id 2, still Red; prices null, not available, the text of the page.
   */
  it('follows the currency', fakeAsync(() => {
    let detail: any = withVariants;
    create(() => of(detail));
    page.onVariantChange({ target: { value: '10' } } as any);
    TestBed.inject(CurrencyService).chosen.set('CZK');
    fixture.detectChanges();
    expect(shop.getProductDetail.calls.mostRecent().args).toEqual(['2']);
    expect(page.selectedVariant().variant_name).toBe('Red');
    detail = { ...simple, prices: null };
    TestBed.inject(CurrencyService).chosen.set('PLN');
    fixture.detectChanges();
    expect([page.prices(), page.isAvailable()]).toEqual([null, false]);
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('Not in this currency');
    discardPeriodicTasks();
  }));

  /**
   * @description Safety data of the goods: the manufacturer, the responsible person in the EU, the type and the warnings; none = no section.
   * @input a product with all of them; one without them
   * @output four labels, links of an e-mail and of a page; no section
   */
  it('shows the safety data', fakeAsync(() => {
    create();
    const section = () => fixture.nativeElement.querySelector('.product-safety') as HTMLElement | null;
    page.product.update((p: any) => ({ ...p, model_type: 'L-100', safety_info: 'Not for children', manufacturer: {
      name: 'Lamp Works', address: 'London', contact: 'https://lamps.example', eu_person_name: 'Dovoz', eu_person_address: 'Praha', eu_person_contact: 'info@dovoz.cz' } }));
    fixture.detectChanges();
    expect(section()!.querySelectorAll('dt').length).toBe(4);
    expect([...section()!.querySelectorAll('a')].map(a => a.getAttribute('href'))).toEqual(['https://lamps.example', 'mailto:info@dovoz.cz']);
    expect(section()!.textContent).toContain('Not for children');
    page.product.update((p: any) => ({ ...p, model_type: null, safety_info: null, manufacturer: null }));
    fixture.detectChanges();
    expect(section()).toBeNull();
    discardPeriodicTasks();
  }));

  /**
   * @description The thumbnails are buttons with names: a keyboard and a screen reader can change the image.
   * @input  the simple product (two general images); the first thumbnail pressed
   * @output two buttons named with the order, the pressed one marked; the description of the shown image
   */
  it('has thumbnails for a keyboard', fakeAsync(() => {
    create();
    const thumbs = () => [...fixture.nativeElement.querySelectorAll('button.thumb-item')] as HTMLButtonElement[];
    expect(thumbs().map(b => b.getAttribute('aria-label'))).toEqual(['Mug 1', 'Mug 2']);
    thumbs()[0].click();
    fixture.detectChanges();
    expect(thumbs().map(b => b.getAttribute('aria-pressed'))).toEqual(['true', 'false']);
    expect(page.activeAlt()).toBe('Mug');
    discardPeriodicTasks();
  }));

  /**
   * @description Goods that are not offered any more and a failed request end with their own text, not with endless loading.
   * @input 404; then 500 and the button; the goods arrive
   * @output a link to the catalogue and noindex; a button; the product
   */
  it('says that the goods are not there', fakeAsync(() => {
    spyOn(console, 'error');
    const seo = spyOn(SeoService.prototype, 'describePage');
    let answer: any = throwError(() => ({ status: 404 }));
    create(() => answer);
    expect(page.problem()).toBe('not_found');
    expect(fixture.nativeElement.querySelector('a.btn-view-cart').getAttribute('href')).toBe('/shop/catalog');
    expect(seo.calls.mostRecent().args[0]).toEqual(jasmine.objectContaining({ path: '/shop/products/mug', noindex: true }));
    answer = throwError(() => ({ status: 500 }));
    page.retry();
    fixture.detectChanges();
    expect(page.problem()).toBe('failed');
    answer = of(simple);
    fixture.nativeElement.querySelector('.btn-inline').click();
    fixture.detectChanges();
    expect([page.problem(), page.product().name]).toEqual([null, 'Mug']);
    discardPeriodicTasks();
  }));

  /**
   * @description Opens with the first variant that can be bought and tells the search engines the product with its prices.
   * @input variants Blue (sold out, 20) and Red (5 pcs, 22)
   * @output Red chosen; the sold out one marked; schema.org Product with the range of prices
   */
  it('starts with goods in stock and describes them', fakeAsync(() => {
    const seo = spyOn(SeoService.prototype, 'describePage');
    create(withVariants);
    expect(page.selectedVariant().variant_name).toBe('Red');
    expect(fixture.nativeElement.querySelector('#variantSelect').value).toBe('10');
    const data = seo.calls.mostRecent().args[0]!;
    expect([data.path, data.title, data.jsonLd!['@type']]).toEqual(['/shop/products/mug', 'Mug', 'Product']);
    expect(data.jsonLd!['offers']).toEqual(jasmine.objectContaining({ '@type': 'AggregateOffer', lowPrice: 20, highPrice: 22, availability: 'https://schema.org/InStock' }));
    discardPeriodicTasks();
  }));

  /**
   * @description Variants with the same attributes are chosen by them; what is not in stock with the other choice is marked, what is not made leads to
   *   another variant. Variants without attributes keep the list.
   * @input Size S / M, colour red / blue: S red (stock 1), M red (0), M blue (2); choose M, blue, then S; variants without attributes.
   * @output two groups; M red chosen and shown as sold out; M blue; S red (S blue is not made); no groups.
   */
  it('chooses the variant by its attributes', fakeAsync(() => {
    const variant = (id: number, size: [number, string], colour: [number, string], stock_quantity: number) => ({ id, variant_name: `${size[1]} ${colour[1]}`, stock_quantity, prices: { price_with_vat: 20 }, images: [],
      options: [{ attribute_id: 1, attribute: 'Size', value_id: size[0], value: size[1] }, { attribute_id: 2, attribute: 'Colour', value_id: colour[0], value: colour[1] }] });
    const [s, m, red, blue]: [number, string][] = [[1, 'S'], [2, 'M'], [3, 'Red'], [4, 'Blue']];
    create({ ...simple, variants: [variant(20, s, red, 1), variant(21, m, red, 0), variant(22, m, blue, 2)] });
    expect(page.choices().map(a => [a.name, a.values.map(v => v.name)])).toEqual([['Size', ['S', 'M']], ['Colour', ['Red', 'Blue']]]);
    expect(fixture.nativeElement.querySelectorAll('.variant-choice input').length).toBe(4);
    expect([page.isOffered(1, 2), page.isOffered(2, 4)]).toEqual([false, false]);
    page.chooseValue(1, 2);
    expect([page.selectedVariant().id, page.isAvailable(), page.hasValue(2)]).toEqual([21, false, true]);
    page.chooseValue(2, 4);
    expect(page.selectedVariant().id).toBe(22);
    page.chooseValue(1, 1);
    expect(page.selectedVariant().id).toBe(20);
    fixture.destroy();
    TestBed.resetTestingModule();
    create(withVariants);
    expect(page.choices()).toEqual([]);
    expect(fixture.nativeElement.querySelector('#variantSelect')).not.toBeNull();
    discardPeriodicTasks();
  }));

  /**
   * @description The price of a unit follows the chosen package; without the contents nothing is shown.
   * @input 100 ml of 250 ml for 12.1; variants 500 ml for 20 and without contents for 22; a product without a unit.
   * @output 4,84 € per 100 ml; 4,00 €; 8,80 €; ''
   */
  it('shows the price of a unit', fakeAsync(() => {
    const priceOf = () => page.unitText().replace(/[^\d,]/g, '');
    const text = (fixtureProduct: any) => { fixture?.destroy(); TestBed.resetTestingModule(); create(fixtureProduct); ((page as any).localizationService.getText as jasmine.Spy).and.callFake((key: string) => (key === 'units.price' ? '{price}/{unit}' : '')); };
    text({ ...simple, unit_code: '100ml', unit_quantity: 250 });
    expect(priceOf()).toBe('4,84');
    text({ ...withVariants, unit_code: '100ml', unit_quantity: 250, variants: [{ ...withVariants.variants[0], stock_quantity: 1, unit_quantity: 500 }, withVariants.variants[1]] });
    expect(priceOf()).toBe('4,00');
    page.selectVariant(page.product().variants[1]);
    expect(priceOf()).toBe('8,80');
    text(simple);
    expect(page.unitText()).toBe('');
    discardPeriodicTasks();
  }));

  /**
   * @description Stores with the pickup say whether the chosen variant is there; sold out everywhere = nothing to say.
   * @input Two stores: Red in the first one only; Red, then Blue (sold out).
   * @output there true / false; no stores.
   */
  it('tells which stores have the goods', fakeAsync(() => {
    const store = (id: number, variants: number[]) => ({ id, name: `Store ${id}`, address: 'Street', opening_hours: null, in_stock: true, variants });
    create({ ...withVariants, pickup_stores: [store(1, [10]), store(2, [])] });
    page.selectedVariant.set(withVariants.variants[1]);
    fixture.detectChanges();
    expect(page.stores().map(item => item.there)).toEqual([true, false]);
    expect(fixture.nativeElement.querySelectorAll('.stores li').length).toBe(2);
    page.selectedVariant.set(withVariants.variants[0]);
    expect(page.stores()).toEqual([]);
    discardPeriodicTasks();
  }));
});
