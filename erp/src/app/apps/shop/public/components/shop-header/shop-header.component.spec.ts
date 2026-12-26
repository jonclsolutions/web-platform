/**
 * @file shop-header.component.spec.ts
 * @path src/app/apps/shop/public/components/shop-header/shop-header.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ShopHeaderComponent: shop module texts and site data, no language
 *   switcher (it is in the footer since 2026-11), scrolled state and opening the cart.
 * @dependencies
 * - createPublicPageContext (get spy answers the site config); real CartService.
 */

import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync } from '@angular/core/testing';
import { Router } from '@angular/router';
import { throwError } from 'rxjs';
import { of } from 'rxjs';

import { ShopHeaderComponent } from './shop-header.component';
import { PublicPageContext, createPublicPageContext } from '../../../../../../testing/public-test-helpers';

describe('ShopHeaderComponent', () => {
  let ctx: PublicPageContext;
  let fixture: ComponentFixture<ShopHeaderComponent>;
  let header: ShopHeaderComponent;

  /** Creates the header; `config` answers public/legal/config. */
  function create(config: any = of({ settings: { contact_phone: '+420 777 1', logo_path: 'l.svg' } })): void {
    localStorage.removeItem('shop_cart');
    ctx = createPublicPageContext({ translations: { header: { cart: 'Cart' } } });
    ctx.publicData.get.and.returnValue(config);
    TestBed.configureTestingModule({ imports: [ShopHeaderComponent], providers: ctx.providers });
    fixture = TestBed.createComponent(ShopHeaderComponent);
    header = fixture.componentInstance;
    fixture.detectChanges();
  }

  /**
   * @description Start: shop module, header texts, site settings, no language switcher (languages
   *   not loaded); missing header section → null; failing config is logged.
   * @input Default; translations without header; config error.
   * @output setModule('shop'); t {cart}; settings; no .custom-dropdown / select, fetchLanguages not
   *   called; t null; console.error.
   */
  it('loads texts and site data without a language switcher', fakeAsync(() => {
    create();
    expect(ctx.localization.setModule).toHaveBeenCalledWith('shop');
    expect(header.t).toEqual({ cart: 'Cart' });
    expect((fixture.nativeElement as HTMLElement).querySelector('.custom-dropdown, select')).toBeNull();
    expect(ctx.localization.fetchLanguages).not.toHaveBeenCalled();
    expect(header.siteSettings.logo_path).toBe('l.svg');
    ctx.setTranslations({});
    expect(header.t).toBeNull();
    fixture.destroy();

    TestBed.resetTestingModule();
    spyOn(console, 'error');
    create(throwError(() => new Error('x')));
    expect(console.error).toHaveBeenCalled();
    expect(header.siteSettings).toBeNull();
    discardPeriodicTasks();
  }));

  /**
   * @description Scrolled flag and the cart action; no currency switch any more (finding #43).
   * @input scrollY 30 / 0; openCart; render.
   * @output scrolled true / false; navigate cart; no CZK in the header.
   */
  it('handles scrolling and the cart', fakeAsync(() => {
    create();
    const scrollY = spyOnProperty(window, 'scrollY', 'get').and.returnValue(30);
    header.onWindowScroll();
    expect(header.isScrolled).toBeTrue();
    scrollY.and.returnValue(0);
    header.onWindowScroll();
    expect(header.isScrolled).toBeFalse();

    expect(fixture.nativeElement.textContent).not.toContain('CZK');
    expect((header as any).selectCurrency).toBeUndefined();
    const router = TestBed.inject(Router);
    spyOn(router, 'navigate').and.resolveTo(true);
    header.openCart();
    expect(router.navigate).toHaveBeenCalledWith(['/shop/cart']);
    fixture.destroy();
    discardPeriodicTasks();
  }));

  /**
   * @description Open finding #64: the phone link renders only with a phone.
   * @input Default settings (phone '+420 777 1'); settings without a phone.
   * @output tel:+4207771; then no tel: link.
   */
  it('shows the phone link only with a phone', fakeAsync(() => {
    create();
    expect(fixture.nativeElement.querySelector('a[href^="tel:"]')?.getAttribute('href')).toBe('tel:+4207771');
    fixture.destroy();
    TestBed.resetTestingModule();
    create(of({ settings: { contact_email: 'a@b.cz' } }));
    expect(fixture.nativeElement.querySelector('a[href^="tel:"]')).toBeNull();
    discardPeriodicTasks();
  }));

  /**
   * @description The choice of the currency is shown only when the shop offers more of them; the choice is remembered.
   * @input One currency; then EUR and CZK, CZK chosen in the select.
   * @output no select; two options, current CZK, stored in the browser.
   */
  it('offers the currencies of the shop', fakeAsync(() => {
    create();
    header.currencies.options.set(['EUR']);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('select')).toBeNull();
    header.currencies.options.set(['EUR', 'CZK']);
    fixture.componentRef.changeDetectorRef.markForCheck();
    fixture.detectChanges();
    const select: HTMLSelectElement = fixture.nativeElement.querySelector('select');
    expect([select.options.length, select.value]).toEqual([2, 'EUR']);
    select.value = 'CZK';
    select.dispatchEvent(new Event('change'));
    expect([header.currencies.current(), localStorage.getItem('shop_currency')]).toEqual(['CZK', 'CZK']);
    localStorage.removeItem('shop_currency');
    discardPeriodicTasks();
  }));

  /**
   * @description Search and main categories are on every page except the catalogue; the categories load when the menu opens, once for a language.
   * @input /shop/cart: menu opened twice; the text " mug "; the address of the catalogue.
   * @output one request, only the main category; navigation with the text; the row gone.
   */
  it('finds goods from every page', fakeAsync(() => {
    create();
    const router = TestBed.inject(Router);
    const get = spyOn((header as any).shop, 'getCategories').and.returnValue(of([{ id: 1, name: 'Mugs', slug: 'mugs' }, { id: 2, name: 'Tea mugs', slug: 'tea', parent_id: 1 }]));
    header.loadCategories(false);
    header.loadCategories(true);
    header.loadCategories(true);
    fixture.detectChanges();
    expect(get).toHaveBeenCalledTimes(1);
    expect(header.categories.map(c => c.name)).toEqual(['Mugs']);
    const navigate = jasmine.isSpy(router.navigate) ? router.navigate as jasmine.Spy : spyOn(router, 'navigate').and.resolveTo(true);
    const event = new Event('submit', { cancelable: true });
    header.search(event, ' mug ');
    expect(event.defaultPrevented).toBeTrue();
    expect(navigate).toHaveBeenCalledWith(['/shop/catalog'], { queryParams: { search: 'mug' } });
    expect(fixture.nativeElement.querySelector('.shop-find')).not.toBeNull();
    header.inCatalog = true;
    fixture.changeDetectorRef.markForCheck();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.shop-find')).toBeNull();
    discardPeriodicTasks();
  }));
});
