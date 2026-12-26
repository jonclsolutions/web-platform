/**
 * @file product-extras-modal.component.spec.ts
 * @path src/app/apps/shop/admin/products/product-extras-modal/product-extras-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ProductExtrasModalComponent: parts that are switched off, adding goods and files, the sent form, order of the rows.
 * @dependencies src/testing/admin-test-helpers.ts (the i18n double returns the key path)
 */

import { HttpClient } from '@angular/common/http';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { firstValueFrom, of, throwError } from 'rxjs';

import { ProductExtrasModalComponent } from './product-extras-modal.component';
import { ShopFeaturesService } from '../../shared/shop-features.service';
import { ShopLanguagesService } from '../../shared/shop-languages.service';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('ProductExtrasModalComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ProductExtrasModalComponent>;
  let modal: ProductExtrasModalComponent;
  let http: jasmine.SpyObj<HttpClient>;
  const data = () => ctx.dataHandler as any;
  const stored = () => ({
    related: [{ id: 5, name: 'Cup', sku: 'C', is_active: false }],
    parameters: [{ id: 1, name: 'Colour', value: 'white', translations: { name: { en: 'Color' } } }, { id: 2, name: 'Size', value: '1 l', translations: null }],
    downloads: [{ id: 9, name: 'Care', translations: null, type: 'pdf', size: 2048 }],
    edit_version: 'v1'
  });

  /** Opens the window; `off` = parts that are switched off. */
  function open(off: string[] = [], answer: any = of(stored())): void {
    TestBed.resetTestingModule();
    ctx = createAdminTestContext();
    http = jasmine.createSpyObj('HttpClient', ['get']);
    data().get.and.returnValue(answer);
    TestBed.configureTestingModule({
      imports: [ProductExtrasModalComponent],
      providers: [...ctx.providers, { provide: HttpClient, useValue: http }, { provide: ShopFeaturesService, useValue: { on: (part: string) => !off.includes(part) } },
        { provide: ShopLanguagesService, useValue: { others$: of([{ code: 'en', name: 'English', is_active: true }]) } }]
    });
    fixture = TestBed.createComponent(ProductExtrasModalComponent);
    modal = fixture.componentInstance;
    modal.product = { id: 3, name: 'Mug' };
    fixture.detectChanges();
  }
  const pick = (name: string, size = 10) => modal.addFile({ target: { files: [{ name, size }], value: name } } as any);

  /** @description Only the parts that are used are shown. @input everything on; only the related goods on; a refused loading @output three lists and the translations; one list; the window closes */
  it('shows the used parts', () => {
    open();
    expect(data().get).toHaveBeenCalledWith('shop/products/3/extras');
    expect(fixture.nativeElement.querySelectorAll('fieldset').length).toBe(4);
    open(['parameters', 'downloads']);
    expect(fixture.nativeElement.querySelectorAll('fieldset').length).toBe(1);
    const closed = jasmine.createSpy('closed');
    open();
    modal.closed.subscribe(closed);
    data().get.and.returnValue(throwError(() => ({ status: 404 })));
    modal.ngOnInit();
    expect(closed).toHaveBeenCalled();
  });

  /** @description The whole window goes in one form. @input a moved and an incomplete parameter, a new file, one of a wrong type, a too big one, too much together @output nothing sent while a value is missing; the fingerprint of the opened window, rows in their order, the file, the translation */
  it('sends everything at once', () => {
    open();
    data().uploadPut.and.returnValue(of(stored()));
    modal.move(modal.extras!.parameters, 1, -1);
    modal.addParameter();
    modal.save();
    expect(data().uploadPut).not.toHaveBeenCalled();
    modal.extras!.parameters.pop();
    pick('page.html');
    expect(modal.fileProblem).toBe('shop-product-extras.file_type');
    pick('big.pdf', 21 * 1024 * 1024);
    expect(modal.fileProblem).toBe('shop-product-extras.file_size');
    for (let i = 0; i < 5; i++) pick(`part${i}.pdf`, 20 * 1024 * 1024);
    pick('one-more.pdf', 1024);
    expect([modal.fileProblem, modal.extras!.downloads.length]).toEqual(['shop-product-extras.file_total', 6]);
    modal.extras!.downloads.splice(1);
    expect(modal.size(40)).toBe('0,1 kB');
    modal.addFile({ target: { files: [new File(['x'], 'Data sheet.PDF')], value: '' } } as any);
    expect([modal.fileProblem, modal.extras!.downloads[1].name]).toEqual(['', 'Data sheet']);
    modal.save();
    const [url, body] = data().uploadPut.calls.mostRecent().args as [string, FormData];
    expect(url).toBe('shop/products/3/extras');
    expect([body.get('_method'), body.get('related[0]'), body.get('parameters[0][id]'), body.get('parameters[1][translations][name][en]'), body.get('downloads[0][id]'), body.get('downloads[1][id]')]).toEqual(['PUT', '5', '2', 'Color', '9', null]);
    expect(body.get('edit_version')).toBe('v1');
    expect((body.get('downloads[1][file]') as File).name).toBe('Data sheet.PDF');
  });

  /** @description The search offers neither the product itself nor the chosen goods. @input found goods 3 (itself), 5 (chosen), 7 @output only 7, it is added */
  it('offers other goods', async () => {
    open();
    data().getInBackground.and.returnValue(of([{ id: 3, name: 'Mug', sku: null, is_active: true }, { id: 5, name: 'Cup', sku: 'C', is_active: true }, { id: 7, name: 'Bowl', sku: 'B', is_active: true }]));
    const found = await firstValueFrom(modal.searchGoods('b & c'));
    expect(data().getInBackground).toHaveBeenCalledWith('shop/products?per_page=20&search=b%20%26%20c');
    expect(found.map(one => one.label)).toEqual(['Bowl (B)']);
    modal.relate(found[0]);
    expect(modal.extras!.related.map(one => one.id)).toEqual([5, 7]);
  });
});
