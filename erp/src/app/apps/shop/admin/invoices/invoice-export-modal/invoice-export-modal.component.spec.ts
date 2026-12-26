/**
 * @file invoice-export-modal.component.spec.ts
 * @path src/app/apps/shop/admin/invoices/invoice-export-modal/invoice-export-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of InvoiceExportModalComponent: the months, a wrong period, closing only after a success.
 * @dependencies src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { TestBed } from '@angular/core/testing';
import { Subject } from 'rxjs';

import { InvoiceExportModalComponent } from './invoice-export-modal.component';
import { monthDays } from '../../shared/month-days';
import { ShopInvoicesService } from '../../shared/shop-invoices.service';
import { createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('InvoiceExportModalComponent', () => {
  let service: any;
  let component: InvoiceExportModalComponent;

  beforeEach(async () => {
    service = { t: (key: string) => key, export: jasmine.createSpy('export') };
    await TestBed.configureTestingModule({
      imports: [InvoiceExportModalComponent], providers: [...createAdminTestContext().providers, { provide: ShopInvoicesService, useValue: service }]
    }).compileComponents();
    const fixture = TestBed.createComponent(InvoiceExportModalComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  /** @description Whole months, also over the end of a year and a leap February. @input January 2028, −1 and +1 @output December 2027; February with 29 days */
  it('knows the months', () => {
    const now = new Date(2028, 0, 31, 23, 30);
    expect(monthDays(-1, now)).toEqual({ from: '2027-12-01', to: '2027-12-31' });
    expect(monthDays(1, now)).toEqual({ from: '2028-02-01', to: '2028-02-29' });
    component.choose(0);
    expect(component.period).toEqual(monthDays(0));
  });

  /**
   * @description One request at a time; a refusal keeps the window open.
   * @input  an end before the start; a refusal; a success
   * @output no request; open; closed once
   */
  it('downloads the file', () => {
    const closed = jasmine.createSpy('closed');
    component.closed.subscribe(closed);
    component.period = { from: '2026-12-02', to: '2026-12-01' };
    component.save();
    expect(service.export).not.toHaveBeenCalled();
    component.period = { from: '2026-12-01', to: '2026-12-31' };
    component.content = 'all';
    let answer = new Subject<boolean>();
    service.export.and.callFake(() => answer);
    component.save();
    component.save();
    expect(service.export).toHaveBeenCalledOnceWith('2026-12-01', '2026-12-31', 'all');
    expect(component.running()).toBeTrue();
    answer.next(false);
    expect([component.running(), closed.calls.count()]).toEqual([false, 0]);
    answer = new Subject<boolean>();
    component.save();
    answer.next(true);
    expect(closed).toHaveBeenCalledTimes(1);
  });
});
