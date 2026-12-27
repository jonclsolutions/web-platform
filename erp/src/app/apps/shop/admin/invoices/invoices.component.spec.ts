/**
 * @file invoices.component.spec.ts
 * @path src/app/apps/shop/admin/invoices/invoices.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of InvoicesComponent and invoices.config.ts: configuration, readable rows, PDF, sending, the window of the settings.
 * @dependencies src/testing/admin-test-helpers.ts (all admin doubles; the i18n double returns the key path)
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of } from 'rxjs';

import { InvoicesComponent } from './invoices.component';
import { ShopInvoicesService } from '../shared/shop-invoices.service';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('InvoicesComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<InvoicesComponent>;
  let component: InvoicesComponent;
  const row: any = { id: 7, kind: 'credit', number: 'OD1', currency: 'CZK', total: -121, vat: -21, without_vat: false };

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [InvoicesComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(InvoicesComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => fixture.destroy());

  /** @description A document can only be shown, saved and sent. @input component created @output three row buttons, sending with a permission; columns; no deleting */
  it('builds the configuration from translations', () => {
    expect(component.tableCaption).toBe('shop-invoices.table_header');
    expect(component.buttons.map(b => [b.action, b.permission])).toEqual([['details', undefined], ['invoice_pdf', undefined], ['invoice_send', 'shop-invoices-update']]);
    expect(component.columns.map(c => c.key)).toEqual(['number', 'kind_label', 'issued_on', 'order_number', 'customer', 'total_text', 'sent_at']);
    expect(component.filterColumns.map(c => c.key)).toEqual(['kind', 'number', 'order_number', 'customer', 'issued_on', 'total', 'currency']);
    expect(component.toolbarButtons.map(b => b.action)).toEqual(['toggleFilters', 'openSettings', 'openExport', 'exportActiveTable']);
  });

  /** @description Rows get the kind and the amounts; a document without VAT has no VAT. @input a correction; without VAT @output texts */
  it('makes the rows readable', () => {
    const shown = (component as any).mapListRow(row);
    expect(component.exportRowMap(row)).toEqual(shown); // the export is as readable as the list
    expect(component.detailsColumns.find(c => c.key === 'order_number')!.record).toEqual({ route: '/admin/shop/orders', idKey: 'order_id' });
    expect(shown.kind_label).toBe('shop-invoices.kind_credit');
    expect(shown.total_text).toContain('121');
    expect(shown.vat_text).toContain('21');
    expect((component as any).mapListRow({ ...row, without_vat: true }).vat_text).toBe('');
  });

  /** @description Row and page actions. @input PDF, sending, settings, export, an unknown action @output saved; sent and the list loaded again; the windows open */
  it('runs the actions', () => {
    const invoices = TestBed.inject(ShopInvoicesService);
    const download = spyOn(invoices, 'download');
    const send = spyOn(invoices, 'send').and.returnValue(of(row));
    const refresh = spyOn(component, 'refreshData');
    component.runAction({ item: row, action: 'invoice_pdf' });
    expect(download).toHaveBeenCalledOnceWith(row);
    expect(refresh).not.toHaveBeenCalled();
    component.runAction({ item: row, action: 'invoice_send' });
    expect(send).toHaveBeenCalledOnceWith(row);
    expect(refresh).toHaveBeenCalledTimes(1);
    component.handleToolbarAction('nothing');
    expect(component.showSettings).toBeFalse();
    component.handleToolbarAction('openSettings');
    expect(component.showSettings).toBeTrue();
    component.handleToolbarAction('openExport');
    expect(component.showExport).toBeTrue();
  });
});
