/**
 * @file goods-picker.component.spec.ts
 * @path src/app/apps/shop/admin/shared/goods-picker/goods-picker.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the field for choosing goods: searching, keys, closing.
 * @dependencies admin-test-helpers
 */

import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { Observable, of, throwError } from 'rxjs';
import { GoodsPickerComponent, PickedGoods } from './goods-picker.component';
import { createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('GoodsPickerComponent', () => {
  let fixture: ComponentFixture<GoodsPickerComponent>;
  let search: jasmine.Spy<(text: string) => Observable<PickedGoods[]>>;
  let picked: string[];
  const goods = [{ label: 'Lamp (L1)', note: '20 €' }, { label: 'Mug' }];
  const input = () => fixture.nativeElement.querySelector('input') as HTMLInputElement;
  const options = () => [...fixture.nativeElement.querySelectorAll('[role=option]')].map((option: any) => option.textContent.trim().replace(/\s+/g, ' '));
  const key = (name: string) => {
    const event = new KeyboardEvent('keydown', { key: name, cancelable: true, bubbles: true });
    input().dispatchEvent(event);
    fixture.detectChanges();
    return event;
  };
  const type = (text: string) => {
    input().value = text;
    input().dispatchEvent(new Event('input'));
    tick(300);
    fixture.detectChanges();
  };

  beforeEach(async () => {
    const ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [GoodsPickerComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(GoodsPickerComponent);
    search = jasmine.createSpy('search').and.returnValue(of(goods));
    picked = [];
    fixture.componentRef.setInput('fieldId', 'x');
    fixture.componentRef.setInput('selected', 'Old');
    fixture.componentRef.setInput('search', search);
    fixture.componentInstance.picked.subscribe(item => picked.push(item.label));
    fixture.detectChanges();
  });

  /**
   * @description Entering the field offers the first goods; the typed text is searched for once, arrows and Enter choose.
   * @input  focus; "lam" typed; arrow down ×1, Enter
   * @output '' and "lam" searched for; two options with the note; "Mug" picked, the form is not sent, the list closed
   */
  it('searches and chooses by keys', fakeAsync(() => {
    input().dispatchEvent(new Event('focus'));
    tick(300);
    fixture.detectChanges();
    type('lam');
    expect(search.calls.allArgs()).toEqual([[''], ['lam']]);
    expect(options()).toEqual(['Lamp (L1) 20 €', 'Mug']);
    key('ArrowDown');
    expect([input().getAttribute('aria-expanded'), input().getAttribute('aria-activedescendant')]).toEqual(['true', 'x-1']);
    expect(key('Enter').defaultPrevented).toBeTrue();
    expect(picked).toEqual(['Mug']);
    expect([options(), input().value]).toEqual([[], 'Old']);
  }));

  /**
   * @description A click chooses; Escape closes only the list; without a result the field says so, also after a failed search.
   * @input  click on the first goods; Escape; an empty answer; an error
   * @output "Lamp (L1)"; the window does not get the key; the text "nothing" ×2
   */
  it('chooses by a click and tells when nothing was found', fakeAsync(() => {
    type('l');
    fixture.nativeElement.querySelector('[role=option]').click();
    expect(picked).toEqual(['Lamp (L1)']);
    type('l');
    const outside = jasmine.createSpy('outside');
    fixture.nativeElement.addEventListener('keydown', outside);
    key('Escape');
    expect(outside).not.toHaveBeenCalled();
    expect(options()).toEqual([]);
    for (const answer of [of([]), throwError(() => new Error('x'))]) {
      search.and.returnValue(answer);
      type('zzz');
      expect(fixture.nativeElement.querySelector('[role=status]').textContent).toBe('shop-stock.picker_nothing');
    }
  }));
});
