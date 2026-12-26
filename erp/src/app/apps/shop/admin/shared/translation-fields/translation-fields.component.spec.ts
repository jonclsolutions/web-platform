/**
 * @file translation-fields.component.spec.ts
 * @path src/app/apps/shop/admin/shared/translation-fields/translation-fields.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the fields of the texts in one language.
 * @dependencies admin-test-helpers
 */

import { TestBed } from '@angular/core/testing';
import { TranslationFieldsComponent } from './translation-fields.component';
import { Translations } from '../translations';
import { createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('TranslationFieldsComponent', () => {
  const open = async (texts: Translations | null) => {
    const ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [TranslationFieldsComponent], providers: ctx.providers }).compileComponents();
    const fixture = TestBed.createComponent(TranslationFieldsComponent);
    fixture.componentRef.setInput('idPrefix', 'product');
    fixture.componentRef.setInput('lang', 'en');
    fixture.componentRef.setInput('fields', [
      { key: 'name', label: 'Name', source: 'Hrnek', max: 200 }, { key: 'description', label: 'Description', source: 'Velký', max: 2000, multiline: true }, { key: 'safety_info', label: 'Safety', source: null, max: 2000 },
    ]);
    fixture.componentRef.setInput('texts', texts);
    fixture.detectChanges();
    const changes: Translations[] = [];
    fixture.componentInstance.textsChange.subscribe(value => changes.push(value));
    return { fixture, changes, field: (id: string) => fixture.nativeElement.querySelector('#product-' + id) as HTMLInputElement | null };
  };

  /**
   * @description A field per Czech text with that text shown; a change keeps the other languages and fields.
   * @input  a name in English and German; another English name typed
   * @output an input and a textarea, no field without a source; the changed English name, the German one kept
   */
  it('edits the texts of a language', async () => {
    const { fixture, changes, field } = await open({ name: { en: 'Mug', de: 'Tasse' } });
    await fixture.whenStable();
    expect([field('name')!.value, field('description')!.tagName, field('safety_info')]).toEqual(['Mug', 'TEXTAREA', null]);
    expect(fixture.nativeElement.textContent).toContain('Hrnek');
    field('name')!.value = 'Big mug';
    field('name')!.dispatchEvent(new Event('input'));
    expect(changes).toEqual([{ name: { en: 'Big mug', de: 'Tasse' } }]);
  });
});
