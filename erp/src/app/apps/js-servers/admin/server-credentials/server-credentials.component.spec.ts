/**
 * @file server-credentials.component.spec.ts
 * @path src/app/apps/js-servers/admin/server-credentials/server-credentials.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ServerCredentialsComponent: the key shown once with the warning and
 *   the steps (the command for the own computer, the `.env` lines, Enter + Ctrl+D, the manual
 *   way); copying the command / the lines (done / refused by the browser); closing.
 * @dependencies src/testing/admin-test-helpers.ts.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';

import { ServerCredentialsComponent } from './server-credentials.component';
import { ServerWithCredentials } from '../js-servers.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ServerCredentialsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ServerCredentialsComponent>;
  const result: ServerWithCredentials = {
    server: { id: 5, name: 'Firma', domain: 'firma.cz', report_id: 'srv_x', is_blocked: false, state: 'never', secret_rotated_at: null,
      last_report_at: null, last_status: null, last_version: null, last_failed: 0, last_warnings: 0, created_at: null, updated_at: null },
    credentials: { report_id: 'srv_x', key: 'abc', url: 'https://c/api/js-servers/report', env: 'STATUS_REPORT_URL=https://c/api/js-servers/report\nSTATUS_REPORT_ID=srv_x\nSTATUS_REPORT_KEY=abc\n' },
  };

  beforeEach(async () => {
    ctx = createAdminTestContext({ granted: 'all' });
    ctx.i18n.getMergedSection.and.returnValue(new Proxy({}, { get: (_, key) => `js-servers.${String(key)}` }));
    await TestBed.configureTestingModule({ imports: [ServerCredentialsComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(ServerCredentialsComponent);
    fixture.componentRef.setInput('result', result);
    fixture.detectChanges();
  });

  afterEach(() => fixture.destroy());

  /**
   * @description The window: the name and domain, the warning that the key is shown once, three
   *   steps - the command for the own computer (with the domain), the `.env` lines, Enter + Ctrl+D -
   *   and the note on the manual way; "Hotovo" closes.
   * @input The key of Firma (firma.cz); click Hotovo.
   * @output Subtitle 'Firma · firma.cz'; warning; command 'ssh -t deploy@firma.cz /srv/app/deploy.sh
   *   report-to'; the env text; 3 steps; credentials_manual; closed once.
   */
  it('shows the key once with the steps and closes', () => {
    const el = document.body;
    let closed = 0;
    fixture.componentInstance.closed.subscribe(() => closed++);

    expect(el.querySelector('.am-subtitle')!.textContent!.trim()).toBe('Firma · firma.cz');
    expect(el.querySelector('.jsc-warning')!.textContent!.trim()).toBe('js-servers.credentials_once');
    expect(el.querySelector('.jsc-command')!.textContent).toBe('ssh -t deploy@firma.cz /srv/app/deploy.sh report-to');
    expect(el.querySelector('.jsc-env')!.textContent).toBe(result.credentials.env);
    expect(el.querySelectorAll('.jsc-steps > li').length).toBe(3);
    expect(el.querySelector('.jsc-manual')!.textContent!.trim()).toBe('js-servers.credentials_manual');
    expect(el.querySelector('.jsc-copied')).toBeNull();
    (el.querySelector('.am-footer .am-btn--primary') as HTMLButtonElement).click();
    expect(closed).toBe(1);
  });

  /**
   * @description Escape / ✕ do not close at once: the footer asks (the key is never shown again);
   *   "Zpět ke klíči" keeps the window, "Zavřít bez klíče" and a second Escape / ✕ close it.
   * @input requestClose(); Back; requestClose(); Close without the key; requestClose() twice; Escape.
   * @output The question (role alert) and its two buttons, no Hotovo; back: Hotovo again, not
   *   closed; closed once by the button, once by the second request; Escape asks.
   */
  it('asks before Escape or ✕ close the key', () => {
    const el = document.body;
    const page = fixture.componentInstance;
    let closed = 0;
    page.closed.subscribe(() => closed++);

    page.requestClose();
    fixture.detectChanges();
    expect(el.querySelector('.jsc-close-ask')!.textContent!.trim()).toBe('js-servers.credentials_close_ask');
    expect(el.querySelector('.jsc-close-ask')!.getAttribute('role')).toBe('alert');
    expect(el.querySelector('.am-footer .am-btn--primary')).toBeNull();
    (el.querySelector('.am-footer .am-btn--secondary') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect([closed, page.askingToClose()]).toEqual([0, false]);
    expect(el.querySelector('.am-footer .am-btn--primary')).not.toBeNull();

    page.requestClose();
    fixture.detectChanges();
    (el.querySelector('.am-footer .am-btn--danger') as HTMLButtonElement).click();
    expect(closed).toBe(1);
    page.askingToClose.set(false);
    page.requestClose();
    page.requestClose();
    expect(closed).toBe(2);

    page.askingToClose.set(false);
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    expect([closed, page.askingToClose()]).toEqual([2, true]);
  });

  /**
   * @description Copying: the command and the lines each by their own button, the note next to the
   *   button used ("Zkopírováno" / how to copy by hand when the browser refuses).
   * @input Copy the command (resolves); the lines (resolves); the lines (rejects).
   * @output writeText(command), note at the command only; writeText(env), note at the lines only;
   *   copy_failed at the lines.
   */
  it('copies the command and the lines', async () => {
    const el = document.body;
    const write = spyOn(navigator.clipboard, 'writeText').and.returnValue(Promise.resolve());
    const notes = () => Array.from(el.querySelectorAll('.jsc-step')).map(step => step.querySelector('.jsc-copied')?.textContent?.trim() ?? null);
    const buttons = el.querySelectorAll('.jsc-copy .am-btn') as NodeListOf<HTMLButtonElement>;

    buttons[0].click();
    await fixture.whenStable();
    fixture.detectChanges();
    expect(write).toHaveBeenCalledWith('ssh -t deploy@firma.cz /srv/app/deploy.sh report-to');
    expect(notes()).toEqual(['js-servers.copied', null, null]);

    await fixture.componentInstance.copy('env');
    fixture.detectChanges();
    expect(write).toHaveBeenCalledWith(result.credentials.env);
    expect(notes()).toEqual([null, 'js-servers.copied', null]);

    write.and.returnValue(Promise.reject(new Error('denied')));
    buttons[1].click();
    await fixture.whenStable();
    fixture.detectChanges();
    expect(fixture.componentInstance.copied()).toEqual({ what: 'env', ok: false });
    expect(el.querySelector('.jsc-copied--failed')!.textContent!.trim()).toBe('js-servers.copy_failed');
  });
});
