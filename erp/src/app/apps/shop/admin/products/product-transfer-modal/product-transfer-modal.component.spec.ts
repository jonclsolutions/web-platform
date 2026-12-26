/**
 * @file product-transfer-modal.component.spec.ts
 * @path src/app/apps/shop/admin/products/product-transfer-modal/product-transfer-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ProductTransferModalComponent: the download, the check with changes and mistakes, storing, rights.
 * @dependencies src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { HttpClient } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { ProductTransferModalComponent, TransferCheck } from './product-transfer-modal.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('ProductTransferModalComponent', () => {
  let ctx: AdminTestContext;
  let http: jasmine.SpyObj<HttpClient>;
  const dh = () => ctx.dataHandler as any;
  const found = (more: Partial<TransferCheck> = {}): TransferCheck => ({
    import_token: 9, total: 3, counts: { create: 1, update: 1, same: 0, error: 1 }, ignored: ['Note'],
    changed: [{ row: 2, name: 'Mug', action: 'update', changes: [{ field: 'price_EUR', from: 10, to: 12.5 }, { field: 'active', from: null, to: true }] }, { row: 3, name: 'Bowl', action: 'create', changes: [] }],
    wrong: [{ row: 4, name: '', problems: [{ field: 'sku', code: 'taken' }] }], ...more
  });
  const open = () => {
    const fixture = TestBed.createComponent(ProductTransferModalComponent);
    fixture.detectChanges();
    return fixture;
  };
  const choose = (fixture: any, answer: any) => {
    dh().upload.and.returnValue(answer);
    fixture.componentInstance.choose({ target: { files: [new File(['x'], 'a.csv')], value: 'a.csv' } } as any);
    fixture.detectChanges();
  };

  beforeEach(async () => {
    ctx = createAdminTestContext();
    http = jasmine.createSpyObj('HttpClient', ['get']);
    await TestBed.configureTestingModule({ imports: [ProductTransferModalComponent], providers: [...ctx.providers, { provide: HttpClient, useValue: http }] }).compileComponents();
  });

  /** @description The table is saved; a failure is explained; without the right to change goods there is no import. @input a file; an error; view only @output a click on the link; the message; no field */
  it('downloads the table', () => {
    const names: string[] = [];
    spyOn(HTMLAnchorElement.prototype, 'click').and.callFake(function (this: HTMLAnchorElement) { names.push(this.download); });
    const fixture = open();
    expect(fixture.nativeElement.querySelector('input[type=file]')).not.toBeNull();
    http.get.and.returnValue(of(new Blob(['x'])));
    fixture.componentInstance.download();
    expect(String(http.get.calls.mostRecent().args[0])).toMatch(/shop\/products\/export\?lang=(cz|en)$/);
    expect(names).toEqual(['shop-transfer.file_name.csv']);
    http.get.and.returnValue(throwError(() => ({ status: 500 })));
    fixture.componentInstance.download();
    expect(ctx.alert.open).toHaveBeenCalledOnceWith('shared.error', 'shop-transfer.export_failed', 'danger');
    ctx.permissions.hasPermission.and.returnValue(false);
    expect(open().nativeElement.querySelector('input[type=file]')).toBeNull();
  });

  /**
   * @description The check shows changes and mistakes; only then the changes are stored.
   * @input  a table with a change, a new product and a mistake; agreed
   * @output the rows with the names of the columns; POST with the token; the list told; the result
   */
  it('shows the changes and stores them', () => {
    const fixture = open();
    const changed = jasmine.createSpy('changed');
    fixture.componentInstance.changed.subscribe(changed);
    choose(fixture, of(found()));
    const text = fixture.nativeElement.textContent.replace(/\s+/g, ' ');
    expect(text).toMatch(/shop-transfer.field_price EUR: 10 → 12[.,]5/);
    expect(text).toContain('shop-transfer.field_active: – → shared.yes');
    expect(text).toContain('shop-transfer.field_sku: shop-transfer.problem_taken');
    expect(dh().post).not.toHaveBeenCalled();
    dh().post.and.returnValue(of({ created: 1, updated: 1, skipped: 1 }));
    fixture.componentInstance.confirm();
    fixture.detectChanges();
    expect(dh().post).toHaveBeenCalledOnceWith('shop/products/import/commit', { import_token: 9 });
    expect(changed).toHaveBeenCalledTimes(1);
    expect(fixture.nativeElement.textContent).toContain('shop-transfer.done_text');
  });

  /**
   * @description Refusals leave the window ready for another file; nothing to change cannot be stored.
   * @input  a refused file; a table without a change; an expired check
   * @output no result; the button is off; back at the choice of the file
   */
  it('stays ready after a refusal', () => {
    const fixture = open();
    const c = fixture.componentInstance;
    choose(fixture, throwError(() => ({ status: 422 })));
    expect([c.check(), c.busy()]).toEqual([null, false]);
    c.choose({ target: { files: [], value: '' } } as any);
    expect(dh().upload).toHaveBeenCalledTimes(1);
    choose(fixture, of(found({ counts: { create: 0, update: 0, same: 3, error: 0 }, changed: [], wrong: [], ignored: [] })));
    expect(fixture.nativeElement.querySelector('.am-btn--primary').disabled).toBeTrue();
    dh().post.and.returnValue(throwError(() => ({ status: 410 })));
    c.confirm();
    expect([c.check(), c.result(), c.busy()]).toEqual([null, null, false]);
  });

  /** @description Texts with values. @input a known and an unknown placeholder @output filled in; left */
  it('fills in the texts', () => {
    const c = open().componentInstance;
    ctx.i18n.getValue.and.returnValue('{count} of {other}');
    expect(c.text('x', { count: 3 })).toBe('3 of {other}');
  });
});
