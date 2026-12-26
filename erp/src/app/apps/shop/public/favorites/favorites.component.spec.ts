/**
 * @file favorites.component.spec.ts
 * @path src/app/apps/shop/public/favorites/favorites.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of FavoritesComponent: the order of the list, goods taken off, goods that are gone, an empty list, a failure.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { FavoritesComponent } from './favorites.component';
import { FavoritesService } from '../components/services/favorites.service';
import { ShopPublicService } from '../components/services/public-data.service';
import { createPublicPageContext } from '../../../../../testing/public-test-helpers';

describe('FavoritesComponent', () => {
  let fixture: ComponentFixture<FavoritesComponent>;
  let shop: jasmine.SpyObj<ShopPublicService>;
  const text = () => fixture.nativeElement.textContent as string;

  /** Opens the page with stored favourites. */
  function open(ids: number[], answer: any = of({ data: [{ id: 1, name: 'Mug', prices: {} }, { id: 2, name: 'Cup', prices: {} }] })): void {
    localStorage.setItem('shop_favorites', JSON.stringify(ids));
    shop = jasmine.createSpyObj('ShopPublicService', ['getProducts']);
    shop.getProducts.and.returnValue(answer);
    const ctx = createPublicPageContext({ translations: { favorites: { empty: 'Nothing yet', gone: 'Gone: {count}', load_failed: 'Failed' }, product_card: {} } });
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({ imports: [FavoritesComponent], providers: [...ctx.providers, { provide: ShopPublicService, useValue: shop }] });
    fixture = TestBed.createComponent(FavoritesComponent);
    fixture.detectChanges();
  }
  afterEach(() => localStorage.removeItem('shop_favorites'));

  /** @description The goods are in the order they were added; a heart takes them off without loading. @input 2, 9, 1 with 9 not offered; 2 taken off; the gone one forgotten @output Cup, Mug, one gone; Mug; only 1 stays */
  it('shows the goods in their order', () => {
    open([2, 9, 1]);
    expect(shop.getProducts).toHaveBeenCalledOnceWith({ ids: '2,9,1', per_page: 3 });
    expect(fixture.componentInstance.goods().map(product => product.name)).toEqual(['Cup', 'Mug']);
    expect(text()).toContain('Gone: 1');
    TestBed.inject(FavoritesService).toggle(2);
    expect(fixture.componentInstance.goods().length).toBe(1);
    fixture.componentInstance.forgetGone();
    expect(TestBed.inject(FavoritesService).ids()).toEqual([1]);
    expect(shop.getProducts).toHaveBeenCalledTimes(1);
  });

  /** @description Nothing is asked for an empty list; a failure is told. @input no favourites; an error @output the text and no request; the message */
  it('handles an empty list and a failure', () => {
    open([]);
    expect(text()).toContain('Nothing yet');
    expect(shop.getProducts).not.toHaveBeenCalled();
    open([1], throwError(() => new Error('500')));
    expect(text()).toContain('Failed');
  });
});
