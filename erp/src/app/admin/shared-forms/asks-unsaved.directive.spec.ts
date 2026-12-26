/**
 * @file asks-unsaved.directive.spec.ts
 * @path src/app/admin/shared-forms/asks-unsaved.directive.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of AsksUnsavedDirective - a popup with a form asks before it throws the entered values away.
 * @dependencies AdminModalComponent, src/testing/admin-test-helpers.ts
 */

import { Component } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { AdminTestContext, createAdminTestContext } from '../../../testing/admin-test-helpers';
import { AdminModalComponent } from '../components/admin-modal/admin-modal.component';
import { AsksUnsavedDirective } from './asks-unsaved.directive';

@Component({
  standalone: true,
  imports: [AdminModalComponent, AsksUnsavedDirective],
  template: `<app-admin-modal heading="Form" [asksUnsaved]="asks" #frame (dismissed)="closed = closed + 1"><input><button class="cancel" (click)="frame.requestClose()"></button></app-admin-modal>`
})
class HostComponent {
  asks = true;
  closed = 0;
}

describe('AsksUnsavedDirective', () => {
  let ctx: AdminTestContext;

  beforeEach(() => {
    ctx = createAdminTestContext();
    TestBed.configureTestingModule({ imports: [HostComponent], providers: ctx.providers });
  });

  /**
   * @description An untouched popup closes at once; after typing the close button, Escape and the cancel button ask; keeping it open keeps the
   *   question for the next time; where there is no form now, nothing is asked.
   * @input  close; type; cancel (no), close (yes), close; then asks = false, type, close
   * @output closed 1; asked twice, closed 2; closed 3 without a question; closed 4 without a question
   */
  it('asks only when something was entered', async () => {
    const fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const click = async (selector: string) => { el.querySelector<HTMLElement>(selector)!.click(); await fixture.whenStable(); };
    const type = () => el.querySelector('input')!.dispatchEvent(new Event('input', { bubbles: true }));
    await click('.am-close');
    expect(fixture.componentInstance.closed).toBe(1);
    type();
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await click('.cancel');
    expect([fixture.componentInstance.closed, ctx.confirm.open.calls.count()]).toEqual([1, 1]);
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    await click('.am-close');
    await click('.am-close');
    expect([fixture.componentInstance.closed, ctx.confirm.open.calls.count()]).toEqual([3, 2]);
    fixture.componentInstance.asks = false;
    fixture.changeDetectorRef.markForCheck();
    fixture.detectChanges();
    type();
    await click('.am-close');
    expect([fixture.componentInstance.closed, ctx.confirm.open.calls.count()]).toEqual([4, 2]);
  });
});
