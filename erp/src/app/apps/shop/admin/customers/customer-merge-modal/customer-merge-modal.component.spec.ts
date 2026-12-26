/**
 * @file customer-merge-modal.component.spec.ts
 * @path src/app/apps/shop/admin/customers/customer-merge-modal/customer-merge-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of merging customers.
 * @dependencies admin-test-helpers
 */

import { TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';
import { CustomerMergeModalComponent, MergeCandidate } from './customer-merge-modal.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('CustomerMergeModalComponent', () => {
  let ctx: AdminTestContext;
  const dh = () => ctx.dataHandler as any;
  const second: MergeCandidate = { id: 7, full_name: 'E. Nova', email: 'second@example.com', phone: '+420777111222', city: null, orders_count: 2, reasons: ['phone'] };
  const open = () => {
    const fixture = TestBed.createComponent(CustomerMergeModalComponent);
    fixture.componentRef.setInput('customer', { id: 5, first_name: 'Eva', last_name: 'Nova', email: 'eva@example.com' });
    fixture.detectChanges();
    const closed: boolean[] = [];
    fixture.componentInstance.closed.subscribe(value => closed.push(value));
    return { c: fixture.componentInstance, fixture, closed };
  };

  beforeEach(async () => {
    ctx = createAdminTestContext();
    ctx.i18n.getValue.and.callFake((key: string) => (key === 'shop-customers.merge_warning' ? '{other} > {kept}' : key));
    dh().get.and.returnValue(of([second]));
    await TestBed.configureTestingModule({ imports: [CustomerMergeModalComponent], providers: ctx.providers }).compileComponents();
  });

  /**
   * @description The similar records are offered at once; the chosen one is merged and the window closes.
   * @input  open; save() without a choice; choose the record; save(); save() while saving is over
   * @output its contact and reason; no request; what will happen; POST with its id; closed(true)
   */
  it('merges the chosen record', () => {
    const { c, fixture, closed } = open();
    expect(dh().get).toHaveBeenCalledOnceWith('shop/customers/5/merge-candidates');
    expect(fixture.nativeElement.textContent).toContain('second@example.com · +420777111222');
    expect(fixture.nativeElement.textContent).toContain('shop-customers.merge_reason_phone');
    c.save();
    expect(dh().post).not.toHaveBeenCalled();
    expect(c.warning).toBe('');
    c.chosenId = 7;
    expect(c.warning).toBe('E. Nova (second@example.com) > Eva Nova · eva@example.com');
    dh().post.and.returnValue(of({}));
    c.save();
    expect(dh().post).toHaveBeenCalledOnceWith('shop/customers/5/merge', { customer_id: 7 });
    expect(closed).toEqual([true]);
  });

  /**
   * @description Others are found by a text; a new list drops the choice; failures keep the window open.
   * @input  a chosen record, then a search with '&' without a result; the search fails; the merge fails
   * @output the text encoded; no choice; 'none found'; the failure shown; not closed, not saving
   */
  it('searches and survives failures', () => {
    const { c, fixture, closed } = open();
    c.chosenId = 7;
    c.search = ' a&b ';
    dh().get.and.returnValue(of([]));
    c.load();
    fixture.changeDetectorRef.markForCheck();
    fixture.detectChanges();
    expect(dh().get.calls.mostRecent().args[0]).toBe('shop/customers/5/merge-candidates?search=a%26b');
    expect(c.chosenId).toBeNull();
    expect(fixture.nativeElement.textContent).toContain('shop-customers.merge_none_found');
    dh().get.and.returnValue(throwError(() => new Error('x')));
    c.load();
    expect([c.failed, c.loading]).toEqual([true, false]);
    dh().post.and.returnValue(throwError(() => new Error('x')));
    c.chosenId = 7;
    c.save();
    expect([c.saving, closed]).toEqual([false, []] as any);
  });
});
