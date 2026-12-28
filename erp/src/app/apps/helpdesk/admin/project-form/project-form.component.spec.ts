/**
 * @file project-form.component.spec.ts
 * @path src/app/apps/helpdesk/admin/project-form/project-form.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ProjectFormComponent (Helpdesk → Projekty): adding and editing, the
 *   contacts, the checks of the form, the texts of a refused save.
 * @dependencies src/testing/admin-test-helpers.ts.
 */

import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { NEVER, of, throwError } from 'rxjs';

import { ProjectFormComponent } from './project-form.component';
import { HelpdeskProject } from '../helpdesk.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ProjectFormComponent (helpdesk)', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ProjectFormComponent>;
  const project = {
    id: 5, public_id: 'hdp_x', name: 'E-shop', client: 'Firma', type: 'mobile', domain: 'firma.cz', note: 'Volat', status: 'open', is_closed: false,
    contacts: [{ name: 'Jana', email: 'jana@firma.cz' }],
  } as HelpdeskProject;

  beforeEach(async () => {
    ctx = createAdminTestContext({ granted: 'all' });
    ctx.i18n.getMergedSection.and.returnValue(new Proxy({}, { get: (_, key) => String(key) }));
    await TestBed.configureTestingModule({ imports: [ProjectFormComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(ProjectFormComponent);
  });

  afterEach(() => fixture.destroy());

  /** Renders the window (adding, or editing the project). */
  const render = (edited: HelpdeskProject | null = null): ProjectFormComponent => {
    fixture.componentRef.setInput('project', edited);
    fixture.detectChanges();
    return fixture.componentInstance;
  };

  /**
   * @description Adding: the values trimmed, the domain in its ASCII form, the addresses lower-cased,
   *   an empty row of the contacts left out; one request while saving; the window does not close
   *   while saving; the answer emitted.
   * @input Name ' E-shop ', domain ' Pekárna.cz ', contacts Jana + an empty row; submit twice, close.
   * @output One POST helpdesk/projects with the clean values; not closed; saved with the answer.
   */
  it('adds a project', async () => {
    const page = render();
    const saved: unknown[] = [];
    let closed = 0;
    page.saved.subscribe(p => saved.push(p));
    page.closed.subscribe(() => closed++);
    page.name.set(' E-shop ');
    page.client.set('Firma');
    page.domain.set(' Pekárna.cz ');
    page.addContact();
    page.addContact();
    page.setContact(0, { name: ' Jana ' });
    page.setContact(0, { email: ' Jana@Firma.cz ' });
    fixture.detectChanges();
    expect(document.querySelectorAll('.hpf-contact').length).toBe(2);

    (ctx.dataHandler as any).postQuietly.and.returnValue(NEVER);
    page.submit();
    page.submit();
    page.close();
    expect((ctx.dataHandler as any).postQuietly).toHaveBeenCalledOnceWith('helpdesk/projects', {
      name: 'E-shop', client: 'Firma', type: 'web', domain: 'xn--pekrna-rta.cz', note: null, contacts: [{ name: 'Jana', email: 'jana@firma.cz' }],
    });
    expect(closed).toBe(0);

    page.saving.set(false);
    (ctx.dataHandler as any).postQuietly.and.returnValue(of(project));
    page.submit(new Event('submit'));
    expect(saved).toEqual([project]);
    ctx.confirm.open.and.resolveTo(true);
    await page.close();
    expect(closed).toBe(1);
  });

  /**
   * @description Editing: the form filled, the whole list of the contacts sent, the domain cleared.
   * @input The project with Jana; Jana removed, the domain emptied, submit.
   * @output PUT helpdesk/projects/5 with contacts [] and domain null.
   */
  it('edits a project', () => {
    const page = render(project);
    expect([page.name(), page.type(), page.note(), page.contacts().length]).toEqual(['E-shop', 'mobile', 'Volat', 1]);
    page.removeContact(0);
    page.domain.set('');
    page.submit();
    expect((ctx.dataHandler as any).putQuietly).toHaveBeenCalledOnceWith('helpdesk/projects/5',
      { name: 'E-shop', client: 'Firma', type: 'mobile', domain: null, note: 'Volat', contacts: [] });
  });

  /**
   * @description The first problem is shown and nothing is sent; at most 20 contacts.
   * @input No name; no client; a domain with https; a contact without an e-mail; the same e-mail
   *   twice; 25 × addContact.
   * @output error_name, error_client, error_domain, error_contact, error_contact_twice; no request; 20 rows.
   */
  it('checks the values', () => {
    const page = render();
    const problem = (): string | null => {
      page.submit();
      return page.error();
    };
    expect(problem()).toBe('error_name');
    page.name.set('A');
    expect(problem()).toBe('error_client');
    page.client.set('B');
    page.domain.set('https://firma.cz');
    expect(problem()).toBe('error_domain');
    page.domain.set('');
    page.contacts.set([{ name: 'Jana', email: 'jana' }]);
    expect(problem()).toBe('error_contact');
    page.contacts.set([{ name: 'Jana', email: 'a@b.cz' }, { name: 'Eva', email: 'A@b.cz' }]);
    expect(problem()).toBe('error_contact_twice');
    expect((ctx.dataHandler as any).postQuietly).not.toHaveBeenCalled();
    for (let i = 0; i < 25; i++) page.addContact();
    expect(page.contacts().length).toBe(20);
  });

  /**
   * @description A refused save keeps the window with its reason.
   * @input 422 PROJECT_LIMIT; 422 with errors; 500.
   * @output error_limit; error_invalid; error_save; not saving.
   */
  it('shows a refused save', () => {
    const page = render();
    page.name.set('A');
    page.client.set('B');
    for (const [error, text] of [[{ status: 422, error: { error_code: 'PROJECT_LIMIT' } }, 'error_limit'], [{ status: 422, error: { errors: {} } }, 'error_invalid'], [{ status: 500 }, 'error_save']] as const) {
      (ctx.dataHandler as any).postQuietly.and.returnValue(throwError(() => error));
      page.submit();
      expect([page.error(), page.saving()]).toEqual([text, false]);
    }
  });

  /**
   * @description Closing asks only with changed values; "Zpět" keeps the window.
   * @input The project untouched; a changed name and the question refused.
   * @output Closed without a question; asked once and not closed.
   */
  it('asks before throwing the changes away', async () => {
    const page = render(project);
    let closed = 0;
    page.closed.subscribe(() => closed++);
    await page.close();
    expect([closed, ctx.confirm.open.calls.count()]).toEqual([1, 0]);
    page.name.set('Jiný');
    ctx.confirm.open.and.resolveTo(false);
    await page.close();
    expect([closed, ctx.confirm.open.calls.count()]).toEqual([1, 1]);
  });

  /**
   * @description Typing clears the message; adding a person moves to its name, removing to the button.
   * @input A refused form and typing; addContact; removeContact.
   * @output No message; the focus in the new row; on "Přidat člověka".
   */
  it('leads the focus and clears the message', fakeAsync(() => {
    const page = render();
    page.submit();
    fixture.detectChanges();
    document.querySelector('.hpf-form [name=name]')!.dispatchEvent(new Event('input', { bubbles: true }));
    expect(page.error()).toBeNull();
    page.addContact();
    fixture.detectChanges();
    tick();
    expect(document.activeElement).toBe(document.querySelector('.hpf-contact input'));
    page.removeContact(0);
    fixture.detectChanges();
    tick();
    expect(document.activeElement).toBe(document.querySelector('.hpf-add'));
  }));
});
