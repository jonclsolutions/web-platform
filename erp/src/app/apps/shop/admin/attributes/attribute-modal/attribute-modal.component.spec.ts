/**
 * @file attribute-modal.component.spec.ts
 * @path src/app/apps/shop/admin/attributes/attribute-modal/attribute-modal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the window of an attribute.
 * @dependencies admin-test-helpers
 */

import { TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';
import { AttributeModalComponent } from './attribute-modal.component';
import { ShopLanguagesService } from '../../shared/shop-languages.service';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('AttributeModalComponent', () => {
  let ctx: AdminTestContext;
  const dh = () => ctx.dataHandler as any;
  const colour = { id: 5, name: 'Barva', translations: {}, values: [{ id: 1, name: 'Černá', translations: { name: { en: 'Black' } } }, { id: 2, name: 'Bílá' }] };
  const open = (attribute: any = null) => {
    const fixture = TestBed.createComponent(AttributeModalComponent);
    fixture.componentRef.setInput('attribute', attribute);
    fixture.detectChanges();
    const closed: any[] = [];
    fixture.componentInstance.closed.subscribe(value => closed.push(value));
    return { c: fixture.componentInstance, closed, el: fixture.nativeElement as HTMLElement };
  };
  const setup = async (granted: string[] | 'all' = 'all') => {
    ctx = createAdminTestContext({ granted });
    for (const name of ['postWithMeta', 'putWithMeta', 'deleteWithMeta']) dh()[name] = jasmine.createSpy(name).and.returnValue(of({ data: { id: 5 } }));
    await TestBed.configureTestingModule({ imports: [AttributeModalComponent], providers: [...ctx.providers, { provide: ShopLanguagesService, useValue: { others$: of([{ code: 'en', name: 'English' }]) } }] }).compileComponents();
  };

  /**
   * @description A new attribute: several values at once, no value twice, a value typed but not added is saved too.
   * @input  save() without a name; name; "S, M ,m;" added; "L" only typed; save()
   * @output nothing; S, M; POST with S, M, L; closed with the saved one
   */
  it('creates an attribute', async () => {
    await setup();
    const { c, closed } = open();
    c.save();
    expect(dh().postWithMeta).not.toHaveBeenCalled();
    c.edited.name = ' Velikost ';
    c.added = 'S, M ,m;';
    c.addValues();
    expect([c.edited.values.map(value => value.name), c.added]).toEqual([['S', 'M'], '']);
    c.added = 'L';
    c.save();
    expect(dh().postWithMeta).toHaveBeenCalledOnceWith('shop/attributes', { name: 'Velikost', translations: {}, values: ['S', 'M', 'L'].map(name => ({ name, translations: {} })) });
    expect(closed).toEqual([{ saved: { id: 5 } }]);
  });

  /**
   * @description An edited one keeps the ids and sends the new order; the list of the page is not touched before the save; a failure keeps the form.
   * @input  the second value moved up, renamed; the API fails
   * @output PUT in the new order; the given attribute unchanged; still open; one missing English text for the name and one for Bílá
   */
  it('edits an attribute', async () => {
    await setup();
    const { c, closed } = open(colour);
    expect(c.languageTabs[0].count).toBe(2);
    c.move(1, -1);
    c.edited.values[0].name = 'Bílá matná';
    dh().putWithMeta.and.returnValue(throwError(() => new Error('x')));
    c.save();
    expect(dh().putWithMeta.calls.mostRecent().args[1].values.map((value: any) => [value.id, value.name])).toEqual([[2, 'Bílá matná'], [1, 'Černá']]);
    expect([colour.values[1].name, closed, c.saving]).toEqual(['Bílá', [], false] as any);
  });

  /**
   * @description Deleting asks first; without the permissions the window only shows the attribute.
   * @input  no, yes; a person who may only view
   * @output nothing; DELETE and closed; neither Save nor Delete, disabled fields
   */
  it('deletes an attribute', async () => {
    await setup();
    const { c, closed } = open(colour);
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await c.remove();
    expect(dh().deleteWithMeta).not.toHaveBeenCalled();
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    await c.remove();
    expect(dh().deleteWithMeta).toHaveBeenCalledOnceWith('shop/attributes/5');
    expect(closed).toEqual([{ deleted: true }]);
    TestBed.resetTestingModule();
    await setup(['shop-products-view']);
    const view = open(colour);
    expect([view.c.canSave, view.c.canDelete, view.el.querySelectorAll('.attribute-move').length]).toEqual([false, false, 0]);
  });
});
