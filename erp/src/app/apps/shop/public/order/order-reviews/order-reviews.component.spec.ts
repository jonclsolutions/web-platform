/**
 * @file order-reviews.component.spec.ts
 * @path src/app/apps/shop/public/order/order-reviews/order-reviews.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of OrderReviewsComponent: writing, changing, taking back, a failure.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { OrderReviewsComponent } from './order-reviews.component';
import { ShopPublicService } from '../../components/services/public-data.service';
import { createPublicPageContext } from '../../../../../../testing/public-test-helpers';

describe('OrderReviewsComponent', () => {
  let fixture: ComponentFixture<OrderReviewsComponent>;
  let shop: jasmine.SpyObj<ShopPublicService>;
  let changed: jasmine.Spy;
  const buttons = () => [...fixture.nativeElement.querySelectorAll('button')] as HTMLButtonElement[];
  const text = () => fixture.nativeElement.textContent as string;

  beforeEach(() => {
    shop = jasmine.createSpyObj('ShopPublicService', ['sendReview']);
    shop.sendReview.and.returnValue(of({ order_number: '1' } as any));
    const ctx = createPublicPageContext({ translations: { reviews: { write: 'Write', change: 'Change', delete: 'Delete', publish: 'Publish', cancel: 'Cancel', out_of: '{value} of 5', notice_saved: 'Published', notice_deleted: 'Gone', notice_failed: 'Later', delete_question: 'Sure?', delete_confirm: 'Yes', delete_keep: 'Keep' } } });
    TestBed.configureTestingModule({ imports: [OrderReviewsComponent], providers: [...ctx.providers, { provide: ShopPublicService, useValue: shop }] });
    fixture = TestBed.createComponent(OrderReviewsComponent);
    fixture.componentRef.setInput('number', '2026');
    fixture.componentRef.setInput('key', 'secret');
    fixture.componentRef.setInput('goods', [{ product_id: 1, name: 'Mug', rating: null, author: null, content: null }, { product_id: 2, name: 'Cup', rating: 4, author: 'Eva', content: 'Good' }]);
    changed = jasmine.createSpy('changed');
    fixture.componentInstance.changed.subscribe(changed);
    fixture.detectChanges();
  });

  /** @description A new review needs stars. @input Write; Publish without stars; five stars @output nothing sent; the review sent; the page gets the order */
  it('publishes a review', () => {
    expect(buttons().map(button => button.textContent)).toEqual(['Write', 'Change', 'Delete']);
    buttons()[0].click();
    fixture.detectChanges();
    expect(buttons()[0].disabled).toBeTrue();
    fixture.componentInstance.save();
    expect(shop.sendReview).not.toHaveBeenCalled();
    (fixture.nativeElement.querySelectorAll('input[type=radio]')[4] as HTMLInputElement).click();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelectorAll('label.on').length).toBe(5);
    buttons()[0].click();
    fixture.detectChanges();
    expect(shop.sendReview).toHaveBeenCalledOnceWith('2026', 'secret', { product_id: 1, name: 'Mug', rating: 5, author: null, content: null });
    expect(changed).toHaveBeenCalledOnceWith({ order_number: '1' } as any);
    expect(text()).toContain('Published');
  });

  /** @description A review is taken back; a failure keeps the page. @input Delete with Keep and then with Yes; Change that fails @output nothing sent, then a review without stars sent; the form stays with the message */
  it('takes a review back', () => {
    const press = (name: string) => { buttons().find(button => button.textContent === name)!.click(); fixture.detectChanges(); };
    press('Delete');
    expect(text()).toContain('Sure?');
    press('Keep');
    expect(text()).not.toContain('Sure?');
    expect(shop.sendReview).not.toHaveBeenCalled();
    press('Delete');
    press('Yes');
    expect(shop.sendReview.calls.mostRecent().args[2]).toEqual({ product_id: 2, name: 'Cup', rating: null, author: null, content: null });
    shop.sendReview.and.returnValue(throwError(() => new Error('500')));
    fixture.componentInstance.edit(fixture.componentInstance.goods()[1]);
    fixture.componentInstance.save();
    fixture.detectChanges();
    expect(text()).toContain('Later');
    expect(fixture.componentInstance.edited()?.content).toBe('Good');
  });
});
