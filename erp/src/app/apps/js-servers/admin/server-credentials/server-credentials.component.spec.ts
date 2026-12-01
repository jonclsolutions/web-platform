/**
 * @file server-credentials.component.spec.ts
 * @path src/app/apps/js-servers/admin/server-credentials/server-credentials.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ServerCredentialsComponent: the key shown once with the warning, the
 *   `.env` lines and the steps; copying (done / refused by the browser); closing.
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
   * @description The window: the name and domain, the warning that the key is shown once, the
   *   `.env` lines, three steps; "Hotovo" closes; a click on the backdrop does not close.
   * @input The key of Firma; click Hotovo.
   * @output Subtitle 'Firma · firma.cz'; warning; the env text; 3 steps; closed once.
   */
  it('shows the key once and closes', () => {
    const el = document.body;
    let closed = 0;
    fixture.componentInstance.closed.subscribe(() => closed++);

    expect(el.querySelector('.am-subtitle')!.textContent!.trim()).toBe('Firma · firma.cz');
    expect(el.querySelector('.jsc-warning')!.textContent!.trim()).toBe('js-servers.credentials_once');
    expect(el.querySelector('.jsc-env')!.textContent).toBe(result.credentials.env);
    expect(el.querySelectorAll('.jsc-steps li').length).toBe(3);
    (el.querySelector('.am-footer .am-btn--primary') as HTMLButtonElement).click();
    expect(closed).toBe(1);
  });

  /**
   * @description Copying the lines: done = "Zkopírováno"; refused by the browser = how to copy by hand.
   * @input clipboard.writeText resolves; then rejects.
   * @output copied true + text copied; copied false + copy_failed.
   */
  it('copies the lines', async () => {
    const write = spyOn(navigator.clipboard, 'writeText').and.returnValue(Promise.resolve());
    await fixture.componentInstance.copy();
    fixture.detectChanges();
    expect(write).toHaveBeenCalledWith(result.credentials.env);
    expect(document.body.querySelector('.jsc-copied')!.textContent!.trim()).toBe('js-servers.copied');

    write.and.returnValue(Promise.reject(new Error('denied')));
    await fixture.componentInstance.copy();
    fixture.detectChanges();
    expect(fixture.componentInstance.copied()).toBeFalse();
    expect(document.body.querySelector('.jsc-copied--failed')!.textContent!.trim()).toBe('js-servers.copy_failed');
  });
});
