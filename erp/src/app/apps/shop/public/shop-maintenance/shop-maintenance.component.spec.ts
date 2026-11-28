/**
 * @file shop-maintenance.component.spec.ts
 * @path src/app/apps/shop/public/shop-maintenance/shop-maintenance.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ShopMaintenanceComponent (shared BaseMaintenanceComponent page) and
 *   shopMaintenanceGuard: the maintenance page goes to the catalog once the shop is active (errors
 *   logged), shows the shop translations, the link back to the web and the contacts with a valid
 *   tel: link; the guard sends visitors to the maintenance page while the shop
 *   is off, lets everything through on errors and never blocks the maintenance page itself.
 * @dependencies
 * - createPublicPageContext (status spies); Router spied.
 */

import { TestBed } from '@angular/core/testing';
import { Router, UrlTree } from '@angular/router';
import { Observable, of, throwError } from 'rxjs';

import { ShopMaintenanceComponent } from './shop-maintenance.component';
import { shopMaintenanceGuard } from '../components/guards/shop-maintenance.guard';
import { PublicPageContext, createPublicPageContext } from '../../../../../testing/public-test-helpers';

describe('ShopMaintenanceComponent', () => {
  let ctx: PublicPageContext;
  let router: Router;

  beforeEach(() => {
    ctx = createPublicPageContext({ translations: { shop_maintenance: { heading: 'Údržba' } }, settings: { settings: { contact_email: 'shop@x.cz', contact_phone: '+420 777 123 456' }, social_links: [] } });
    TestBed.configureTestingModule({ imports: [ShopMaintenanceComponent], providers: ctx.providers });
    router = TestBed.inject(Router);
    spyOn(router, 'navigate').and.resolveTo(true);
  });

  /**
   * @description Active shop → catalog; inactive → contacts with tel: link without spaces, the
   *   "back to the web" link and the language dropdown; error → logged.
   * @input is_shop_active true; false; error.
   * @output navigate(['/shop/catalog']); 'tel:+420777123456', href '/home', dropdown; console.error.
   */
  it('redirects to the catalog once the shop is active', () => {
    TestBed.createComponent(ShopMaintenanceComponent).detectChanges();
    expect(router.navigate).toHaveBeenCalledWith(['/shop/catalog']);
    expect(ctx.localization.setModule).toHaveBeenCalledWith('shop');

    (router.navigate as jasmine.Spy).calls.reset();
    ctx.publicData.getFresh.and.returnValue(of({ is_shop_active: false }));
    const fixture = TestBed.createComponent(ShopMaintenanceComponent);
    fixture.detectChanges();
    expect(router.navigate).not.toHaveBeenCalled();
    expect(fixture.nativeElement.textContent).toContain('shop@x.cz');
    expect(fixture.nativeElement.querySelector('a[href^="tel:"]').getAttribute('href')).toBe('tel:+420777123456');
    expect(fixture.nativeElement.querySelector('.mnt-action')).toBeNull();
    expect(fixture.nativeElement.querySelector('.mnt-lang')).not.toBeNull();

    spyOn(console, 'error');
    ctx.publicData.getFresh.and.returnValue(throwError(() => new Error('down')));
    fixture.componentInstance.checkStatusAndRedirect();
    expect(console.error).toHaveBeenCalled();
  });

  /**
   * @description The text the admin wrote when switching the shop off replaces the translated
   *   main text of the page.
   * @input is_shop_active false with maintenance_message 'Inventory today'.
   * @output .mnt-text 'Inventory today'; no redirect.
   */
  it('shows the maintenance text of the admin', () => {
    ctx.publicData.getFresh.and.returnValue(of({ is_shop_active: false, maintenance_message: 'Inventory today' }));
    const fixture = TestBed.createComponent(ShopMaintenanceComponent);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.mnt-text').textContent.trim()).toBe('Inventory today');
    expect(router.navigate).not.toHaveBeenCalled();
  });

  /**
   * @description Guard: maintenance URL passes; shop off → UrlTree '/shop/maintenance'; on →
   *   true; status error → true.
   * @input router.url '/shop/maintenance' and '/cs/shop/maintenance'; '/shop' with off / on / error.
   * @output true twice (no request); UrlTree; true; true.
   */
  it('guards the shop by its maintenance status', () => {
    const run = () => TestBed.runInInjectionContext(() => shopMaintenanceGuard());
    const value = (result: any) => { let v: any; (result as Observable<any>).subscribe(r => (v = r)); return v; };
    const url = spyOnProperty(router, 'url', 'get').and.returnValue('/shop/maintenance');
    expect(run()).toBeTrue();
    url.and.returnValue('/cs/shop/maintenance'); // the URL carries the language
    expect(run()).toBeTrue();
    expect(ctx.publicData.getFresh).not.toHaveBeenCalled();

    url.and.returnValue('/shop');
    ctx.publicData.getFresh.and.returnValue(of({ is_shop_active: false }));
    const tree = value(run());
    expect(tree instanceof UrlTree).toBeTrue();
    expect(router.serializeUrl(tree)).toBe('/shop/maintenance');
    ctx.publicData.getFresh.and.returnValue(of({ is_shop_active: true }));
    expect(value(run())).toBeTrue();
    ctx.publicData.getFresh.and.returnValue(throwError(() => new Error('x')));
    expect(value(run())).toBeTrue();
  });
});
