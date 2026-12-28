/**
 * @file project-key.component.spec.ts
 * @path src/app/apps/helpdesk/admin/project-key/project-key.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ProjectKeyComponent (the key of the button shown once): the copy, the
 *   question before closing without a copy.
 * @dependencies src/testing/admin-test-helpers.ts.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';

import { ProjectKeyComponent } from './project-key.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ProjectKeyComponent (helpdesk)', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ProjectKeyComponent>;
  let closed = 0;

  beforeEach(async () => {
    ctx = createAdminTestContext({ granted: 'all' });
    ctx.i18n.getMergedSection.and.returnValue(new Proxy({}, { get: (_, key) => String(key) }));
    await TestBed.configureTestingModule({ imports: [ProjectKeyComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(ProjectKeyComponent);
    fixture.componentRef.setInput('result', { project: { name: 'E-shop', client: 'Firma' }, key: 'hdp_a_b' });
    closed = 0;
    fixture.componentInstance.closed.subscribe(() => closed++);
    fixture.detectChanges();
  });

  afterEach(() => fixture.destroy());

  /**
   * @description Escape / ✕ without a copy asks first; "Zpět" returns to the key; asked again, the
   *   second time closes.
   * @input requestClose; the back button; requestClose twice.
   * @output The question; the key still shown and not closed; closed once.
   */
  it('asks before closing without a copy', () => {
    const page = fixture.componentInstance;
    expect(document.querySelector('.hpk-key')!.textContent).toBe('hdp_a_b');
    page.requestClose();
    fixture.detectChanges();
    expect(document.querySelector('.hpk-ask')).not.toBeNull();
    page.askingToClose.set(false);
    fixture.detectChanges();
    expect([document.querySelector('.hpk-ask'), closed]).toEqual([null, 0]);
    page.requestClose();
    page.requestClose();
    expect(closed).toBe(1);
  });

  /**
   * @description The key is copied and the window then closes at once; a refusal of the browser says so.
   * @input copy() refused, then allowed; requestClose.
   * @output copy_failed; copied; closed without a question.
   */
  it('copies the key', async () => {
    const page = fixture.componentInstance;
    const write = spyOn(navigator.clipboard, 'writeText').and.rejectWith(new Error('no'));
    await page.copy();
    fixture.detectChanges();
    expect(document.querySelector('.hpk-copied')!.textContent!.trim()).toBe('copy_failed');
    write.and.resolveTo();
    await page.copy();
    fixture.detectChanges();
    expect(write).toHaveBeenCalledWith('hdp_a_b');
    expect(document.querySelector('.hpk-copied')!.textContent!.trim()).toBe('copied');
    page.requestClose();
    expect(closed).toBe(1);
  });
});
