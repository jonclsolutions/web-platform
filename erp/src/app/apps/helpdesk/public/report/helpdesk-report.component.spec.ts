/**
 * @file helpdesk-report.component.spec.ts
 * @path src/app/apps/helpdesk/public/report/helpdesk-report.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of HelpdeskReportComponent: the project, the kinds and the impact, the
 *   missing values, sending with the files, the refusals.
 * @dependencies src/testing/public-test-helpers.ts.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { NEVER, of, throwError } from 'rxjs';

import { HelpdeskReportComponent } from './helpdesk-report.component';
import { HelpdeskEntry, HelpdeskPublicService, ReportDraft, emptyDraft } from '../helpdesk-public.service';
import { UploadRulesService } from '../../../../shared/services/upload-rules.service';
import { createPublicPageContext, textOf } from '../../../../../testing/public-test-helpers';

describe('HelpdeskReportComponent', () => {
  let fixture: ComponentFixture<HelpdeskReportComponent>;
  let page: HelpdeskReportComponent;
  let service: jasmine.SpyObj<HelpdeskPublicService>;
  let draft: ReportDraft;
  const el = () => fixture.nativeElement as HTMLElement;
  const entry = (verified: boolean): HelpdeskEntry => ({ is_verified: verified, can_report: true, has_general: verified, place: '', version: '', ticket: null, email: 'jana@firma.cz', name: '', projects: [{ id: 'a', name: 'E-shop', type: 'web' }, { id: 'b', name: 'Aplikace', type: 'mobile' }] });

  /** Renders the form for a contact / for the code. */
  const setup = (verified = true) => {
    const ctx = createPublicPageContext();
    service = jasmine.createSpyObj('HelpdeskPublicService', ['send']);
    TestBed.configureTestingModule({
      imports: [HelpdeskReportComponent],
      providers: [...ctx.providers, { provide: HelpdeskPublicService, useValue: service }, { provide: UploadRulesService, useValue: { rules: () => of(null) } }],
    });
    fixture = TestBed.createComponent(HelpdeskReportComponent);
    page = fixture.componentInstance;
    draft = emptyDraft();
    fixture.componentRef.setInput('entry', entry(verified));
    fixture.componentRef.setInput('draft', draft);
    fixture.componentRef.setInput('texts', { who: 'Odpověď na {email}.', project_general: 'Obecný dotaz' });
    fixture.componentRef.setInput('errorTexts', { description: 'Popište', generic: 'Chyba', attachments: 'Příloha nejde' });
    fixture.detectChanges();
  };

  afterEach(() => fixture.destroy());

  /**
   * @description A contact chooses the project or a general question; with the code the project is given.
   * @input A verified entry; an entry with the code.
   * @output The select with 2 projects, a general question and the hint; no select, the name.
   */
  it('shows the project by the entry', () => {
    setup();
    expect(textOf(el(), '.hr-who')).toContain('Odpověď na jana@firma.cz.');
    expect(el().querySelectorAll('select option').length).toBe(4);
    fixture.destroy();
    TestBed.resetTestingModule();
    setup(false);
    expect(el().querySelector('select')).toBeNull();
    expect(textOf(el(), '.hr-project strong')).toBe('E-shop');
  });

  /**
   * @description The impact only for an error / something that does not match; another kind forgets it.
   * @input bug + blocked; idea.
   * @output The choices of the impact; none and impact null.
   */
  it('asks for the impact where it makes sense', () => {
    setup();
    const radios = () => el().querySelectorAll('[name=impact]').length;
    expect(radios()).toBe(0);
    (el().querySelectorAll('[name=type]')[0] as HTMLInputElement).dispatchEvent(new Event('change'));
    page.set('impact', 'blocked');
    fixture.detectChanges();
    expect([radios(), draft.impact]).toEqual([3, 'blocked']);
    (el().querySelectorAll('[name=type]')[3] as HTMLInputElement).dispatchEvent(new Event('change'));
    fixture.detectChanges();
    expect([radios(), draft.type, draft.impact]).toEqual([0, 'idea', null]);
  });

  /**
   * @description Missing values are shown at their fields and nothing is sent; filling one clears it.
   * @input An empty form; a bug with a short text; the description filled.
   * @output project, type, description, name; then impact too; description gone.
   */
  it('checks the values', () => {
    setup();
    page.submit();
    expect([...page.missing()]).toEqual(['project', 'type', 'description', 'name']);
    page.setType('bug');
    page.set('description', 'krátké');
    page.submit();
    fixture.detectChanges();
    expect([...page.missing()]).toEqual(['project', 'impact', 'description', 'name']);
    expect(textOf(el(), 'textarea + .sp-error')).toBe('Popište');
    page.set('description', 'Dostatečně dlouhé');
    expect(page.missing().has('description')).toBeFalse();
    expect(service.send).not.toHaveBeenCalled();
  });

  /**
   * @description Sending once with the files; the number given on; an ended entry is told to the page,
   *   another refusal is shown.
   * @input A valid report; submit twice; 201; 401; 422 of an attachment.
   * @output One request with the file; 'HD-1'; expired once; 'Příloha nejde'.
   */
  it('sends the report', () => {
    setup();
    const file = new File(['x'], 'a.png');
    const sent: string[] = [];
    let expired = 0;
    page.sent.subscribe(number => sent.push(number));
    page.expired.subscribe(() => expired++);
    Object.assign(draft, { project: '', type: 'question', description: 'Kolik to bude stát?', name: 'Petr' });
    page.onFiles([file]);
    service.send.and.returnValue(NEVER);
    page.submit();
    page.submit();
    expect(service.send).toHaveBeenCalledOnceWith(draft, [file]);

    page.sending.set(false);
    service.send.and.returnValue(of({ number: 'HD-1' }));
    page.submit();
    service.send.and.returnValue(throwError(() => ({ status: 401 })));
    page.submit();
    service.send.and.returnValue(throwError(() => ({ status: 422, error: { errors: { 'attachments.0': ['x'] } } })));
    page.submit();
    fixture.detectChanges();
    expect([sent, expired, textOf(el(), '.sp-alert'), page.sending()]).toEqual([['HD-1'], 1, 'Příloha nejde', false]);
  });
});
