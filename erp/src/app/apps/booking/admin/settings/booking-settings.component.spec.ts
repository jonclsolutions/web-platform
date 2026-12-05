/**
 * @file booking-settings.component.spec.ts
 * @path src/app/apps/booking/admin/settings/booking-settings.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of BookingSettingsComponent: the tabs Obecné / Texty e-mailů (address,
 *   hidden panels, dots of unsaved edits and of missing e-mail texts), the stored pause in the
 *   form with its message per language (language bar, missing marks, saving - pausing asks
 *   first), read-only without the edit permission, the shared e-mail editor (rows, opening from
 *   the window Jazyky, closing refreshes the dots), the links to the texts and the maintenance
 *   and the leave warning.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Router } from '@angular/router';
import { of, throwError } from 'rxjs';
import { BookingSettingsComponent } from './booking-settings.component';
import { EmailTemplateStatusService } from '../../../../admin/components/email-template-editor/email-template-status';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('BookingSettingsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<BookingSettingsComponent>;
  let component: BookingSettingsComponent;
  /** The dots of the e-mails (a stub - the real one reads the polled notifications). */
  let status: { toneOf: jasmine.Spy; refresh: jasmine.Spy };
  /** Navigations of the page (after the address of `email-template` was opened). */
  let navigate: jasmine.Spy | null = null;
  const languages = [{ code: 'cz', name: 'Čeština', active: true }, { code: 'en', name: 'English', active: true }];

  /**
   * @description Creates the page with the given permissions, the stored pause and the languages
   *   of the reservations (`email-template` = the query parameter of the window Jazyky).
   */
  async function create(granted: string[] | 'all' = 'all', pause: any = { is_accepting: true, pause_message_i18n: {} },
    langs: any = languages, emailTemplate: string | null = null): Promise<void> {
    ctx = createAdminTestContext({ granted });
    (ctx.dataHandler as any).get.and.callFake((url: string) => url === 'booking/settings' ? of(pause) : of([]));
    (ctx.dataHandler as any).getQuietly.and.callFake((url: string) => url === 'languages/booking'
      ? (langs instanceof Error ? throwError(() => langs) : of(langs)) : of([]));
    status = { toneOf: jasmine.createSpy('toneOf').and.returnValue(null), refresh: jasmine.createSpy('refresh') };
    await TestBed.configureTestingModule({
      imports: [BookingSettingsComponent], providers: [...ctx.providers, { provide: EmailTemplateStatusService, useValue: status }],
    }).compileComponents();
    navigate = null;
    if (emailTemplate) {
      await TestBed.inject(Router).navigate([], { queryParams: { 'email-template': emailTemplate, tab: 'emails' } });
      navigate = spyOn(TestBed.inject(Router), 'navigate').and.callThrough();
    }
    fixture = TestBed.createComponent(BookingSettingsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  }

  /** Redraws the OnPush page after a change of its fields. */
  function redraw(): void {
    (component as any).cd.markForCheck();
    fixture.detectChanges();
  }

  afterEach(() => fixture?.destroy());

  /**
   * @description Two tabs: Obecné by default, Texty e-mailů by `?tab=emails`; the other panel is
   *   only hidden; a tab with unsaved edits has a dot, the e-mail tab a dot while texts are missing;
   *   a click opens the tab through the address, the open tab does nothing; the links to the
   *   texts and (with its permission) the maintenance.
   * @input render; switchTab('general'); switchTab('emails'); navigate; a dirty pause; the e-mail
   *   kind missing; switchTab('general').
   * @output tabs general / emails, stretch; panels [false, true]; no navigation; {tab: emails};
   *   panels [true, false]; dots [true, true]; {tab: null}; links /admin/booking/texts, /admin/core/apps.
   */
  it('splits the page into the general tab and the e-mails tab', async () => {
    await create();
    const el = fixture.nativeElement as HTMLElement;
    const panels = () => Array.from(el.querySelectorAll<HTMLElement>('.bs-panel')).map(panel => panel.hidden);
    expect(component.tab).toBe('general');
    expect(component.tabItems.map(item => item.value)).toEqual(['general', 'emails']);
    expect(el.querySelector('app-row-button-builder.bs-tabs .rbb--stretch')).not.toBeNull();
    expect(panels()).toEqual([false, true]);
    expect(Array.from(el.querySelectorAll('.bs-links a')).map(a => a.getAttribute('href'))).toEqual(['/admin/booking/texts', '/admin/core/apps']);

    const router = TestBed.inject(Router);
    const navigate = spyOn(router, 'navigate').and.callThrough();
    component.switchTab('general');
    expect(navigate).not.toHaveBeenCalled();
    component.switchTab('emails');
    expect(navigate.calls.mostRecent().args[1]?.queryParams).toEqual({ tab: 'emails' });
    await fixture.whenStable();
    fixture.detectChanges();
    expect(component.tab).toBe('emails');
    expect(panels()).toEqual([true, false]);

    expect(component.tabItems.map(item => item.dot)).toEqual([false, false]);
    component.accepting = false;
    status.toneOf.and.returnValue('attention');
    expect(component.tabItems.map(item => item.dot)).toEqual([true, true]);
    component.switchTab('general');
    expect(navigate.calls.mostRecent().args[1]?.queryParams).toEqual({ tab: null });
  });

  /**
   * @description The message of the pause per language: the language bar (more languages), a
   *   language without the message is marked and counted, the placeholder is the Czech text in
   *   another language; pausing asks first, "no" sends nothing, "yes" saves the filled texts and
   *   reports it; resuming saves without a question.
   * @input accepting false + a Czech message; switch to en; confirm false, then true; then accepting true.
   * @output the bar; en missing (count 1), the Czech placeholder; no PUT; PUT {false, {cz}} +
   *   'paused_done'; PUT {true, …} + 'saved_done' without a question.
   */
  it('saves the pause with its message per language', async () => {
    await create();
    const put = (ctx.dataHandler as any).put;
    component.accepting = false;
    component.pauseTexts['cz'] = ' Dovolená ';
    redraw();
    expect(fixture.nativeElement.querySelector('.bs-langs')).not.toBeNull();
    expect(component.langItems.map(item => item.count)).toEqual([null, 1]);
    expect(component.pausePlaceholder).toBe('booking-settings.field_pause_message_placeholder');
    component.switchLang('en');
    expect(component.isPauseMissing()).toBeTrue();
    expect(component.pausePlaceholder).toBe('Dovolená');
    expect(component.pauseDirty).toBeTrue();

    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await component.savePause();
    expect(put).not.toHaveBeenCalled();

    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    put.and.callFake((_url: string, body: any) => of({ is_accepting: body.is_accepting, pause_message_i18n: body.pause_message_i18n }));
    await component.savePause();
    expect(put).toHaveBeenCalledWith('booking/settings', { is_accepting: false, pause_message_i18n: { cz: 'Dovolená' } });
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'booking-settings.paused_done', 'success');
    expect(component.pauseDirty).toBeFalse();

    ctx.confirm.open.calls.reset();
    component.accepting = true;
    await component.savePause();
    expect(ctx.confirm.open).not.toHaveBeenCalled();
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'booking-settings.saved_done', 'success');
  });

  /**
   * @description Nothing is sent without a change, without the permission or while saving; a
   *   failed save ends the saving; a missing answer counts as accepting; one language or failing
   *   languages give no bar; a message written nowhere is missing nowhere.
   * @input no change; read-only account; saving; a failure; GET → null; languages [cz] / error.
   * @output no PUT; no save button; saving false; accepting true; no bar; isPauseMissing false.
   */
  it('does not save without a change or a permission', async () => {
    await create('all', null, [languages[0]]);
    const put = (ctx.dataHandler as any).put;
    expect(component.accepting).toBeTrue();
    await component.savePause();
    expect(put).not.toHaveBeenCalled();
    component.accepting = false;
    redraw();
    expect(fixture.nativeElement.querySelector('.bs-langs')).toBeNull();
    expect(component.isPauseMissing('cz')).toBeFalse();
    component.saving = true;
    await component.savePause();
    expect(put).not.toHaveBeenCalled();
    component.saving = false;
    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    put.and.returnValue(throwError(() => new Error('x')));
    await component.savePause();
    expect(component.saving).toBeFalse();
    fixture.destroy();
    TestBed.resetTestingModule();

    await create(['booking-settings-view'], { is_accepting: false, pause_message_i18n: { cz: 'X' } }, new Error('x'));
    expect(component.languages.map(language => language.code)).toEqual(['cz']);
    // a language that is no list keeps Czech too
    (component as any).resourceCache.invalidate('booking:languages');
    (ctx.dataHandler as any).getQuietly.and.returnValue(of({}));
    (component as any).loadLanguages();
    expect(component.languages.map(language => language.code)).toEqual(['cz']);
    expect(component.canUpdate).toBeFalse();
    expect(fixture.nativeElement.querySelector('.bs-actions')).toBeNull();
    expect(fixture.nativeElement.querySelectorAll('.bs-links a').length).toBe(1);
    component.pauseTexts['cz'] = 'Y';
    await component.savePause();
    expect((ctx.dataHandler as any).put).not.toHaveBeenCalled();
  });

  /**
   * @description The e-mails: the shared editor with the summary rows (samples of the preview) and
   *   the cancellation texts (not in the preview), the endpoint, the prefix and the languages of
   *   the reservations; closing it refreshes the dots; the chip says what is missing.
   * @input openEmailEditor(); render; closeEmailEditor(); the tone attention / preparing.
   * @output 14 rows, label_event first with a sample, cancel_subject without a preview; the editor
   *   with its inputs; closed + refresh; chips texts_missing / texts_preparing (grey).
   */
  it('opens the shared e-mail editor', async () => {
    await create();
    component.openEmailEditor();
    fixture.detectChanges();
    expect(component.emailRows.length).toBe(14);
    expect(component.emailRows[0]).toEqual({ key: 'label_event', sample: 'booking-settings.email_tpl_preview_event' });
    expect(component.emailRows.find(row => row.key === 'cancel_subject')?.preview).toBeFalse();
    const editor = fixture.nativeElement.querySelector('app-email-template-editor');
    expect(editor).not.toBeNull();

    component.closeEmailEditor();
    fixture.detectChanges();
    expect(component.showEmailEditor).toBeFalse();
    expect(status.refresh).toHaveBeenCalled();

    status.toneOf.and.returnValue('attention');
    redraw();
    expect(fixture.nativeElement.querySelector('.bs-panel:last-of-type .bs-chip')?.textContent).toContain('booking-settings.texts_missing');
    status.toneOf.and.returnValue('preparing');
    redraw();
    expect(fixture.nativeElement.querySelector('.bs-chip--grey')?.textContent).toContain('booking-settings.texts_preparing');
  });

  /**
   * @description `?email-template=<lang>` opens the editor in that language (with the permission)
   *   and removes the parameter; without the permission it only removes it.
   * @input ?email-template=en with all permissions; then read-only.
   * @output the editor open in en; the parameter removed; read-only: closed.
   */
  it('opens the e-mails in the language of the window Jazyky', async () => {
    await create('all', undefined, languages, 'en');
    expect(component.showEmailEditor).toBeTrue();
    expect(component.emailLang).toBe('en');
    expect(navigate!.calls.mostRecent().args[1]).toEqual(jasmine.objectContaining({ queryParams: { 'email-template': null }, replaceUrl: true }));
    fixture.destroy();
    TestBed.resetTestingModule();

    await create(['booking-settings-view'], undefined, languages, 'en');
    expect(component.showEmailEditor).toBeFalse();
    expect(navigate).toHaveBeenCalled();
  });

  /**
   * @description A failed load leaves the page waiting (the error dialog of the data handler);
   *   leaving asks with an unsaved pause.
   * @input GET booking/settings fails; then a dirty pause and beforeunload.
   * @output stored null, the loading text, not dirty; preventDefault only when dirty.
   */
  it('stays loading after a failed load and warns before leaving', async () => {
    ctx = createAdminTestContext();
    (ctx.dataHandler as any).get.and.returnValue(throwError(() => new Error('x')));
    (ctx.dataHandler as any).getQuietly.and.returnValue(of(languages));
    status = { toneOf: jasmine.createSpy('toneOf').and.returnValue(null), refresh: jasmine.createSpy('refresh') };
    await TestBed.configureTestingModule({
      imports: [BookingSettingsComponent], providers: [...ctx.providers, { provide: EmailTemplateStatusService, useValue: status }],
    }).compileComponents();
    fixture = TestBed.createComponent(BookingSettingsComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    expect(component.stored).toBeNull();
    expect(component.pauseDirty).toBeFalse();
    expect(fixture.nativeElement.textContent).toContain('booking-settings.loading');
    expect(component.t('header')).toBe('booking-settings.header');
    fixture.destroy();
    TestBed.resetTestingModule();

    await create();
    const event = { preventDefault: jasmine.createSpy('preventDefault') } as unknown as BeforeUnloadEvent;
    component.onBeforeUnload(event);
    expect(event.preventDefault).not.toHaveBeenCalled();
    component.pauseTexts['en'] = 'Holiday';
    component.onBeforeUnload(event);
    expect(event.preventDefault).toHaveBeenCalledTimes(1);
  });
});
