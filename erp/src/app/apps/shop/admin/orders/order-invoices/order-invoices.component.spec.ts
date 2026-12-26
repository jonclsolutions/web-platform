/**
 * @file order-invoices.component.spec.ts
 * @path src/app/apps/shop/admin/orders/order-invoices/order-invoices.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of OrderInvoicesComponent: the rows, issuing, issuing again after a question, sending.
 * @dependencies src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { TestBed } from '@angular/core/testing';
import { Subject, of, throwError } from 'rxjs';

import { OrderInvoicesComponent } from './order-invoices.component';
import { ConfirmDialogService } from '../../../../../core/services/confirm-dialog.service';
import { ShopInvoicesService } from '../../shared/shop-invoices.service';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('OrderInvoicesComponent', () => {
  let ctx: AdminTestContext;
  let invoices: any;
  let confirm: jasmine.SpyObj<ConfirmDialogService>;
  let changed: jasmine.Spy;
  const document = { id: 7, number: 'FV1', kind: 'invoice', issued_on: '2026-12-26', total: 100, currency: 'CZK', sent_at: null };
  const open = (order: any = {}) => {
    const fixture = TestBed.createComponent(OrderInvoicesComponent);
    fixture.componentRef.setInput('order', { id: 5, invoices: [document], invoice_missing: null, ...order });
    fixture.componentInstance.changed.subscribe(changed);
    fixture.detectChanges();
    return fixture;
  };
  const buttons = (fixture: any) => [...fixture.nativeElement.querySelectorAll('button')].map((button: any) => button.textContent.trim());

  beforeEach(async () => {
    ctx = createAdminTestContext();
    changed = jasmine.createSpy('changed');
    invoices = { canUpdate: true, t: (key: string) => key, amount: (invoice: any) => `${invoice.total} Kč`, download: jasmine.createSpy('download'), send: jasmine.createSpy('send').and.returnValue(of({})), issue: jasmine.createSpy('issue').and.returnValue(of([])) };
    confirm = jasmine.createSpyObj('ConfirmDialogService', ['open']);
    await TestBed.configureTestingModule({
      imports: [OrderInvoicesComponent],
      providers: [...ctx.providers, { provide: ShopInvoicesService, useValue: invoices }, { provide: ConfirmDialogService, useValue: confirm }]
    }).compileComponents();
  });

  /**
   * @description Buttons follow what the order has and what the account may do.
   * @input  one document; none and a missing one; view only
   * @output PDF, sending, again; the button of the missing kind; the PDF alone
   */
  it('offers what can be done', () => {
    const fixture = open();
    expect(buttons(fixture)).toEqual(['btn_pdf', 'btn_send', 'again_button']);
    expect(fixture.nativeElement.textContent).toContain('FV1');
    expect(fixture.nativeElement.textContent).toContain('100 Kč');
    expect(fixture.nativeElement.textContent).toContain('not_sent');
    fixture.nativeElement.querySelector('button').click();
    expect(invoices.download).toHaveBeenCalledOnceWith(document);
    expect(buttons(open({ invoices: [], invoice_missing: 'payment' }))).toEqual(['issue_payment']);
    invoices.canUpdate = false;
    expect(buttons(open({ invoice_missing: 'invoice' }))).toEqual(['btn_pdf']);
  });

  /**
   * @description One request at a time; the order is loaded again only after a success.
   * @input  issuing and a second click before the answer; an error; issuing again refused and confirmed
   * @output one request; changed once; nothing changed after the error; 'again' only after a yes
   */
  it('issues and sends', async () => {
    const c = open().componentInstance;
    const answer = new Subject<any>();
    invoices.issue.and.returnValue(answer);
    c.issue();
    c.send(document as any);
    expect(invoices.issue).toHaveBeenCalledOnceWith(5);
    expect([c.busy, changed.calls.count()]).toEqual([true, 0]);
    answer.next([]);
    answer.complete();
    expect([c.busy, changed.calls.count()]).toEqual([false, 1]);

    invoices.send.and.returnValue(throwError(() => ({ status: 422 })));
    c.send(document as any);
    expect([c.busy, changed.calls.count()]).toEqual([false, 1]);

    invoices.issue.and.returnValue(of([]));
    confirm.open.and.resolveTo(false);
    await c.issueAgain();
    expect(invoices.issue).toHaveBeenCalledTimes(1);
    confirm.open.and.resolveTo(true);
    await c.issueAgain();
    expect(invoices.issue).toHaveBeenCalledWith(5, true);
    expect(changed).toHaveBeenCalledTimes(2);
  });
});
