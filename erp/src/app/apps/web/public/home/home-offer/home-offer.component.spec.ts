/**
 * @file home-offer.component.spec.ts
 * @path src/app/apps/web/public/home/home-offer/home-offer.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of HomeOfferComponent: the three items with their prices link to Services, an item
 *   without a price is left out, without texts there is no section.
 * @dependencies FakeWebMotion (motion test double), provideRouter
 */
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { HomeOfferComponent } from './home-offer.component';
import { MISSING_TEXT } from '../../../../../shared/utils/missing-text';
import { WebMotionService } from '../../motion/web-motion.service';
import { FakeWebMotion } from '../../motion/motion.testing';

describe('HomeOfferComponent', () => {
  /** Texts of the section. */
  const TEXTS = {
    heading: 'What we build', vat: 'incl. VAT', link: 'All services',
    web: { name: 'Website', text: 'Yours', price: 'from 10' },
    eshop: { name: 'E-shop', text: 'Sales', price: 'from 20' },
    system: { name: 'System', text: 'CRM', price: 'from 30' },
  };

  /**
   * @description Creates the section.
   * @param texts The texts (null = none).
   * @returns The rendered element.
   */
  function render(texts: Record<string, any> | null): HTMLElement {
    const motion = new FakeWebMotion();
    motion.reduced = true;
    TestBed.configureTestingModule({ imports: [HomeOfferComponent], providers: [provideRouter([]), { provide: WebMotionService, useValue: motion }] });
    const fixture = TestBed.createComponent(HomeOfferComponent);
    fixture.componentRef.setInput('texts', texts);
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  /**
   * @description Three items in their order, each with its picture and price, and the link to all services.
   * @input TEXTS.
   * @output Names Website / E-shop / System; prices with the VAT note; 4 links to /services; decorative pictures (alt '').
   */
  it('shows what we build with the starting prices', () => {
    const el = render(TEXTS);
    expect(Array.from(el.querySelectorAll('.offer-name')).map(n => n.textContent?.trim())).toEqual(['Website', 'E-shop', 'System']);
    expect(Array.from(el.querySelectorAll('.offer-price')).map(n => n.textContent?.trim())).toEqual(['from 10 incl. VAT', 'from 20 incl. VAT', 'from 30 incl. VAT']);
    expect(Array.from(el.querySelectorAll('a')).map(a => a.getAttribute('href'))).toEqual(Array(4).fill('/services'));
    expect(Array.from(el.querySelectorAll('img')).every(img => img.getAttribute('alt') === '' && !!img.getAttribute('width'))).toBeTrue();
  });

  /**
   * @description Nothing half empty: an item without a price is left out, no texts = no section.
   * @input The e-shop without a price, the system with the placeholder of a missing text; then null.
   * @output One item; then no section.
   */
  it('leaves out what has no texts', () => {
    const el = render({ ...TEXTS, eshop: { name: 'E-shop', price: '' }, system: { name: MISSING_TEXT, price: MISSING_TEXT } });
    expect(el.querySelectorAll('.offer-item').length).toBe(1);
    TestBed.resetTestingModule();
    expect(render(null).querySelector('section')).toBeNull();
  });
});
