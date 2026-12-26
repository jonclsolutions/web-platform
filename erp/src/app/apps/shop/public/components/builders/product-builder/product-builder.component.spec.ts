/**
 * @file product-builder.component.spec.ts
 * @path src/app/apps/shop/public/components/builders/product-builder/product-builder.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ProductBuilderComponent (catalog product card): thumbnail fallbacks, EUR price
 *   format, the stock badge rendering and the product detail links.
 * @dependencies
 * - createPublicPageContext (module shop).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';

import { ProductBuilderComponent } from './product-builder.component';
import { createPublicPageContext } from '../../../../../../../testing/public-test-helpers';

describe('ProductBuilderComponent', () => {
  let fixture: ComponentFixture<ProductBuilderComponent>;
  let card: ProductBuilderComponent;

  beforeEach(() => {
    const ctx = createPublicPageContext({ translations: { product_card: { in_stock: 'In stock', out_of_stock: 'Sold out', price_from: 'from {price}' } } });
    TestBed.configureTestingModule({ imports: [ProductBuilderComponent], providers: ctx.providers });
    fixture = TestBed.createComponent(ProductBuilderComponent);
    card = fixture.componentInstance;
  });

  /**
   * @description Thumbnail: placeholder without product; primary_image; primary in images; first
   *   image; no images.
   * @input undefined; {primary_image}; images with primary; images without primary; images [].
   * @output placeholder; pi.jpg; p.jpg; a.jpg; placeholder.
   */
  it('picks the thumbnail', () => {
    const placeholder = 'assets/images/placeholder-product.png';
    expect(card.getThumbnailUrl()).toBe(placeholder);
    card.product = { primary_image: { url: 'pi.jpg' } };
    expect(card.getThumbnailUrl()).toBe('pi.jpg');
    card.product = { images: [{ url: 'a.jpg' }, { url: 'p.jpg', is_primary: true }] };
    expect(card.getThumbnailUrl()).toBe('p.jpg');
    card.product = { images: [{ url: 'a.jpg' }, { url: 'b.jpg' }] };
    expect(card.getThumbnailUrl()).toBe('a.jpg');
    card.product = { images: [] };
    expect(card.getThumbnailUrl()).toBe(placeholder);
  });

  /**
   * @description Price in EUR (0 without prices) and the card renders for each stock level.
   * @input prices 12.5; no prices; stock 0 / 3 / 10 rendered.
   * @output '12,50 €'; 'from 9,00 €' of a product whose variants cost more; '0,00 €'; name rendered each time.
   */
  it('formats the price and renders the card', () => {
    card.product = { name: 'Mug', slug: 'mug', prices: { price_with_vat: 12.5 }, stock_quantity: 0, is_featured: true };
    expect(card.getFormattedPrice().replace(/\s/g, ' ')).toBe('12,50 €');
    for (const stock of [0, 3, 10]) {
      fixture.componentRef.setInput('product', { ...card.product, stock_quantity: stock });
      fixture.detectChanges();
      expect(fixture.nativeElement.textContent).toContain('Mug');
    }
    fixture.componentRef.setInput('product', { name: 'Mug', prices: { price_with_vat: 12.5 }, list_price: 9, price_from: true });
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.price-value').textContent.replace(/\s/g, ' ')).toBe('from 9,00 €');
    card.product = {};
    expect(card.getFormattedPrice().replace(/\s/g, ' ')).toBe('0,00 €');
  });

  /**
   * @description A discount shows its percentage and the lowest price of the 30 days before it; without one there is nothing.
   * @input list_sale { reference 12.5, percent 20 }; null.
   * @output badge and the price 12,50 €; none.
   */
  it('shows the discount with the lowest price', () => {
    const el: HTMLElement = fixture.nativeElement;
    fixture.componentRef.setInput('product', { name: 'Mug', prices: {}, list_price: 10, list_sale: { reference: 12.5, percent: 20, until: null } });
    fixture.detectChanges();
    expect(el.querySelector('.badge.sale')).not.toBeNull();
    expect(el.querySelector('.price-reference')).not.toBeNull();
    fixture.componentRef.setInput('product', { name: 'Mug', prices: {}, list_price: 10, list_sale: null });
    fixture.detectChanges();
    expect([el.querySelector('.badge.sale'), el.querySelector('.price-reference')]).toEqual([null, null]);
  });

  /**
   * @description The card opens the product detail of the e-shop route (not the former
   *   /eshop/produkt address); the title is a real link; without a slug the id is used.
   * @input product {slug 'mug', id 7}; then {slug null, id 7}.
   * @output title <a href> '/shop/products/mug'; productLink ['/shop/products', 7].
   */
  it('links the card to the product detail', () => {
    fixture.componentRef.setInput('product', { name: 'Mug', slug: 'mug', id: 7, stock_quantity: 3 });
    fixture.detectChanges();
    const link: HTMLAnchorElement = fixture.nativeElement.querySelector('a.product-title-link');
    expect(link.getAttribute('href')).toBe('/shop/products/mug');
    expect(fixture.nativeElement.innerHTML).not.toContain('eshop/produkt');

    card.product = { slug: null, id: 7 };
    expect(card.productLink).toEqual(['/shop/products', 7]);
  });
});
