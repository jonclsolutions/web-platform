/**
 * @file favorite-button.component.spec.ts
 * @path src/app/apps/shop/public/components/favorite-button/favorite-button.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit test of FavoriteButtonComponent: only when the e-shop uses the favourites, both states.
 */

import { TestBed } from '@angular/core/testing';

import { FavoriteButtonComponent } from './favorite-button.component';
import { CurrencyService } from '../services/currency.service';
import { createPublicPageContext } from '../../../../../../testing/public-test-helpers';

describe('FavoriteButtonComponent', () => {
  afterEach(() => localStorage.removeItem('shop_favorites'));

  /** @description The heart is shown when the part is on and changes its state. @input off; on; two clicks; with a text @output nothing; not pressed; pressed; not pressed; the text */
  it('adds and removes the goods', () => {
    localStorage.removeItem('shop_favorites');
    const ctx = createPublicPageContext({ translations: { favorites: { button: 'Add', added: 'Added' } } });
    TestBed.configureTestingModule({ imports: [FavoriteButtonComponent], providers: ctx.providers });
    const fixture = TestBed.createComponent(FavoriteButtonComponent);
    fixture.componentRef.setInput('product', 5);
    fixture.componentRef.setInput('name', 'Mug');
    const button = () => { fixture.detectChanges(); return fixture.nativeElement.querySelector('button') as HTMLButtonElement; };
    expect(button()).toBeNull();
    TestBed.inject(CurrencyService).favorites.set(true);
    expect([button().getAttribute('aria-pressed'), button().getAttribute('aria-label')]).toEqual(['false', 'Add: Mug']);
    button().click();
    expect(button().getAttribute('aria-pressed')).toBe('true');
    fixture.componentRef.setInput('showText', true);
    expect(button().textContent).toContain('Added');
    button().click();
    expect(button().getAttribute('aria-pressed')).toBe('false');
  });
});
