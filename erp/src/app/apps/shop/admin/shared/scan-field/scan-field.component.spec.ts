/**
 * @file scan-field.component.spec.ts
 * @path src/app/apps/shop/admin/shared/scan-field/scan-field.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the field of a scanner.
 * @dependencies ScanFieldComponent
 */

import { TestBed } from '@angular/core/testing';
import { ScanFieldComponent } from './scan-field.component';

describe('ScanFieldComponent', () => {
  /**
   * @description Enter hands the code over, empties the field and does not send the form; the answer is told.
   * @input  "96385074" and Enter; Enter in the empty field; a refusal
   * @output the code once; an empty field; the default prevented; the text as an error
   */
  it('hands the codes over', async () => {
    await TestBed.configureTestingModule({ imports: [ScanFieldComponent] }).compileComponents();
    const fixture = TestBed.createComponent(ScanFieldComponent);
    const c = fixture.componentInstance;
    fixture.componentRef.setInput('fieldId', 'scan');
    fixture.componentRef.setInput('label', 'Code');
    fixture.componentRef.setInput('answer', { ok: false, text: 'Unknown' });
    fixture.detectChanges();
    const codes: string[] = [];
    c.scanned.subscribe(code => codes.push(code));
    const event = new Event('keydown', { cancelable: true });
    c.text = '96385074';
    c.read(event);
    c.read(event);
    expect([codes, c.text, event.defaultPrevented]).toEqual([['96385074'], '', true] as any);
    expect(fixture.nativeElement.querySelector('.stock-hint--error').textContent).toBe('Unknown');
  });
});
