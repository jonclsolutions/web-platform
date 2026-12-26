/**
 * @file variant-attributes.component.spec.ts
 * @path src/app/apps/shop/admin/products/variant-attributes/variant-attributes.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the attributes of a product.
 * @dependencies admin-test-helpers
 */

import { TestBed } from '@angular/core/testing';
import { VariantAttributesComponent } from './variant-attributes.component';
import { createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('VariantAttributesComponent', () => {
  const attributes = [{ id: 1, name: 'Barva', values: [{ id: 10, name: 'Černá' }, { id: 11, name: 'Bílá' }] }, { id: 2, name: 'Velikost', values: [{ id: 20, name: 'M' }] }, { id: 3, name: 'Střih', values: [] }, { id: 4, name: 'Délka', values: [] }];

  /**
   * @description Only the missing combinations are created; a deleted variant does not count; at most three attributes.
   * @input  Barva and Velikost; black M exists, white M is being deleted; both colours and M ticked; created; a third attribute chosen
   * @output one missing (Bílá - M); handed over, the ticks gone; the fourth attribute cannot be ticked
   */
  it('offers the missing variants', async () => {
    await TestBed.configureTestingModule({ imports: [VariantAttributesComponent], providers: createAdminTestContext().providers }).compileComponents();
    const fixture = TestBed.createComponent(VariantAttributesComponent);
    const c = fixture.componentInstance;
    fixture.componentRef.setInput('attributes', attributes);
    fixture.componentRef.setInput('chosen', [1, 2]);
    fixture.componentRef.setInput('variants', [{ values: { 1: 10, 2: 20 } }, { values: { 1: 11, 2: 20 }, _delete: true }]);
    fixture.detectChanges();
    expect(c.missing).toEqual([]);
    [[1, 10], [1, 11], [2, 20], [1, 10], [1, 10]].forEach(([attribute, value]) => c.tick(attribute, value));
    const created: any[] = [];
    c.created.subscribe(rows => created.push(rows));
    c.create();
    expect(created).toEqual([[{ name: 'Bílá - M', values: { 1: 11, 2: 20 } }]]);
    expect(c.ticked).toEqual({});
    fixture.componentRef.setInput('chosen', [1, 2, 3]);
    fixture.detectChanges();
    expect(Array.from<HTMLInputElement>(fixture.nativeElement.querySelectorAll('.attribute-choice input')).slice(0, 4).map(input => input.disabled)).toEqual([false, false, false, true]);
  });
});
