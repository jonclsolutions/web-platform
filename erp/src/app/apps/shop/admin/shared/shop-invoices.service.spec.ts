/**
 * @file shop-invoices.service.spec.ts
 * @path src/app/apps/shop/admin/shared/shop-invoices.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ShopInvoicesService: the PDF, the sample, sending, issuing and who may do it.
 * @dependencies src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { HttpClient } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { firstValueFrom, of, throwError } from 'rxjs';

import { ShopInvoicesService } from './shop-invoices.service';
import { ShopFeaturesService } from './shop-features.service';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ShopInvoicesService', () => {
  let ctx: AdminTestContext;
  let service: ShopInvoicesService;
  let http: jasmine.SpyObj<HttpClient>;
  let on: boolean;
  const post = () => (ctx.dataHandler as any).post;

  beforeEach(() => {
    ctx = createAdminTestContext();
    on = true;
    http = jasmine.createSpyObj('HttpClient', ['get']);
    TestBed.configureTestingModule({ providers: [...ctx.providers, { provide: HttpClient, useValue: http }, { provide: ShopFeaturesService, useValue: { on: () => on } }] });
    service = TestBed.inject(ShopInvoicesService);
  });

  /**
   * @description PDFs are loaded with the sign-in and saved under the number; a failure is explained.
   * @input  document 7 with a slash in the number; the sample; an error
   * @output names without unsafe characters; 'download_failed'
   */
  it('saves the PDF of a document and the sample', async () => {
    const names: string[] = [];
    spyOn(HTMLAnchorElement.prototype, 'click').and.callFake(function (this: HTMLAnchorElement) { names.push(this.download); });
    http.get.and.returnValue(of(new Blob(['x'])));
    service.download({ id: 7, number: 'FV/2026/1' });
    service.downloadSample();
    expect(http.get.calls.allArgs().map(([url]) => String(url).replace(/^.*\/shop\//, ''))).toEqual(['invoices/7/pdf', 'invoices/sample']);
    expect(names).toEqual(['FV-2026-1.pdf', 'shop-invoices.sample_file.pdf']);
    expect(ctx.alert.open).not.toHaveBeenCalled();
    http.get.and.returnValue(throwError(() => ({ status: 500 })));
    service.download({ id: 7, number: 'FV1' });
    await new Promise(resolve => setTimeout(resolve));
    expect(ctx.alert.open).toHaveBeenCalledOnceWith('shared.error', 'shop-invoices.download_failed', 'danger');
  });

  /**
   * @description The export says whether it was saved; the reason of a refusal is read from the file the answer comes in.
   * @input  a ZIP; a refusal with a code; an answer that is not from the API
   * @output true, the name with the period; false and the text of the code; false and the general text
   */
  it('exports a period', async () => {
    const names: string[] = [];
    spyOn(HTMLAnchorElement.prototype, 'click').and.callFake(function (this: HTMLAnchorElement) { names.push(this.download); });
    ctx.i18n.getMergedSection.and.returnValue({ codes: { SHOP_INVOICE_EXPORT_EMPTY: 'Nothing there' } } as any);
    const save = () => firstValueFrom(service.export('2026-11-01', '2026-11-30', 'isdoc'));
    http.get.and.returnValue(of(new Blob(['x'])));
    expect(await save()).toBeTrue();
    expect(String(http.get.calls.mostRecent().args[0])).toMatch(/invoices\/export\?from=2026-11-01&to=2026-11-30&content=isdoc$/);
    expect(names).toEqual(['faktury-2026-11-01-2026-11-30.zip']);
    http.get.and.returnValue(throwError(() => ({ status: 422, error: new Blob(['{"error_code":"SHOP_INVOICE_EXPORT_EMPTY"}']) })));
    expect(await save()).toBeFalse();
    http.get.and.returnValue(throwError(() => ({ status: 0, error: null })));
    expect(await save()).toBeFalse();
    expect(ctx.alert.open.calls.allArgs().map(args => args[1])).toEqual(['Nothing there', 'shop-invoices.download_failed']);
  });

  /** @description Sending and issuing say what was done. @input document 7; order 5, then again @output the endpoints, 'again' only when asked; two messages of issuing */
  it('sends and issues', () => {
    post().and.returnValue(of({ id: 7 }));
    service.send({ id: 7, number: 'FV1' }).subscribe();
    expect(post()).toHaveBeenCalledWith('shop/invoices/7/send', {});
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'shop-invoices.sent_message', 'success');
    post().and.returnValue(of([{ number: 'OD1' }, { number: 'FV2' }]));
    service.issue(5).subscribe();
    service.issue(5, true).subscribe();
    expect(post().calls.allArgs().slice(-2)).toEqual([['shop/orders/5/invoices', {}], ['shop/orders/5/invoices', { again: true }]]);
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'shop-invoices.issued_message', 'success');
  });

  /** @description A switched-off part and a missing permission hide the documents. @input part on / off; permission @output canView, canUpdate */
  it('knows who may see and issue them', () => {
    expect([service.canView, service.canUpdate]).toEqual([true, true]);
    ctx.permissions.hasPermission.and.callFake((key: any) => key === 'shop-invoices-view');
    expect([service.canView, service.canUpdate]).toEqual([true, false]);
    on = false;
    expect(service.canView).toBeFalse();
  });

  /** @description An invoice after a payment document says what it is the rest of. @input an invoice paid in advance; one without a payment document; a correction @output both amounts; one amount */
  it('explains the amount of a rest', () => {
    ctx.i18n.getValue.and.returnValue('{total} of {price}');
    const text = (total: number, price: number | null) => service.amount({ total, price, currency: 'CZK' }).replace(/[^\d.,of -]+/g, '').replace(/ +/g, ' ').trim();
    expect(text(0, 278.3)).toMatch(/^0[.,]00 of 278[.,]30$/);
    expect(text(278.3, 278.3)).toMatch(/^278[.,]30$/);
    expect(text(-10, null)).toMatch(/^-10[.,]00$/);
  });
});
