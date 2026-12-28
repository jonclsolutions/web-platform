/**
 * @file helpdesk-page.component.spec.ts
 * @path src/app/apps/helpdesk/public/page/helpdesk-page.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of HelpdeskPageComponent: the state by the entry, a used link, the chosen
 *   project, an entry ended while writing, the sent report.
 * @dependencies src/testing/public-test-helpers.ts.
 */

import { NgTemplateOutlet } from '@angular/common';
import { NO_ERRORS_SCHEMA } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { HelpdeskPageComponent } from './helpdesk-page.component';
import { HelpdeskEntry, HelpdeskPublicService } from '../helpdesk-public.service';
import { HELPDESK_PUBLIC_AREA } from '../helpdesk-public.routes';
import { createPublicPageContext, textOf } from '../../../../../testing/public-test-helpers';

describe('HelpdeskPageComponent', () => {
  const TEXTS = {
    page: { heading: 'Helpdesk', report_heading: 'Nové hlášení', sent_heading: 'Odesláno', sent_text: 'Odpovíme na {email}.', retry: 'Znovu' },
    entry: {}, report: {}, tickets: { heading: 'Vaše hlášení' }, errors: { link: 'Odkaz neplatí', expired: 'Vypršelo', load: 'Nejde načíst' },
  };
  const entry = (patch: Partial<HelpdeskEntry> = {}): HelpdeskEntry => ({ is_verified: true, can_report: true, has_general: true, place: '', version: '', ticket: null, email: 'jana@firma.cz', name: 'Jana', projects: [{ id: 'hdp_a', name: 'A', type: 'web' }], ...patch });
  let fixture: ComponentFixture<HelpdeskPageComponent>;
  let page: HelpdeskPageComponent;
  let service: jasmine.SpyObj<HelpdeskPublicService>;
  const el = () => fixture.nativeElement as HTMLElement;

  /** Creates the page with the answer about the entry. */
  const setup = (answer: any = of(null)) => {
    const ctx = createPublicPageContext({ translations: TEXTS, area: HELPDESK_PUBLIC_AREA });
    service = jasmine.createSpyObj('HelpdeskPublicService', ['session', 'openLink', 'leave', 'enterCode', 'requestLink', 'send']);
    service.session.and.returnValue(answer);
    TestBed.configureTestingModule({ imports: [HelpdeskPageComponent], providers: [...ctx.providers, { provide: HelpdeskPublicService, useValue: service }] });
    // the parts have their own tests
    TestBed.overrideComponent(HelpdeskPageComponent, { set: { imports: [NgTemplateOutlet], schemas: [NO_ERRORS_SCHEMA] } });
    fixture = TestBed.createComponent(HelpdeskPageComponent);
    page = fixture.componentInstance;
    fixture.detectChanges();
  };

  afterEach(() => {
    fixture.destroy();
    history.replaceState(null, '', location.pathname + location.search);
  });

  /**
   * @description Without an entry the entry form, with one the report; a failure offers a retry.
   * @input null; an entry of one project; 500 and then an entry.
   * @output The states; the name and the only project prefilled; error → report.
   */
  it('shows the state of the entry', () => {
    setup();
    expect([page.state, textOf(el(), 'h1')]).toEqual(['entry', 'Helpdesk']);
    fixture.destroy();
    TestBed.resetTestingModule();
    setup(of(entry()));
    expect([page.state, page.draft.name, page.draft.project]).toEqual(['report', 'Jana', 'hdp_a']);
    fixture.destroy();
    TestBed.resetTestingModule();
    setup(throwError(() => ({ status: 500 })));
    expect(textOf(el(), '.sp-alert')).toBe('Nejde načíst');
    service.session.and.returnValue(of(entry()));
    (el().querySelector('button') as HTMLButtonElement).click();
    expect(page.state).toBe('report');
  });

  /**
   * @description The link of the address is opened and removed from the address; a used one says so.
   * @input #<token> refused with LINK_INVALID.
   * @output openLink(token); no hash; the entry form with the notice.
   */
  it('opens the link of the address', () => {
    const token = 'a'.repeat(64);
    history.replaceState(null, '', `#${token}`);
    const ctx = createPublicPageContext({ translations: TEXTS, area: HELPDESK_PUBLIC_AREA });
    service = jasmine.createSpyObj('HelpdeskPublicService', ['session', 'openLink', 'leave']);
    service.openLink.and.returnValue(throwError(() => ({ status: 422, error: { error_code: 'LINK_INVALID' } })));
    TestBed.configureTestingModule({ imports: [HelpdeskPageComponent], providers: [...ctx.providers, { provide: HelpdeskPublicService, useValue: service }] });
    TestBed.overrideComponent(HelpdeskPageComponent, { set: { imports: [NgTemplateOutlet], schemas: [NO_ERRORS_SCHEMA] } });
    fixture = TestBed.createComponent(HelpdeskPageComponent);
    fixture.detectChanges();
    expect(service.openLink).toHaveBeenCalledOnceWith(token);
    expect(location.hash).toBe('');
    expect(textOf(el(), '.hd-notice')).toBe('Odkaz neplatí');
  });

  /**
   * @description Of more projects none is chosen by itself; a chosen one and the written text stay
   *   over a new entry; a project of another client does not.
   * @input Two projects; B chosen, a text; expired; the same entry again; an entry of another project.
   * @output project null; 'hdp_b' and the text kept; 'hdp_c'.
   */
  it('keeps the text over a new entry', () => {
    const two = entry({ projects: [{ id: 'hdp_a', name: 'A', type: 'web' }, { id: 'hdp_b', name: 'B', type: 'web' }] });
    setup(of(two));
    expect(page.draft.project).toBeNull();
    page.draft.project = 'hdp_b';
    page.draft.description = 'Rozepsané';
    page.onExpired();
    fixture.detectChanges();
    expect(textOf(el(), '.hd-notice')).toBe('Vypršelo');
    page.enter(two);
    expect([page.draft.project, page.draft.description, page.notice]).toEqual(['hdp_b', 'Rozepsané', null]);
    page.enter(entry({ projects: [{ id: 'hdp_c', name: 'C', type: 'web' }] }));
    expect(page.draft.project).toBe('hdp_c');
  });

  /**
   * @description After sending the number and an empty text for another report; leaving the page asks
   *   only with a written text; "Změnit" ends the entry even when the API fails.
   * @input onSent; beforeunload with and without a text; leave failing.
   * @output The number and the address; prevented true / false; the entry form with an empty form.
   */
  it('shows the sent report and leaves', () => {
    setup(of(entry()));
    page.draft.description = 'Text hlášení';
    const event = () => { const e = new Event('beforeunload', { cancelable: true }) as BeforeUnloadEvent; page.onLeave(e); return e.defaultPrevented; };
    expect(event()).toBeTrue();
    page.onSent('HD-2026-0001');
    fixture.detectChanges();
    expect([textOf(el(), '.hd-number'), textOf(el(), '.sp-lead')]).toEqual(['HD-2026-0001', 'Odpovíme na jana@firma.cz.']);
    page.again();
    expect([page.draft.description, page.draft.name, event()]).toEqual(['', 'Jana', false]);
    service.leave.and.returnValue(throwError(() => ({ status: 401 })));
    page.leave();
    expect([page.state, page.entry, page.draft.name]).toEqual(['entry', null, '']);
  });

  /**
   * @description A contact has the tabs and his reports, the code has none; the link of a report opens
   *   it; a written answer is guarded on leaving the page.
   * @input A contact → list → report → back; an entry with a report; an entry with the code.
   * @output The states; the number; prevented with an answer, not without; no tabs.
   */
  it('shows the reports of a contact', () => {
    setup(of(entry()));
    const tabs = () => el().querySelectorAll<HTMLButtonElement>('.hd-tab');
    expect(tabs().length).toBe(2);
    tabs()[1].click();
    fixture.detectChanges();
    expect([page.state, textOf(el(), 'h1')]).toEqual(['list', 'Vaše hlášení']);
    page.openTicket('HD-2026-0007');
    fixture.detectChanges();
    expect([page.state, textOf(el(), 'h1')]).toEqual(['ticket', 'HD-2026-0007']);
    const leaving = () => { const e = new Event('beforeunload', { cancelable: true }) as BeforeUnloadEvent; page.onLeave(e); return e.defaultPrevented; };
    expect(leaving()).toBeFalse();
    page.answer = 'Rozepsané';
    expect(leaving()).toBeTrue();
    (el().querySelector('.hd-back') as HTMLButtonElement).click();
    expect([page.state, page.answer]).toEqual(['list', '']);

    page.enter(entry({ is_verified: false, can_report: false, ticket: 'HD-2026-0009', projects: [] }));
    fixture.detectChanges();
    expect([page.state, page.number, el().querySelector('.hd-back')]).toEqual(['ticket', 'HD-2026-0009', null]);
    page.enter(entry({ is_verified: false }));
    fixture.detectChanges();
    expect([page.state, tabs().length]).toEqual(['report', 0]);
  });
});
