/**
 * @file helpdesk-ticket.component.spec.ts
 * @path src/app/apps/helpdesk/public/ticket/helpdesk-ticket.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the reports on the page of the client: the list (HelpdeskTicketsComponent)
 *   and one report with an answer (HelpdeskTicketComponent).
 * @dependencies src/testing/public-test-helpers.ts.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { HelpdeskTicketComponent } from './helpdesk-ticket.component';
import { HelpdeskTicketsComponent } from '../tickets/helpdesk-tickets.component';
import { HelpdeskPublicService, PublicTicket } from '../helpdesk-public.service';
import { UploadRulesService } from '../../../../shared/services/upload-rules.service';
import { createPublicPageContext, textOf } from '../../../../../testing/public-test-helpers';

describe('Reports of the client (helpdesk)', () => {
  let fixture: ComponentFixture<any>;
  let service: jasmine.SpyObj<HelpdeskPublicService>;
  const el = () => fixture.nativeElement as HTMLElement;
  const TEXTS = { status_new: 'Přijaté', status_resolved: 'Vyřešené', general: 'Obecný dotaz', team: 'Podpora', empty: 'Nic', answer_reopens: 'Znovu otevřeme', answer_sent: 'Odesláno' };
  const ERRORS = { load: 'Nejde načíst', ticket: 'Není tu', answer: 'Napište', expired_answer: 'Vypršelo', generic: 'Chyba' };
  const ticket = (patch: Partial<PublicTicket> = {}): PublicTicket => ({
    number: 'HD-2026-0001', project_name: 'E-shop', type: 'bug', impact: 'limited', status: 'new', summary: 'Košík', reporter_name: 'Jana', created_at: '2026-12-27T10:00:00+01:00',
    updated_at: '2026-12-27T10:00:00+01:00', description: 'Košík nejde', attachments: [], messages: [{ author: 'team', author_name: '', body: 'Díváme se', attachments: [], created_at: '2026-12-27T11:00:00+01:00' }], ...patch,
  });

  /** Creates a component with its inputs. */
  const create = (component: any, inputs: Record<string, unknown>) => {
    fixture = TestBed.createComponent(component);
    for (const [name, value] of Object.entries({ texts: TEXTS, errorTexts: ERRORS, ...inputs })) fixture.componentRef.setInput(name, value);
    fixture.detectChanges();
    return fixture.componentInstance;
  };

  beforeEach(() => {
    const ctx = createPublicPageContext();
    service = jasmine.createSpyObj('HelpdeskPublicService', ['tickets', 'ticket', 'answer']);
    TestBed.configureTestingModule({
      imports: [HelpdeskTicketComponent, HelpdeskTicketsComponent],
      providers: [...ctx.providers, { provide: HelpdeskPublicService, useValue: service }, { provide: UploadRulesService, useValue: { rules: () => of(null) } }],
    });
  });

  afterEach(() => fixture.destroy());

  /**
   * @description The list: number, state, project; a click opens; empty, failed (retry) and an ended entry.
   * @input Two reports (one without a project); click; []; 500 then a report; 401.
   * @output The texts; 'HD-2026-0001'; 'Nic'; 'Nejde načíst' → 1; expired once.
   */
  it('lists the reports', () => {
    service.tickets.and.returnValue(of([ticket(), ticket({ number: 'HD-2026-0002', project_name: null, status: 'resolved' })]));
    let page = create(HelpdeskTicketsComponent, {});
    const opened: string[] = [];
    page.opened.subscribe((number: string) => opened.push(number));
    const items = el().querySelectorAll<HTMLButtonElement>('.hl-item');
    expect([textOf(items[0], '.hs-status'), textOf(items[1], '.hs-status')]).toEqual(['Přijaté', 'Vyřešené']);
    expect(textOf(items[1], '.hl-meta')).toContain('Obecný dotaz ·');
    items[0].click();
    expect(opened).toEqual(['HD-2026-0001']);
    fixture.destroy();

    service.tickets.and.returnValue(of([]));
    create(HelpdeskTicketsComponent, {});
    expect(textOf(el(), '.hl-empty')).toBe('Nic');
    fixture.destroy();

    service.tickets.and.returnValue(throwError(() => ({ status: 500 })));
    page = create(HelpdeskTicketsComponent, {});
    expect(textOf(el(), '.sp-alert')).toBe('Nejde načíst');
    service.tickets.and.returnValue(of([ticket()]));
    (el().querySelector('button') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(el().querySelectorAll('.hl-item').length).toBe(1);
    let expired = 0;
    page.expired.subscribe(() => expired++);
    service.tickets.and.returnValue(throwError(() => ({ status: 401 })));
    page.load();
    expect(expired).toBe(1);
  });

  /**
   * @description One report: the answer of the team signed Podpora; a resolved one says an answer opens
   *   it; a report of somebody else is refused; an ended entry is told.
   * @input The resolved report; 404; 401.
   * @output 2 messages, 'Podpora', the hint; 'Není tu'; expired.
   */
  it('shows a report', () => {
    service.ticket.and.returnValue(of(ticket({ status: 'resolved' })));
    const page = create(HelpdeskTicketComponent, { number: 'HD-2026-0001' });
    expect(service.ticket).toHaveBeenCalledOnceWith('HD-2026-0001');
    expect([el().querySelectorAll('.ht-message').length, textOf(el(), '.ht-message--team strong'), textOf(el(), '.ht-form .sp-hint')]).toEqual([2, 'Podpora', 'Znovu otevřeme']);
    service.ticket.and.returnValue(throwError(() => ({ status: 404 })));
    page.load();
    fixture.detectChanges();
    expect(textOf(el(), '.sp-alert')).toBe('Není tu');
    let expired = 0;
    page.expired.subscribe(() => expired++);
    service.ticket.and.returnValue(throwError(() => ({ status: 401 })));
    page.load();
    expect(expired).toBe(1);
  });

  /**
   * @description The answer: an empty one is refused here; a sent one shows the report again, empties
   *   the form and tells the page; an ended entry keeps the text and says what to do.
   * @input ''; 'Pořád nejde' accepted; another one with 401.
   * @output 'answer'; answer(number, text, []), body '' and Odesláno; the text kept with 'Vypršelo'.
   */
  it('sends an answer', () => {
    service.ticket.and.returnValue(of(ticket()));
    const page = create(HelpdeskTicketComponent, { number: 'HD-2026-0001' });
    const written: string[] = [];
    page.written.subscribe((text: string) => written.push(text));
    page.submit();
    expect(page.errorKey()).toBe('answer');
    page.write(' Pořád nejde ');
    service.answer.and.returnValue(of(ticket({ status: 'in_progress' })));
    page.submit();
    fixture.detectChanges();
    expect(service.answer).toHaveBeenCalledOnceWith('HD-2026-0001', 'Pořád nejde', []);
    expect([page.body(), page.ticket().status, textOf(el(), '.sp-alert--success'), written]).toEqual(['', 'in_progress', 'Odesláno', [' Pořád nejde ', '']]);
    page.write('Ještě');
    service.answer.and.returnValue(throwError(() => ({ status: 401 })));
    page.submit();
    fixture.detectChanges();
    expect([page.body(), textOf(el(), '.sp-alert')]).toEqual(['Ještě', 'Vypršelo']);
  });

  /**
   * @description A report of a closed project can be read, not answered.
   * @input can_answer false.
   * @output The text; no form.
   */
  it('takes no answer to a closed project', () => {
    service.ticket.and.returnValue(of(ticket({ can_answer: false })));
    create(HelpdeskTicketComponent, { number: 'HD-2026-0001', errorTexts: { ...ERRORS, closed: 'Uzavřeno' }, reportTexts: {} });
    expect(el().textContent).toContain('Uzavřeno');
    expect(el().querySelector('form')).toBeNull();
  });
});
