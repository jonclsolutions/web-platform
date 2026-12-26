/**
 * @file shop-kind.component.spec.ts
 * @path src/app/apps/shop/admin/shop-kind/shop-kind.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ShopKindComponent: the ready kinds, single parts, VAT payer, saving with the menu loaded again, rights.
 * @dependencies src/testing/admin-test-helpers.ts (the i18n double returns the key path)
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { ShopKindComponent } from './shop-kind.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ShopKindComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ShopKindComponent>;
  let page: ShopKindComponent;
  let data: any;

  const stored = () => ({
    features: [{ key: 'variants', on: true, uses: 2 }, { key: 'suppliers', on: true, uses: 0 }, { key: 'coupons', on: true, uses: 0 }],
    presets: { maker: ['variants'], retailer: ['variants', 'suppliers', 'coupons'] }, vat_payer: true
  });

  /** Creates the page; `answer` = the stored kind. */
  function create(answer: any = of(stored()), granted: string[] | 'all' = 'all'): void {
    ctx = createAdminTestContext({ granted });
    data = ctx.dataHandler;
    data.get.and.returnValue(answer);
    TestBed.configureTestingModule({ imports: [ShopKindComponent], providers: ctx.providers });
    fixture = TestBed.createComponent(ShopKindComponent);
    page = fixture.componentInstance;
    fixture.detectChanges();
  }

  /**
   * @description A ready kind switches the parts; a change of one part is a choice of one's own.
   * @input The stored kind; maker; coupons on.
   * @output retailer chosen; only the variants on; no ready kind, said on the page.
   */
  it('chooses a ready kind or single parts', () => {
    create();
    expect(data.get).toHaveBeenCalledWith('shop/settings/kind');
    expect(page.chosenPreset()).toBe('retailer');
    page.choosePreset('maker');
    expect(page.kind()!.features.map(feature => feature.on)).toEqual([true, false, false]);
    expect(page.chosenPreset()).toBe('maker');
    page.toggle('coupons');
    fixture.detectChanges();
    expect(page.chosenPreset()).toBeNull();
    expect(fixture.nativeElement.querySelector('[role=status]').textContent).toContain('shop-kind.preset_own');
    expect([page.usesOf(page.kind()!.features[0]), page.usesOf(page.kind()!.features[1])]).toEqual(['shop-kind.uses_variants', '']);
  });

  /**
   * @description Saving sends what is off and whether the seller is a VAT payer; the session (menu) and the settings of the forms are loaded again.
   * @input maker, no VAT payer, save().
   * @output PUT shop/settings/kind; success message; refreshAccessToken; shop/settings/currencies.
   */
  it('saves the kind and loads the menu again', () => {
    create();
    const refresh = (ctx.auth as any).refreshAccessToken = jasmine.createSpy('refreshAccessToken').and.returnValue(throwError(() => new Error('offline')));
    data.put.and.returnValue(of({ ...stored(), vat_payer: false }));
    page.choosePreset('maker');
    page.setVatPayer(false);
    page.save();
    expect(data.put).toHaveBeenCalledOnceWith('shop/settings/kind', { off: ['suppliers', 'coupons'], vat_payer: false });
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'shop-kind.saved_message', 'success');
    expect(refresh).toHaveBeenCalledTimes(1);
    expect(data.getInBackground).toHaveBeenCalledWith('shop/settings/currencies');
    expect(page.saving()).toBeFalse();
  });

  /**
   * @description More warehouses need the stock records.
   * @input Both off; warehouses on; stock off.
   * @output Both on; both off.
   */
  it('switches a part together with the one it needs', () => {
    create(of({ ...stored(), features: [{ key: 'stock', on: false, uses: 0 }, { key: 'warehouses', on: false, uses: 0, needs: 'stock' }] }));
    const on = () => page.kind()!.features.map(feature => feature.on);
    page.toggle('warehouses');
    expect(on()).toEqual([true, true]);
    page.toggle('stock');
    expect(on()).toEqual([false, false]);
  });

  /**
   * @description Who may only view cannot save; a failed load says so.
   * @input Only shop-sales-settings-view; the API fails.
   * @output No button, disabled cards; the message.
   */
  it('respects the rights and says that loading failed', () => {
    create(of(stored()), ['shop-sales-settings-view']);
    expect(fixture.nativeElement.querySelector('button[type=submit]')).toBeNull();
    expect(fixture.nativeElement.querySelector('fieldset').disabled).toBeTrue();
    TestBed.resetTestingModule();
    create(throwError(() => new Error('500')));
    expect(fixture.nativeElement.querySelector('[role=alert]').textContent).toContain('shop-kind.load_failed');
  });

  /**
   * @description The parts are under their headings; one without a place in them does not get lost.
   * @input Variants, suppliers, coupons and an unknown part.
   * @output Three headings; the unknown one is with the last.
   */
  it('groups the parts', () => {
    create(of({ ...stored(), features: [...stored().features, { key: 'new-part', on: false, uses: 0 }] }));
    expect(page.groups().map(group => [group.name, group.features.map(feature => feature.key)])).toEqual([['goods', ['variants']], ['stock', ['suppliers']], ['sale', ['new-part', 'coupons']]]);
    expect(fixture.nativeElement.querySelectorAll('h3.kind-group').length).toBe(3);
    expect(fixture.nativeElement.querySelectorAll('.kind-feature').length).toBe(4);
  });
});
