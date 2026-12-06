/**
 * @file server-form.component.spec.ts
 * @path src/app/apps/js-servers/admin/server-form/server-form.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ServerFormComponent: adding (POST, the domain trimmed and lower-cased,
 *   the answer with the key emitted), editing (PUT, the form filled), the checks of the form, the
 *   refusals of the API shown in words, no double save, closing.
 * @dependencies src/testing/admin-test-helpers.ts.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { NEVER, of, throwError } from 'rxjs';

import { ServerFormComponent } from './server-form.component';
import { JsServer } from '../js-servers.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ServerFormComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ServerFormComponent>;
  let el: HTMLElement;
  const server: JsServer = {
    id: 5, name: 'Firma', domain: 'firma.cz', report_id: 'srv_x', is_blocked: false, state: 'ok', secret_rotated_at: null,
    last_report_at: null, last_status: null, last_version: null, last_failed: 0, last_warnings: 0, created_at: null, updated_at: null,
  };
  const texts = new Proxy({}, { get: (_, key) => `js-servers.${String(key)}` });

  beforeEach(async () => {
    ctx = createAdminTestContext({ granted: 'all' });
    ctx.i18n.getMergedSection.and.returnValue(texts);
    await TestBed.configureTestingModule({ imports: [ServerFormComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(ServerFormComponent);
  });

  afterEach(() => fixture.destroy());

  /** Renders the form (adding, or editing the server). */
  const render = (edited: JsServer | null = null) => {
    fixture.componentRef.setInput('server', edited);
    fixture.detectChanges();
    el = document.body;
  };

  /**
   * @description Adding: the title and the button of adding; the name trimmed, the domain trimmed
   *   and lower-cased; POST js-servers/servers; the answer with the key emitted; no second request
   *   while saving.
   * @input Name ' Firma ', domain ' Firma.CZ '; submit twice while the first runs; then it answers.
   * @output Title add_title; one POST { name 'Firma', domain 'firma.cz' }; saved emitted with the answer.
   */
  it('adds a server', () => {
    render();
    const page = fixture.componentInstance;
    const saved: unknown[] = [];
    page.saved.subscribe(result => saved.push(result));
    expect(el.querySelector('.am-title')!.textContent!.trim()).toBe('js-servers.add_title');

    (ctx.dataHandler as any).postQuietly.and.returnValue(NEVER);
    page.name.set(' Firma ');
    page.domain.set(' Firma.CZ ');
    page.submit();
    page.submit();
    expect((ctx.dataHandler as any).postQuietly).toHaveBeenCalledOnceWith('js-servers/servers', { name: 'Firma', domain: 'firma.cz', note: null });
    expect(page.saving()).toBeTrue();

    const answer = { server, credentials: { report_id: 'srv_x', key: 'k', url: 'u', env: 'e' } };
    page.saving.set(false);
    (ctx.dataHandler as any).postQuietly.and.returnValue(of(answer));
    (el.querySelector('form') as HTMLFormElement).dispatchEvent(new Event('submit', { cancelable: true }));
    expect(saved).toEqual([answer]);
    expect(page.saving()).toBeFalse();
  });

  /**
   * @description A domain with diacritics is sent in its ASCII form (the API takes host names only).
   * @input Name 'Pekárna', domain 'Pekárna.cz'.
   * @output POST { name 'Pekárna', domain 'xn--pekrna-rta.cz' }.
   */
  it('sends a domain with diacritics in its ASCII form', () => {
    render();
    const page = fixture.componentInstance;
    (ctx.dataHandler as any).postQuietly.and.returnValue(NEVER);
    page.name.set('Pekárna');
    page.domain.set('Pekárna.cz');
    page.submit();
    expect((ctx.dataHandler as any).postQuietly).toHaveBeenCalledOnceWith('js-servers/servers', { name: 'Pekárna', domain: 'xn--pekrna-rta.cz', note: null });
  });

  /**
   * @description Editing: the form is filled, PUT to the server, the saved server emitted.
   * @input The server Firma / firma.cz; a new name.
   * @output Title edit_title; inputs filled (no note - ''); PUT js-servers/servers/5 { name 'Firma 2',
   *   domain 'firma.cz', note trimmed with its line }; a stored note filled into the form.
   */
  it('edits a server', () => {
    render(server);
    const page = fixture.componentInstance;
    const saved: unknown[] = [];
    page.saved.subscribe(result => saved.push(result));
    expect(el.querySelector('.am-title')!.textContent!.trim()).toBe('js-servers.edit_title');
    expect([page.name(), page.domain(), page.note()]).toEqual(['Firma', 'firma.cz', '']);

    (ctx.dataHandler as any).putQuietly.and.returnValue(of({ ...server, name: 'Firma 2' }));
    page.name.set('Firma 2');
    page.note.set('  Hosting Wedos\nSpravuje Petr ');
    page.submit();
    expect((ctx.dataHandler as any).putQuietly).toHaveBeenCalledWith('js-servers/servers/5', { name: 'Firma 2', domain: 'firma.cz', note: 'Hosting Wedos\nSpravuje Petr' });
    expect(saved).toEqual([{ ...server, name: 'Firma 2' }]);

    fixture.destroy();
    fixture = TestBed.createComponent(ServerFormComponent);
    render({ ...server, note: 'Hosting Wedos' });
    expect(fixture.componentInstance.note()).toBe('Hosting Wedos');
    expect((el.querySelector('textarea[name="note"]') as HTMLTextAreaElement).maxLength).toBe(1000);
  });

  /**
   * @description The checks of the form and the refusals of the API in words: an empty name, a
   *   domain with https://; the limit, a taken domain, an invalid name, anything else.
   * @input The cases above.
   * @output error_name_required, error_domain_invalid (no request); error_limit, error_domain_taken,
   *   error_name_invalid, error_note_invalid, error_save; the message shown as an alert.
   */
  it('explains a refused save', () => {
    render();
    const page = fixture.componentInstance;
    page.submit();
    expect(page.error()).toBe('js-servers.error_name_required');
    page.name.set('Firma');
    page.domain.set('https://firma.cz');
    page.submit();
    expect(page.error()).toBe('js-servers.error_domain_invalid');
    expect((ctx.dataHandler as any).postQuietly).not.toHaveBeenCalled();

    page.domain.set('firma.cz');
    const refuse = (error: object, status = 422) => {
      (ctx.dataHandler as any).postQuietly.and.returnValue(throwError(() => new HttpErrorResponse({ status, error })));
      page.submit();
      return page.error();
    };
    expect(refuse({ error_code: 'SERVER_LIMIT' })).toBe('js-servers.error_limit');
    expect(refuse({ errors: { domain: ['taken'] } })).toBe('js-servers.error_domain_taken');
    expect(refuse({ errors: { name: ['bad'] } })).toBe('js-servers.error_name_invalid');
    expect(refuse({ errors: { note: ['bad'] } })).toBe('js-servers.error_note_invalid');
    expect(refuse({}, 500)).toBe('js-servers.error_save');
    fixture.detectChanges();
    expect(el.querySelector('.jsf-error[role="alert"]')!.textContent!.trim()).toBe('js-servers.error_save');
  });

  /**
   * @description Closing: cancel emits closed; not while saving.
   * @input close(); saving + close().
   * @output closed once.
   */
  it('closes', () => {
    render();
    const page = fixture.componentInstance;
    let closed = 0;
    page.closed.subscribe(() => closed++);
    page.close();
    page.saving.set(true);
    page.close();
    expect(closed).toBe(1);
  });
});
