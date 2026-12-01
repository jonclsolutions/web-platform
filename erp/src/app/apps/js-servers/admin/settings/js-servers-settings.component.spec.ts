/**
 * @file js-servers-settings.component.spec.ts
 * @path src/app/apps/js-servers/admin/settings/js-servers-settings.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of JsServersSettingsComponent (JS Servery → Nastavení): the choice of the
 *   e-mails and its saving (also a failed save and a click while saving); the facts of the
 *   delivery; the warning of a stopped evaluation; a failed load with retry; the quiet refresh
 *   every minute; the loading text and the fallbacks of the texts.
 * @dependencies src/testing/admin-test-helpers.ts.
 */

import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync, tick } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { Subject, of, throwError } from 'rxjs';

import { JsServersSettingsComponent } from './js-servers-settings.component';
import { AlertSettings } from '../js-servers.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('JsServersSettingsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<JsServersSettingsComponent>;
  let el: HTMLElement;

  const minutesAgo = (minutes: number) => new Date(Date.now() - minutes * 60_000).toISOString();
  const settings = (patch: Partial<AlertSettings> = {}): AlertSettings => ({
    email: false, recipients: 2, pending: 0, last_run_at: minutesAgo(3), silent_after_minutes: 30, interval_minutes: 5, cooldown_minutes: 60, ...patch,
  });
  const texts: Record<string, string> = {
    'js-servers.settings_email_hint': 'Bez hlášení {minutes} minut.',
    'js-servers.settings_recipients_value': 'sysadmini: {count}',
    'js-servers.settings_pending_value': 'e-maily: {count}',
    'js-servers.settings_rules_value': '{silent} · {interval} · {cooldown}',
    'js-servers.ago_minutes': 'před {minutes} min',
  };

  /** Renders the page with the answer of GET js-servers/settings. */
  const render = (answer: AlertSettings = settings()) => {
    (ctx.dataHandler as any).getQuietly.and.returnValue(of(answer));
    fixture.detectChanges();
    el = fixture.nativeElement;
  };
  /** The values of the facts, in order. */
  const facts = () => Array.from(el.querySelectorAll('.jsset-fact dd')).map(dd => dd.textContent!.trim().replace(/\s+/g, ' '));
  const checkbox = () => el.querySelector('.jsset-toggle input') as HTMLInputElement;

  beforeEach(async () => {
    ctx = createAdminTestContext({ granted: 'all' });
    ctx.i18n.getValue.and.callFake((path: string) => texts[path] ?? 'Cannot load text');
    ctx.i18n.getMergedSection.and.returnValue(new Proxy({}, { get: (_, key) => `js-servers.${String(key)}` }));
    await TestBed.configureTestingModule({ imports: [JsServersSettingsComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(JsServersSettingsComponent);
  });

  afterEach(() => fixture.destroy());

  /**
   * @description The page: the checkbox of the own choice with its explanation; the facts -
   *   recipients, nothing waiting, the last run with its age, the rules; no warning.
   * @input email off, 2 recipients, 0 pending, the last run 3 minutes ago.
   * @output Unchecked; hint with 30; 'sysadmini: 2', settings_pending_none, '… (před 3 min)',
   *   '30 · 5 · 60'; no alert.
   */
  it('shows the choice and the delivery', () => {
    render();

    expect(checkbox().checked).toBeFalse();
    expect(el.querySelector('.jsset-toggle')!.textContent!.trim()).toBe('js-servers.settings_email_label');
    expect(el.querySelector('.jsset-hint')!.textContent!.trim()).toBe('Bez hlášení 30 minut.');
    const values = facts();
    expect(values[0]).toBe('sysadmini: 2');
    expect(values[1]).toBe('js-servers.settings_pending_none');
    expect(values[2]).toMatch(/\(před 3 min\)$/);
    expect(values[3]).toBe('30 · 5 · 60');
    expect(el.querySelector('.jsset-warn')).toBeNull();
    expect(el.querySelector('[role="alert"]')).toBeNull();
  });

  /**
   * @description E-mails waiting are highlighted; a stopped evaluation (the last run older than
   *   15 minutes, or none) shows the warning; without a run the time says so.
   * @input pending 2, the last run 16 minutes ago; then no run; then 15 minutes ago.
   * @output 'e-maily: 2' highlighted, alert settings_stale; settings_last_run_never + alert; no alert.
   */
  it('warns when the evaluation stopped', () => {
    render(settings({ pending: 2, last_run_at: minutesAgo(16) }));
    expect(el.querySelector('.jsset-warn')!.textContent!.trim()).toBe('e-maily: 2');
    expect(el.querySelector('[role="alert"]')!.textContent!.trim()).toBe('js-servers.settings_stale');

    fixture.componentInstance.settings.set(settings({ last_run_at: null }));
    fixture.detectChanges();
    expect(facts()[2]).toBe('js-servers.settings_last_run_never');
    expect(fixture.componentInstance.lastRunAge()).toBe('');
    expect(el.querySelector('[role="alert"]')).not.toBeNull();

    fixture.componentInstance.settings.set(settings({ last_run_at: minutesAgo(15) }));
    fixture.detectChanges();
    expect(el.querySelector('[role="alert"]')).toBeNull();
  });

  /**
   * @description Switching the e-mails: PUT with the new choice, the checkbox is disabled while
   *   saving and the answer is shown; a failed save puts the checkbox back; a click while saving
   *   or before the first answer changes nothing.
   * @input Click (answer email true, 3 recipients); click while a save runs; click with a failing PUT.
   * @output PUT js-servers/settings {email: true}, disabled meanwhile; the second change put back,
   *   one PUT only; checked, 'sysadmini: 3'; the failed PUT {email: false} leaves it checked.
   */
  it('saves the choice', () => {
    render();
    const answer = new Subject<AlertSettings>();
    (ctx.dataHandler as any).put.and.returnValue(answer);

    checkbox().click();
    fixture.detectChanges();
    expect((ctx.dataHandler as any).put).toHaveBeenCalledWith('js-servers/settings', { email: true });
    expect(checkbox().disabled).toBeTrue();

    // a second change while the first is saved: back to the shown choice, no request
    const input = document.createElement('input');
    input.type = 'checkbox';
    input.checked = true;
    fixture.componentInstance.onToggle({ target: input } as unknown as Event);
    expect(input.checked).toBeFalse();
    expect((ctx.dataHandler as any).put).toHaveBeenCalledTimes(1);

    answer.next(settings({ email: true, recipients: 3 }));
    answer.complete();
    fixture.detectChanges();
    expect(checkbox().checked).toBeTrue();
    expect(checkbox().disabled).toBeFalse();
    expect(facts()[0]).toBe('sysadmini: 3');

    (ctx.dataHandler as any).put.and.returnValue(throwError(() => new HttpErrorResponse({ status: 500 })));
    checkbox().click();
    fixture.detectChanges();
    expect((ctx.dataHandler as any).put).toHaveBeenCalledWith('js-servers/settings', { email: false });
    expect(checkbox().checked).toBeTrue();
    expect(fixture.componentInstance.saving()).toBeFalse();
  });

  /**
   * @description Before the first answer a change does nothing (and the checkbox stays off); while
   *   loading a short text.
   * @input No answer yet; a change of a checkbox.
   * @output 'js-servers.loading'; the checkbox unchecked, no PUT.
   */
  it('ignores a change before the first answer', () => {
    (ctx.dataHandler as any).getQuietly.and.returnValue(new Subject());
    fixture.detectChanges();
    el = fixture.nativeElement;
    expect(el.querySelector('.ss-empty')!.textContent!.trim()).toBe('js-servers.loading');

    const input = document.createElement('input');
    input.type = 'checkbox';
    input.checked = true;
    fixture.componentInstance.onToggle({ target: input } as unknown as Event);
    expect(input.checked).toBeFalse();
    expect((ctx.dataHandler as any).put).not.toHaveBeenCalled();
  });

  /**
   * @description A failed first load shows the error with "Zkusit znovu"; a failed quiet refresh
   *   keeps what is shown; a quiet refresh before any answer shows the error.
   * @input The first load fails; retry answers; a quiet refresh fails; settings null + a quiet failure.
   * @output Alert settings_load_failed; the page after retry; still shown, no error; the error.
   */
  it('recovers from a failed load', () => {
    (ctx.dataHandler as any).getQuietly.and.returnValue(throwError(() => new HttpErrorResponse({ status: 500 })));
    fixture.detectChanges();
    el = fixture.nativeElement;
    expect(el.querySelector('[role="alert"]')!.textContent).toContain('js-servers.settings_load_failed');

    (ctx.dataHandler as any).getQuietly.and.returnValue(of(settings()));
    (el.querySelector('.ss-note .ss-link') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(el.querySelector('.jsset-toggle')).not.toBeNull();

    (ctx.dataHandler as any).getQuietly.and.returnValue(throwError(() => new HttpErrorResponse({ status: 500 })));
    fixture.componentInstance.load(true);
    fixture.detectChanges();
    expect(fixture.componentInstance.loadFailed()).toBeFalse();
    expect(el.querySelector('.jsset-toggle')).not.toBeNull();

    fixture.componentInstance.settings.set(null);
    fixture.componentInstance.load(true);
    expect(fixture.componentInstance.loadFailed()).toBeTrue();
  });

  /**
   * @description The page refreshes itself every minute while the tab is visible, not while hidden.
   * @input Rendered; 60 s visible; 60 s hidden.
   * @output 2 loads, then still 2.
   */
  it('refreshes every minute while visible', fakeAsync(() => {
    render();
    const calls = (ctx.dataHandler as any).getQuietly.calls;
    tick(JsServersSettingsComponent.POLL_INTERVAL_MS);
    expect(calls.count()).toBe(2);

    const hidden = spyOnProperty(document, 'hidden', 'get').and.returnValue(true);
    tick(JsServersSettingsComponent.POLL_INTERVAL_MS);
    expect(calls.count()).toBe(2);
    hidden.and.callThrough();
    discardPeriodicTasks();
  }));

  /**
   * @description The fallbacks of the texts: a missing text is '' in a filled one and null alone.
   * @input fill() / text() of an unknown key.
   * @output '' and null.
   */
  it('falls back for a missing text', () => {
    render();
    expect(fixture.componentInstance.fill('nothing', { a: 1 })).toBe('');
    expect(fixture.componentInstance.text('nothing')).toBeNull();
  });
});
