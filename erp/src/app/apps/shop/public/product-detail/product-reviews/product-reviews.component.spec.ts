/**
 * @file product-reviews.component.spec.ts
 * @path src/app/apps/shop/public/product-detail/product-reviews/product-reviews.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ProductReviewsComponent: pages, a review without a name, another product, a failure.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { ProductReviewsComponent } from './product-reviews.component';
import { ShopPublicService } from '../../components/services/public-data.service';
import { createPublicPageContext } from '../../../../../../testing/public-test-helpers';

describe('ProductReviewsComponent', () => {
  let fixture: ComponentFixture<ProductReviewsComponent>;
  let shop: jasmine.SpyObj<ShopPublicService>;
  const review = (id: number, more: any = {}) => ({ id, rating: 4, author: 'Eva', content: 'Good', created_at: '2026-06-10T10:00:00Z', ...more });
  const text = () => fixture.nativeElement.textContent as string;

  beforeEach(() => {
    shop = jasmine.createSpyObj('ShopPublicService', ['getReviews']);
    shop.getReviews.and.returnValue(of({ reviews: [review(1), review(2, { author: null, content: null })], more: true }));
    const ctx = createPublicPageContext({ translations: { reviews: { verified: 'Only buyers', no_name: 'Customer', more: 'More', retry: 'Again', load_failed: 'Failed', out_of: '{value} of 5', count: '{count} reviews' } } });
    TestBed.configureTestingModule({ imports: [ProductReviewsComponent], providers: [...ctx.providers, { provide: ShopPublicService, useValue: shop }] });
    fixture = TestBed.createComponent(ProductReviewsComponent);
    fixture.componentRef.setInput('product', 7);
    fixture.componentRef.setInput('summary', { average: 4, count: 12 });
    fixture.detectChanges();
  });

  /** @description The average, how the reviews are verified and the first page; the button adds the next one. @input two reviews, then one @output the texts; pages 1 and 2; three rows and no button */
  it('shows the reviews by pages', () => {
    for (const part of ['4 of 5', '12 reviews', 'Only buyers', 'Eva', 'Customer']) expect(text()).toContain(part);
    shop.getReviews.and.returnValue(of({ reviews: [review(3)], more: false }));
    fixture.nativeElement.querySelector('button').click();
    fixture.detectChanges();
    expect(shop.getReviews.calls.allArgs()).toEqual([[7, 1], [7, 2]]);
    expect(fixture.nativeElement.querySelectorAll('li').length).toBe(3);
    expect(fixture.nativeElement.querySelector('button')).toBeNull();
  });

  /** @description Another product starts again; a failure offers another try of the same page. @input product 8 that fails, then answers @output page 1 twice; the message; one row */
  it('starts again for another product', () => {
    shop.getReviews.and.returnValue(throwError(() => new Error('500')));
    fixture.componentRef.setInput('product', 8);
    fixture.detectChanges();
    expect(text()).toContain('Failed');
    shop.getReviews.and.returnValue(of({ reviews: [review(9)], more: false }));
    fixture.nativeElement.querySelector('button').click();
    fixture.detectChanges();
    expect(shop.getReviews.calls.allArgs().slice(1)).toEqual([[8, 1], [8, 1]]);
    expect(fixture.nativeElement.querySelectorAll('li').length).toBe(1);
  });
});
