/**
 * @file contact.component.spec.ts
 * @path src/app/apps/web/public/contact/contact.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ContactComponent (contact / inquiry form): form validation, stats from the
 *   home texts, attachment texts for the uploader, the multipart submit (language, optional
 *   phone, attachments, the consent `privacy_consent`) with success, error and double-submit
 *   protection; errors shown above the button (no dialog, VP-19) and refused fields marked under
 *   the field (VP-07); the phone rule shared with the server; the captcha (token required, sent
 *   with the honeypot `jsw_hp`, reset after a refusal, own texts of the guard refusals).
 * @dependencies
 * - createPublicPageContext (post spy); AlertDialogService spied only to prove it is not used.
 */

import { ChangeDetectorRef } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Subject, of, throwError } from 'rxjs';

import { By } from '@angular/platform-browser';
import { ActivatedRoute, convertToParamMap } from '@angular/router';
import { ContactComponent } from './contact.component';
import { MultiFileUploadComponent } from '../../../../shared/components/multi-file-upload/multi-file-upload.component';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { PublicPageContext, createPublicPageContext } from '../../../../../testing/public-test-helpers';

describe('ContactComponent', () => {
  let ctx: PublicPageContext;
  let fixture: ComponentFixture<ContactComponent>;
  let component: ContactComponent;
  const contact = {
    buttons: { send: 'Send', sending: 'Sending…' }, errors: { submit_error: 'Failed', submit_error_title: 'Not sent', too_many_requests: 'Slow down', captcha_failed: 'Robot?', captcha_load: 'No captcha', email_limit: 'Enough for this address', check_fields: 'Check the fields', field_invalid: 'Check this', phone_pattern: 'Bad phone' },
    attachment_uploader: { limits_hint: '(max. {max} souborů)', dropzone_label: 'Drop', error_max_files: 'Max {max}', total_label: 'Total' }
  };
  const home = { stats_projects_count: '50', stats_projects_text: 'Projects', stats_years_count: '5', stats_years_text: 'Years', stats_solutions_count: '9', stats_solutions_text: 'Solutions' };

  beforeEach(() => {
    ctx = createPublicPageContext({ translations: { contact, home }, settings: { settings: {} } });
    TestBed.configureTestingModule({ imports: [ContactComponent], providers: ctx.providers });
    fixture = TestBed.createComponent(ContactComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  const fill = (overrides: any = {}) => component.contactForm.setValue({ subject: 'Web', email: 'a@b.cz', phone: '', message: 'Hello there!', gdpr: true, ...overrides });
  /** Completes the background captcha check (`solve`) and submits - the widget is reset after every refused submission. */
  const solve = () => ctx.turnstile.render.calls.mostRecent().args[1]('captcha-token');
  const send = () => { solve(); component.onSubmit(); };
  /** Text of the error shown above the button (null = none rendered). */
  const shownError = (): string | null => {
    fixture.detectChanges();
    return (fixture.nativeElement.querySelector('.submit-error') as HTMLElement | null)?.textContent?.trim() ?? null;
  };

  /**
   * @description Stats and uploader texts come from the translations; button text follows the
   *   loading state ('...' without texts); the subject is preselected to 'new_project' (an empty
   *   one is invalid); fields report invalid only after touch.
   * @input Translations above; subject default, then ''; email 'x' touched.
   * @output 3 stats; uploader texts mapped (missing → undefined); 'Send'; subject 'new_project' (valid,
   *   its chip checked), '' invalid; fieldInvalid true; '...' / {} without t.
   */
  it('prepares the texts and validates fields', () => {
    expect(component.stats).toEqual([{ value: '50', label: 'Projects' }, { value: '5', label: 'Years' }, { value: '9', label: 'Solutions' }]);
    expect(component.attachmentUploaderTexts).toEqual(jasmine.objectContaining({ limitsHint: '(max. {max} souborů)', dropzoneLabel: 'Drop', errorMaxFiles: 'Max {max}', totalLabel: 'Total' }));
    expect(component.btnText).toBe('Send');
    expect(component.contactForm.get('subject')!.value).toBe('new_project');
    expect(component.contactForm.get('subject')!.valid).toBeTrue();
    fixture.detectChanges();
    expect((fixture.nativeElement.querySelector('.topic-input:checked') as HTMLInputElement).value).toBe('new_project');
    component.contactForm.get('subject')!.setValue('');
    expect(component.contactForm.get('subject')!.valid).toBeFalse();
    expect(component.fieldInvalid('email')).toBeFalse();
    component.contactForm.get('email')!.setValue('x');
    component.contactForm.get('email')!.markAsTouched();
    expect(component.fieldInvalid('email')).toBeTrue();
    expect(component.fieldInvalid('unknown')).toBeFalse();

    ctx.setTranslations({ contact: { buttons: {} } });
    expect(component.attachmentUploaderTexts).toEqual({});
    component.t = null;
    expect(component.btnText).toBe('...');
  });

  /**
   * @description What to write (only filled items) and the free consultation: its button chooses a
   *   new project, prepares the message and puts the cursor into it; a written message stays; after
   *   sending the card is gone.
   * @input brief.items ['What', '']; call texts; topic 'other'; click; then own message + click; sent.
   * @output 1 item; message 'Call me: ', topic 'new_project', the message focused; own message
   *   kept; no card.
   */
  it('helps with the enquiry and arranges a consultation', () => {
    expect(fixture.nativeElement.querySelector('.brief, .call-card')).toBeNull();
    ctx.setTranslations({ contact: { ...contact, brief: { title: 'Tell us', items: ['What', ''], note: 'Rest later' }, call: { title: 'Talk?', text: 'Free', button: 'Arrange', message: 'Call me: ' } } });
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    document.body.appendChild(el);
    expect(Array.from(el.querySelectorAll('.brief-list li')).map(li => li.textContent?.trim())).toEqual(['What']);
    component.contactForm.get('subject')!.setValue('other');
    const button = el.querySelector('.call-btn') as HTMLButtonElement;
    button.click();
    expect(component.contactForm.get('message')!.value).toBe('Call me: ');
    expect(component.contactForm.get('subject')!.value).toBe('new_project');
    expect(document.activeElement?.id).toBe('message');
    component.contactForm.get('message')!.setValue('My own text');
    button.click();
    expect(component.contactForm.get('message')!.value).toBe('My own text');
    component.isSubmitted.set(true);
    fixture.detectChanges();
    expect(el.querySelector('.call-card')).toBeNull();
  });

  /**
   * @description The topic of the address is chosen, anything else is a new project.
   * @input ?type=careers; ?type=audit.
   * @output 'careers'; 'new_project'.
   */
  it('chooses the topic of the address', () => {
    for (const [type, topic] of [['careers', 'careers'], ['audit', 'new_project']]) {
      TestBed.resetTestingModule();
      const page = createPublicPageContext({ translations: { contact, home }, settings: { settings: {} } });
      const route = { snapshot: { queryParamMap: convertToParamMap({ type }) } };
      TestBed.configureTestingModule({ imports: [ContactComponent], providers: [...page.providers, { provide: ActivatedRoute, useValue: route }] });
      const other = TestBed.createComponent(ContactComponent);
      other.detectChanges();
      expect(other.componentInstance.contactForm.get('subject')!.value).toBe(topic);
    }
  });

  /**
   * @description Submit: invalid form → nothing; valid → FormData with the mapped fields, the
   *   current language, the phone only when filled, the consent and every attachment; success state.
   * @input Empty form; valid form + phone '+420 777 123 456' + 2 files, language 'en'.
   * @output No post; post raw_request_commissions with thema / contact_email / contact_phone /
   *   order_description / lang 'en' / privacy_consent '1' / 2 attachments; isSubmitted true,
   *   isLoading false.
   */
  it('sends the inquiry with attachments', () => {
    send();
    expect(ctx.publicData.post).not.toHaveBeenCalled();

    ctx.localization.currentLanguage$.next('en');
    fill({ phone: '+420 777 123 456' });
    component.onFilesChanged([new File(['a'], 'a.pdf'), new File(['b'], 'b.png')]);
    send();
    const [endpoint, fd] = ctx.publicData.post.calls.mostRecent().args as [string, FormData];
    expect(endpoint).toBe('raw_request_commissions');
    expect(fd.get('captcha_token')).toBe('captcha-token');
    expect([fd.get('thema'), fd.get('contact_email'), fd.get('contact_phone'), fd.get('order_description'), fd.get('lang'), fd.get('privacy_consent')])
      .toEqual(['Web', 'a@b.cz', '+420 777 123 456', 'Hello there!', 'en', '1']);
    expect((fd.getAll('attachments[]') as File[]).map(f => f.name)).toEqual(['a.pdf', 'b.png']);
    expect(component.isSubmitted()).toBeTrue();
    expect(component.isLoading()).toBeFalse();
  });

  /**
   * @description How to reach us as a contact network: the company name from the settings (the
   *   translated fallback without it), the e-mail, then the form chip (a missing phone left out,
   *   the address never shown here); no vertical side label.
   * @input Settings {} then e-mail + address + registered name; then a company name; network texts.
   * @output hub 'Our team', then 'ACME' (registered name), then 'Acme' (the company name customers
   *   know wins); chips [e-mail, 'Write'] with a mailto: link; same items array while nothing
   *   changes; no .side-label.
   */
  it('shows the contact network', () => {
    ctx.setTranslations({ contact: { ...contact, network: { hub: 'Our team', form: 'Write' } }, home });
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('.net-hub')!.textContent?.trim()).toBe('Our team');
    expect(el.querySelector('.side-label')).toBeNull();
    component.settings = { contact_email: 'hi@acme.cz', address: 'Street 1', company_name: 'ACME' };
    fixture.debugElement.injector.get(ChangeDetectorRef).markForCheck();
    fixture.detectChanges();
    expect(el.querySelector('.net-hub')!.textContent?.trim()).toBe('ACME');
    expect(Array.from(el.querySelectorAll('.net-chip')).map(c => c.textContent?.trim())).toEqual(['hi@acme.cz', 'Write']);
    expect(el.querySelector('a.net-chip')!.getAttribute('href')).toBe('mailto:hi@acme.cz');
    expect(component.networkItems()).toBe(component.networkItems());
    component.settings = { ...component.settings, brand_name: 'Acme' };
    fixture.debugElement.injector.get(ChangeDetectorRef).markForCheck();
    fixture.detectChanges();
    expect(el.querySelector('.net-hub')!.textContent?.trim()).toBe('Acme');
  });

  /**
   * @description Without a phone it is not sent; while sending a second submit is ignored and
   *   the button says "sending"; errors are shown translated above the button - never the English
   *   API message, no dialog over the navigation, no window.alert (findings #45 / #53, VP-19);
   *   429 has its own text; a new submit clears the old error.
   * @input Pending request + second submit; error with API message; error without; 429; success.
   * @output One post, no contact_phone, 'Sending…'; 'Failed' twice; 'Slow down'; no error after
   *   the success, the thank-you with the heading of the card; no dialog, no alert.
   */
  it('prevents double submits and reports errors', () => {
    const pending = new Subject<any>();
    ctx.publicData.post.and.returnValue(pending);
    fill();
    send();
    send();
    expect(ctx.publicData.post).toHaveBeenCalledTimes(1);
    expect((ctx.publicData.post.calls.mostRecent().args[1] as FormData).has('contact_phone')).toBeFalse();
    expect(component.btnText).toBe('Sending…');
    pending.complete();
    expect(component.isLoading()).toBeFalse();

    const nativeAlert = spyOn(window, 'alert');
    const alertSpy = spyOn(TestBed.inject(AlertDialogService), 'open');
    ctx.publicData.post.and.returnValue(throwError(() => ({ error: { message: 'Spam' } })));
    send();
    expect(shownError()).toBe('Failed');
    ctx.publicData.post.and.returnValue(throwError(() => ({})));
    send();
    expect(shownError()).toBe('Failed');
    ctx.publicData.post.and.returnValue(throwError(() => ({ status: 429 })));
    send();
    expect(shownError()).toBe('Slow down');
    expect(component.isSubmitted()).toBeFalse();

    ctx.publicData.post.and.returnValue(of({ data: { id: 1 } }));
    send();
    expect(component.submitError()).toBeNull();
    expect(component.isSubmitted()).toBeTrue();
    fixture.detectChanges();
    // the thank-you has the heading the branch of the network leads to, no tick
    const done = (fixture.nativeElement as HTMLElement).querySelector('.form-card .success-panel')!;
    expect(done.querySelectorAll('h2.card-title').length).toBe(1);
    expect(done.textContent).not.toContain('✓');
    // at the top of the panel (right under its padding), not in the middle
    const panel = done.closest('.panel-right') as HTMLElement;
    panel.style.minHeight = '2000px';
    const top = panel.getBoundingClientRect().top + parseFloat(getComputedStyle(panel).paddingTop);
    expect(Math.abs(done.closest('.form-card')!.getBoundingClientRect().top - top)).toBeLessThan(40);
    expect(alertSpy).not.toHaveBeenCalled();
    expect(nativeAlert).not.toHaveBeenCalled();
  });

  /**
   * @description Open finding #64: without a phone (none set or switched off in the admin) the
   *   contact network has no phone chip.
   * @input Settings {} (no phone).
   * @output No tel: link, no address in the network.
   */
  it('renders no phone row without a phone', () => {
    expect(fixture.nativeElement.querySelector('a[href^="tel:"]')).toBeNull();
    expect(fixture.nativeElement.querySelector('.net address')).toBeNull();
  });

  /**
   * @description The enquiry card (design A): the topics are chips (radio buttons) bound to the
   *   subject, labelled by the topic names (contact.options); the
   *   attachment uploader is hidden behind its link and kept in the page (its files are not lost).
   * @input topic names; click on the 'support' chip; the link; files from the uploader.
   * @output 4 chips in the order new_project, support, careers, other, with the topic names;
   *   subject 'support'; without the new texts the title / link use form_title / labels.attachment;
   *   uploader hidden, then shown and the link gone; selected files kept.
   */
  it('picks the topic with chips and opens the attachments behind a link', () => {
    component.t = { ...component.t, options: { new_project: 'New project / enquiry', support: 'Support for an existing project', careers: 'Careers and collaboration' }, attachment_add: 'Add attachment' };
    (component as any).cdr.markForCheck();
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const inputs = [...el.querySelectorAll('.topic-input')] as HTMLInputElement[];
    expect(inputs.map(i => i.value)).toEqual(['new_project', 'support', 'careers', 'other']);
    const texts = [...el.querySelectorAll('.topic-text')].map(e => e.textContent!.trim());
    expect(texts.slice(0, 3)).toEqual(['New project / enquiry', 'Support for an existing project', 'Careers and collaboration']);
    inputs[1].click();
    fixture.detectChanges();
    expect(component.contactForm.get('subject')!.value).toBe('support');

    // texts of this release missing (before translations:sync): the older ones are used
    component.t = { ...component.t, card_title: undefined, form_title: 'Enquiry form', attachment_add: undefined, labels: { attachment: 'Attachment' } };
    (component as any).cdr.markForCheck();
    fixture.detectChanges();
    expect(el.querySelector('.card-title')!.textContent!.trim()).toBe('Enquiry form');
    expect(el.querySelector('.attach-toggle')!.textContent!.trim()).toBe('Attachment');

    const box = el.querySelector('#contact-attachments') as HTMLElement;
    expect(box.hidden).toBeTrue();
    expect(el.querySelector('app-multi-file-upload')).not.toBeNull();
    (el.querySelector('.attach-toggle') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(box.hidden).toBeFalse();
    expect(el.querySelector('.attach-toggle')).toBeNull();
    const file = new File(['x'], 'brief.pdf');
    component.onFilesChanged([file]);
    expect(component.selectedFiles).toEqual([file]);
  });

  /**
   * @description The uploader gets the rules of the API (raw_request_commission): allowed types
   *   (no svg / xml), counts and sizes. A 422 refusal of an attachment (content does not match the
   *   name) shows its own translated text, falling back to the general error text.
   * @input uploader inputs; post 422 { errors: { 'attachments.0' } } with and without errors.attachment_rejected.
   * @output 10 files / 20 MB / 50 MB, pdf allowed, svg / xml not; limits hint translated; 'Bad file'; then 'Failed'.
   */
  it('passes the upload rules to the uploader and reports a refused attachment', () => {
    const uploader = fixture.debugElement.query(By.directive(MultiFileUploadComponent)).componentInstance as MultiFileUploadComponent;
    expect([uploader.maxFiles, uploader.maxFileSizeMb, uploader.maxTotalSizeMb]).toEqual([10, 20, 50]);
    expect(uploader.allowedExtensions).toContain('pdf');
    expect(uploader.allowedExtensions).not.toContain('svg');
    expect(uploader.allowedExtensions).not.toContain('xml');
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.mfu-hint').textContent).toBe('(max. 10 souborů)');

    const refused = { status: 422, error: { errors: { 'attachments.0': ['This file type is not allowed.'] } } };
    ctx.publicData.post.and.returnValue(throwError(() => refused));
    component.t = { ...component.t, errors: { ...component.t.errors, attachment_rejected: 'Bad file' } };
    fill();
    send();
    expect(component.submitError()).toBe('Bad file');
    component.t = { ...component.t, errors: { ...component.t.errors, attachment_rejected: undefined } };
    send();
    expect(component.submitError()).toBe('Failed');
  });

  /**
   * @description Invisible captcha (PublicFormGuard): the widget is rendered invisibly
   *   (interaction-only) and never blocks the button; a submit before the background check is done
   *   waits for the token, then posts it with the empty honeypot field. A refused captcha (422
   *   captcha_required) and the quota of the address (429 error_code RECIPIENT_LIMIT) have their
   *   own texts (general ones without them); after every refusal the widget is reset.
   * @input Valid form, submit before the token; token; 422; 429; texts removed: 429, 422.
   * @output render(theme auto, interaction-only); button enabled, no post until the token, then
   *   captcha_token + jsw_hp '' (no legacy 'website'); 'Robot?' + reset('widget-1'); 'Enough for
   *   this address'; 'Slow down'; 'Failed'.
   */
  it('waits for the invisible captcha and reports its refusals', async () => {
    await fixture.whenStable();
    expect(ctx.turnstile.render).toHaveBeenCalledTimes(1);
    expect(ctx.turnstile.render.calls.mostRecent().args[3]).toEqual({ theme: 'auto', appearance: 'interaction-only' });

    fill();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('button[type="submit"]').disabled).toBeFalse();
    component.onSubmit();
    expect(ctx.publicData.post).not.toHaveBeenCalled();
    expect(component.isLoading()).toBeTrue();
    solve();
    const fd = ctx.publicData.post.calls.mostRecent().args[1] as FormData;
    expect([fd.get('captcha_token'), fd.get('jsw_hp'), fd.get('website')]).toEqual(['captcha-token', '', null]);

    component.isSubmitted.set(false);
    ctx.publicData.post.and.returnValue(throwError(() => ({ status: 422, error: { captcha_required: true } })));
    send();
    expect(component.submitError()).toBe('Robot?');
    expect(ctx.turnstile.reset).toHaveBeenCalledWith('widget-1');

    ctx.publicData.post.and.returnValue(throwError(() => ({ status: 429, error: { error_code: 'RECIPIENT_LIMIT' } })));
    send();
    expect(component.submitError()).toBe('Enough for this address');

    // Without the own texts the general ones are shown.
    component.t = { ...component.t, errors: { submit_error: 'Failed', submit_error_title: 'Not sent', too_many_requests: 'Slow down' } };
    send();
    expect(component.submitError()).toBe('Slow down');
    ctx.publicData.post.and.returnValue(throwError(() => ({ status: 422, error: { captcha_required: true } })));
    send();
    expect(component.submitError()).toBe('Failed');
  });

  /**
   * @description The phone follows the one rule of the server (VP-07): spaces, brackets, a
   *   leading + or 00 pass; letters, too few digits and more than 25 characters are refused. A
   *   field refused by the server (422 errors) is marked under the field and the general "check
   *   the fields" text is shown above the button.
   * @input Phones '+420 777 123 456', '00420 (777) 123-456', 'abc', '12345', 26 characters; 422
   *   { errors: { contact_phone, order_description } }.
   * @output valid, valid, invalid, invalid, invalid; phone + message controls with error 'server'
   *   and touched; 'Bad phone' / 'Check this' under the fields; 'Check the fields' above the button.
   */
  it('checks the phone like the server and marks the fields it refused', () => {
    const phone = component.contactForm.get('phone')!;
    const valid = (v: string) => { phone.setValue(v); return phone.valid; };
    expect([valid('+420 777 123 456'), valid('00420 (777) 123-456'), valid('abc'), valid('12345'), valid('+' + '1'.repeat(25))])
      .toEqual([true, true, false, false, false]);

    fill();
    ctx.publicData.post.and.returnValue(throwError(() => ({ status: 422, error: { errors: { contact_phone: ['x'], order_description: ['y'] } } })));
    send();
    expect(phone.hasError('server')).toBeTrue();
    expect(phone.touched).toBeTrue();
    expect(component.contactForm.get('message')!.hasError('server')).toBeTrue();
    expect(shownError()).toBe('Check the fields');
    const text = fixture.nativeElement.textContent as string;
    expect(text).toContain('Bad phone');
    expect(text).toContain('Check this');
  });
});
