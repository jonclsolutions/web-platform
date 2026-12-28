/**
 * @file ticket-detail.component.spec.ts
 * @path src/app/apps/helpdesk/admin/ticket-detail/ticket-detail.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of TicketDetailComponent (Helpdesk → detail of a report): what a reader and
 *   a manager see, the state and the priority, an answer and a note, leaving, deletion.
 * @dependencies src/testing/admin-test-helpers.ts.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ActivatedRoute, Router, convertToParamMap } from '@angular/router';
import { of, throwError } from 'rxjs';

import { TicketDetailComponent } from './ticket-detail.component';
import { HelpdeskTicket } from '../helpdesk.models';
import { UploadRulesService } from '../../../../shared/services/upload-rules.service';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('TicketDetailComponent (helpdesk)', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<TicketDetailComponent>;
  let page: TicketDetailComponent;
  const el = () => fixture.nativeElement as HTMLElement;
  const ticket = (patch: Partial<HelpdeskTicket> = {}): HelpdeskTicket => ({
    id: 5, number: 'HD-2026-0005', project_id: 1, project_name: 'E-shop', client: 'Firma', source: 'code', is_verified: false, type: 'bug', impact: 'blocked', priority: 'normal', status: 'new',
    summary: 'x', reporter_name: 'Petr', reporter_email: 'petr@firma.cz', created_at: '2026-12-27T10:00:00+01:00', updated_at: '2026-12-27T10:00:00+01:00', resolved_at: null,
    description: 'Košík', attachments: [], messages: [
      { id: 1, author: 'team', author_name: 'Eva', is_internal: true, body: 'poznámka', attachments: [], created_at: '2026-12-27T10:00:00+01:00' },
      { id: 2, author: 'team', author_name: 'Eva', is_internal: false, body: 'odpověď', attachments: [{ id: 9, original_filename: 'a.pdf', size_bytes: 1, download_url: '/d', view_url: null }], created_at: '2026-12-27T10:00:00+01:00' },
    ], ...patch,
  });

  /** Creates the page of report 5 for an account with the permissions. */
  const create = async (answer: unknown = of(ticket()), granted: string[] | 'all' = 'all') => {
    ctx = createAdminTestContext({ granted });
    ctx.i18n.getMergedSection.and.returnValue(new Proxy({}, { get: (_, key) => String(key) }));
    ctx.i18n.getValue.and.callFake((path: string) => path);
    (ctx.dataHandler as any).getQuietly.and.returnValue(answer);
    ctx.confirm.open.and.resolveTo(true);
    await TestBed.configureTestingModule({
      imports: [TicketDetailComponent],
      providers: [...ctx.providers, { provide: ActivatedRoute, useValue: { snapshot: { paramMap: convertToParamMap({ id: '5' }) } } }, { provide: UploadRulesService, useValue: { rules: () => of(null) } }],
    }).compileComponents();
    fixture = TestBed.createComponent(TicketDetailComponent);
    page = fixture.componentInstance;
    fixture.detectChanges();
  };

  afterEach(() => fixture.destroy());

  /**
   * @description The report with its messages, the note marked; a reader has no form, select nor menu;
   *   a missing report says so.
   * @input The report for a manager; for a reader; 404.
   * @output 3 messages, 1 note, the unverified label, the file link; no form / select / menu; not_found.
   */
  it('shows the report by the permissions', async () => {
    await create();
    expect([el().querySelectorAll('.htd-message').length, el().querySelectorAll('.htd-message--note').length, el().querySelectorAll('.htd-unverified').length]).toEqual([3, 1, 1]);
    expect(el().querySelector('.htd-files a')!.getAttribute('href')).toBe('/d');
    expect(page.subtitle).toBe('E-shop · Firma');
    fixture.destroy();
    TestBed.resetTestingModule();
    await create(of(ticket({ project_name: null })), ['helpdesk-tickets-view']);
    expect([el().querySelector('form'), el().querySelector('select'), el().querySelector('app-action-menu-builder')]).toEqual([null, null, null]);
    expect(page.subtitle).toBe('helpdesk-tickets.general');
    fixture.destroy();
    TestBed.resetTestingModule();
    await create(throwError(() => ({ status: 404 })));
    expect(el().querySelector('.ss-note--fail')!.textContent!.trim()).toBe('not_found');
  });

  /**
   * @description Another state at once, resolving after a question; a refusal or a failure puts the
   *   select back; the priority; the list drops its cache.
   * @input waiting; resolved refused, then failing; priority high.
   * @output PUT { status } once; the select back on 'waiting' twice; PUT { priority }; invalidateEndpoint.
   */
  it('changes the state and the priority', async () => {
    await create();
    const put = (ctx.dataHandler as any).put;
    put.and.returnValue(of(ticket({ status: 'waiting' })));
    await page.setStatus('waiting');
    expect(put).toHaveBeenCalledOnceWith('helpdesk/tickets/5', { status: 'waiting' });
    expect(ctx.confirm.open).not.toHaveBeenCalled();
    expect(ctx.genericTable.invalidateEndpoint).toHaveBeenCalledWith('helpdesk/tickets');

    const select = { value: 'resolved' } as HTMLSelectElement;
    ctx.confirm.open.and.resolveTo(false);
    await page.setStatus('resolved', select);
    expect([select.value, put.calls.count()]).toEqual(['waiting', 1]);
    ctx.confirm.open.and.resolveTo(true);
    put.and.returnValue(throwError(() => ({ status: 500 })));
    select.value = 'resolved';
    await page.setStatus('resolved', select);
    expect([select.value, page.busy()]).toEqual(['waiting', false]);
    put.and.returnValue(of(ticket({ priority: 'high' })));
    page.setPriority('high');
    expect(put.calls.mostRecent().args[1]).toEqual({ priority: 'high' });
  });

  /**
   * @description An answer goes with its next state and files, a note without a state; the form is
   *   empty after; a failure keeps the text; an empty text is not sent.
   * @input ' '; an answer with waiting and a file; a failing one; a note with a chosen state.
   * @output No request; the body of each; '' after success; the text kept.
   */
  it('sends an answer and a note', async () => {
    await create();
    const upload = (ctx.dataHandler as any).upload;
    upload.and.returnValue(of(ticket({ status: 'waiting' })));
    page.body.set('  ');
    page.send();
    expect(upload).not.toHaveBeenCalled();
    page.body.set(' Díváme se ');
    page.nextStatus.set('waiting');
    page.onFiles([new File(['x'], 'a.png')]);
    page.send();
    const sent = () => upload.calls.mostRecent().args[1] as FormData;
    expect(upload.calls.mostRecent().args[0]).toBe('helpdesk/tickets/5/messages');
    expect([sent().get('body'), sent().get('is_internal'), sent().get('status'), sent().getAll('attachments[]').length]).toEqual(['Díváme se', '0', 'waiting', 1]);
    expect([page.body(), page.nextStatus(), page.ticket()!.status]).toEqual(['', '', 'waiting']);

    upload.and.returnValue(throwError(() => ({ status: 500 })));
    page.body.set('Znovu');
    page.internal.set(true);
    page.nextStatus.set('resolved');
    page.send();
    expect([sent().get('is_internal'), sent().get('status'), page.body(), page.busy()]).toEqual(['1', null, 'Znovu', false]);
  });

  /**
   * @description Leaving asks only with a written text or files; deletion after a question goes to
   *   the list and does not ask about the text again.
   * @input Nothing; a text and the question refused; delete refused, then confirmed; 'x'.
   * @output true; false; no request, then DELETE and the list; leaving without a question.
   */
  it('guards the text and deletes', async () => {
    await create();
    const remove = (ctx.dataHandler as any).delete;
    expect(page.confirmLeave()).toBeTrue();
    page.body.set('Text');
    ctx.confirm.open.and.resolveTo(false);
    expect(await page.confirmLeave()).toBeFalse();
    await page.onAction('x');
    await page.onAction('delete');
    expect(remove).not.toHaveBeenCalled();
    ctx.confirm.open.and.resolveTo(true);
    remove.and.returnValue(of(null));
    const navigate = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
    await page.onAction('delete');
    expect(remove).toHaveBeenCalledOnceWith('helpdesk/tickets/5');
    expect(navigate).toHaveBeenCalledOnceWith(['/admin/helpdesk/tickets']);
    expect(page.confirmLeave()).toBeTrue();
  });
});
