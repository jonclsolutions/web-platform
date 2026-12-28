/**
 * @file helpdesk-entry.component.spec.ts
 * @path src/app/apps/helpdesk/public/entry/helpdesk-entry.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of HelpdeskEntryComponent: the code, the link, the checks and refusals.
 * @dependencies src/testing/public-test-helpers.ts.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { NEVER, of, throwError } from 'rxjs';

import { HelpdeskEntryComponent } from './helpdesk-entry.component';
import { HelpdeskPublicService } from '../helpdesk-public.service';
import { createPublicPageContext, textOf } from '../../../../../testing/public-test-helpers';

describe('HelpdeskEntryComponent', () => {
  let fixture: ComponentFixture<HelpdeskEntryComponent>;
  let page: HelpdeskEntryComponent;
  let service: jasmine.SpyObj<HelpdeskPublicService>;
  let reset: jasmine.Spy;
  const el = () => fixture.nativeElement as HTMLElement;
  const ERRORS = { code: 'Kód neplatí', code_required: 'Zadejte kód', email: 'Zadejte e-mail', generic: 'Chyba' };

  beforeEach(() => {
    const ctx = createPublicPageContext();
    service = jasmine.createSpyObj('HelpdeskPublicService', ['enterCode', 'requestLink']);
    TestBed.configureTestingModule({ imports: [HelpdeskEntryComponent], providers: [...ctx.providers, { provide: HelpdeskPublicService, useValue: service }] });
    fixture = TestBed.createComponent(HelpdeskEntryComponent);
    page = fixture.componentInstance;
    fixture.componentRef.setInput('texts', { link_sent: 'Odkaz na {email}' });
    fixture.componentRef.setInput('errorTexts', ERRORS);
    fixture.componentRef.setInput('phone', '+420 123 456');
    fixture.detectChanges();
    spyOn(page.captcha, 'nextToken').and.returnValue(of('token'));
    spyOn(page.captcha, 'fields').and.returnValue({ captcha_token: 'token' });
    reset = spyOn(page.captcha, 'reset');
  });

  afterEach(() => fixture.destroy());

  /**
   * @description The code: checked first, sent once with the captcha, the entry given on; a refusal
   *   is at its form and disappears with typing; the honeypot answer (null) does nothing.
   * @input Nothing; a code without an address; both while sending; refused; accepted; null.
   * @output code_required, email; one request; 'Kód neplatí' and a new captcha; one entry emitted.
   */
  it('enters with the code', () => {
    const entries: unknown[] = [];
    page.entered.subscribe(entry => entries.push(entry));
    page.submitCode();
    expect(page.errorOf('code')).toBe('Zadejte kód');
    page.code.set(' JS-1 ');
    page.submitCode();
    expect(page.errorOf('code')).toBe('Zadejte e-mail');
    expect(service.enterCode).not.toHaveBeenCalled();

    page.codeEmail.set(' a@b.cz ');
    service.enterCode.and.returnValue(NEVER);
    page.submitCode();
    page.submitCode();
    page.submitLink();
    expect(service.enterCode).toHaveBeenCalledOnceWith({ code: 'JS-1', email: 'a@b.cz', captcha_token: 'token' });

    page.sending.set(null);
    service.enterCode.and.returnValue(throwError(() => ({ status: 422, error: { error_code: 'CODE_UNKNOWN' } })));
    page.submitCode();
    fixture.detectChanges();
    expect([textOf(el(), '.sp-alert'), page.errorOf('link'), reset.calls.count()]).toEqual(['Kód neplatí', '', 1]);

    service.enterCode.and.returnValue(of(null as any));
    page.submitCode();
    service.enterCode.and.returnValue(of({ email: 'a@b.cz' } as any));
    page.submitCode();
    expect(entries).toEqual([{ email: 'a@b.cz' }]);
  });

  /**
   * @description The link: checked first; the confirmation names the address, another one can be entered.
   * @input Nonsense; an address; "Zadat jiný e-mail".
   * @output email; 'Odkaz na a@b.cz' and a new captcha; the field again; the phone as tel:.
   */
  it('asks for a link', () => {
    page.linkEmail.set('nesmysl');
    page.submitLink();
    expect(page.errorOf('link')).toBe('Zadejte e-mail');
    page.linkEmail.set('a@b.cz');
    service.requestLink.and.returnValue(of(null));
    page.submitLink();
    fixture.detectChanges();
    expect(textOf(el(), '.sp-alert--success')).toBe('Odkaz na a@b.cz');
    expect(reset).toHaveBeenCalledTimes(1);
    (el().querySelector('.he-again') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(el().querySelector('[name=link_email]')).not.toBeNull();
    expect(el().querySelector('.he-other a')!.getAttribute('href')).toBe('tel:+420123456');
  });
});
