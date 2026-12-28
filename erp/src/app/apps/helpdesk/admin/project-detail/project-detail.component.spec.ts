/**
 * @file project-detail.component.spec.ts
 * @path src/app/apps/helpdesk/admin/project-detail/project-detail.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ProjectDetailComponent (Helpdesk → detail of a project): what a manager
 *   and a reader see, the support code, the key, closing, deletion, a missing project.
 * @dependencies src/testing/admin-test-helpers.ts.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ActivatedRoute, Router, convertToParamMap } from '@angular/router';
import { of, throwError } from 'rxjs';

import { ProjectDetailComponent } from './project-detail.component';
import { HelpdeskProject } from '../helpdesk.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ProjectDetailComponent (helpdesk)', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ProjectDetailComponent>;
  let el: HTMLElement;
  const project = (patch: Partial<HelpdeskProject> = {}): HelpdeskProject => ({
    id: 5, public_id: 'hdp_x', name: 'E-shop', client: 'Firma', type: 'web', domain: 'firma.cz', note: 'Volat', status: 'open', is_closed: false, closed_at: null,
    connection: 'code', key_changed_at: null, key_used_at: null, support_code: 'JS-AAAA-BBBB', support_code_changed_at: null,
    contacts: [{ name: 'Jana', email: 'jana@firma.cz' }], created_at: null, updated_at: null, ...patch,
  });

  /** Creates the page of project 5 for an account with the permissions. */
  const create = async (answer: unknown = of(project()), granted: string[] | 'all' = 'all') => {
    ctx = createAdminTestContext({ granted });
    ctx.i18n.getMergedSection.and.returnValue(new Proxy({}, { get: (_, key) => String(key) }));
    ctx.i18n.getValue.and.callFake((path: string) => path);
    (ctx.dataHandler as any).getQuietly.and.returnValue(answer);
    ctx.confirm.open.and.resolveTo(true);
    await TestBed.configureTestingModule({
      imports: [ProjectDetailComponent],
      providers: [...ctx.providers, { provide: ActivatedRoute, useValue: { snapshot: { paramMap: convertToParamMap({ id: '5' }) } } }],
    }).compileComponents();
    fixture = TestBed.createComponent(ProjectDetailComponent);
    fixture.detectChanges();
    el = fixture.nativeElement;
  };

  afterEach(() => fixture.destroy());

  /**
   * @description A manager sees the code, the key, the people and the note; a reader neither the code
   *   nor any button; a missing project and a failed load say so.
   * @input The project for a manager; without support_code for an account with only
   *   helpdesk-projects-view; 404; 500.
   * @output The code, 1 contact, the note; no code, menu or buttons; not_found; load_failed.
   */
  it('shows the project by the permissions', async () => {
    await create();
    expect(el.querySelector('.hpd-code')!.textContent).toBe('JS-AAAA-BBBB');
    expect(el.querySelectorAll('.hpd-contacts li').length).toBe(1);
    expect(el.querySelector('.hpd-note')!.textContent).toBe('Volat');
    expect(el.querySelector('app-action-menu-builder')).not.toBeNull();
    fixture.destroy();
    TestBed.resetTestingModule();

    await create(of(project({ support_code: undefined })), ['helpdesk-projects-view']);
    expect(el.querySelector('.hpd-code')).toBeNull();
    expect(el.querySelector('app-action-menu-builder')).toBeNull();
    expect(el.querySelectorAll('.hpd-buttons').length).toBe(0);
    fixture.destroy();
    TestBed.resetTestingModule();

    await create(throwError(() => ({ status: 404 })));
    expect(el.querySelector('.ss-note--fail')!.textContent!.trim()).toBe('not_found');
    fixture.destroy();
    TestBed.resetTestingModule();

    await create(throwError(() => ({ status: 500 })));
    expect(el.querySelector('.ss-note--fail')!.textContent).toContain('load_failed');
  });

  /**
   * @description The first key without a question, a new one and its removal after one; the key is
   *   given to the window that shows it once. A new code only after a confirmation.
   * @input renewKey (connection code); renewKey refused in the question; removeKey; renewCode refused,
   *   then confirmed.
   * @output POST …/key once without a question; no second request; DELETE …/key; one POST …/code and
   *   the new code shown.
   */
  it('changes the key and the code', async () => {
    await create();
    const page = fixture.componentInstance;
    ctx.dataHandler.post.and.returnValue(of({ project: project({ connection: 'button' }), key: 'k' }) as any);
    await page.renewKey();
    expect(ctx.confirm.open).not.toHaveBeenCalled();
    expect(ctx.dataHandler.post).toHaveBeenCalledOnceWith('helpdesk/projects/5/key', {});
    expect(page.newKey()!.key).toBe('k');
    page.newKey.set(null);

    ctx.confirm.open.and.resolveTo(false);
    await page.renewKey();
    await page.renewCode();
    expect(ctx.dataHandler.post).toHaveBeenCalledTimes(1);

    ctx.confirm.open.and.resolveTo(true);
    (ctx.dataHandler as any).delete.and.returnValue(of(project()));
    await page.removeKey();
    expect((ctx.dataHandler as any).delete).toHaveBeenCalledOnceWith('helpdesk/projects/5/key');
    expect(page.project()!.connection).toBe('code');

    ctx.dataHandler.post.and.returnValue(of(project({ support_code: 'JS-CCCC-DDDD' })) as any);
    await page.renewCode();
    fixture.detectChanges();
    expect(el.querySelector('.hpd-code')!.textContent).toBe('JS-CCCC-DDDD');
  });

  /**
   * @description The menu: edit opens the form, close sends the opposite state, delete goes back to
   *   the list; a failure frees the page; an unknown action does nothing.
   * @input edit + saved; close; delete failing, then done; 'x'.
   * @output The new name; PUT …/closed { closed: true } and the notice; busy false; navigation to the list.
   */
  it('runs the actions of the menu', async () => {
    await create();
    const page = fixture.componentInstance;
    const navigate = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
    await page.onAction('edit');
    expect(page.editing()).toBeTrue();
    page.onSaved(project({ name: 'Nový' }));
    expect([page.editing(), page.project()!.name]).toEqual([false, 'Nový']);

    (ctx.dataHandler as any).put.and.returnValue(of(project({ is_closed: true, status: 'closed' })));
    await page.onAction('close');
    fixture.detectChanges();
    expect((ctx.dataHandler as any).put).toHaveBeenCalledOnceWith('helpdesk/projects/5/closed', { closed: true });
    expect(el.querySelector('.ss-note')!.textContent).toBe('note_closed');
    expect(page.actions[1].label).toBe('action_reopen');
    // the list shows the change when going back
    expect(ctx.genericTable.invalidateEndpoint).toHaveBeenCalledWith('helpdesk/projects');

    (ctx.dataHandler as any).delete.and.returnValue(throwError(() => ({ status: 403 })));
    await page.onAction('delete');
    expect([page.busy(), navigate.calls.count()]).toEqual([false, 0]);
    (ctx.dataHandler as any).delete.and.returnValue(of(null));
    await page.onAction('delete');
    expect(navigate).toHaveBeenCalledOnceWith(['/admin/helpdesk/projects']);
    await page.onAction('x');
    expect(navigate).toHaveBeenCalledTimes(1);
  });

  /**
   * @description The support code is copied; a refusal of the browser says so.
   * @input copyCode() allowed, then refused.
   * @output copied; copy_failed.
   */
  it('copies the support code', async () => {
    await create();
    const write = spyOn(navigator.clipboard, 'writeText').and.resolveTo();
    await fixture.componentInstance.copyCode();
    fixture.detectChanges();
    expect(write).toHaveBeenCalledOnceWith('JS-AAAA-BBBB');
    expect(el.querySelector('.hpd-copied')!.textContent!.trim()).toBe('copied');
    write.and.rejectWith(new Error('no'));
    await fixture.componentInstance.copyCode();
    fixture.detectChanges();
    expect(el.querySelector('.hpd-copied')!.textContent!.trim()).toBe('copy_failed');
  });
});
