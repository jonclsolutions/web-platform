/**
 * @file captcha.component.spec.ts
 * @path src/app/shared/components/captcha/captcha.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of CaptchaComponent (invisible bot protection of the public forms):
 *   invisible Turnstile render, token on submit (immediate / awaited / unavailable / timeout /
 *   failed check), reset after a refusal, honeypot field ignored by password managers, load error
 *   text and removal of the widget (also when it finishes rendering after the form was closed).
 * @dependencies
 * - TurnstileService replaced by spies (no Cloudflare script in a test).
 */

import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { PublicTextEditorService } from '../../../public/text-editor/public-text-editor.service';
import { CAPTCHA_TOKEN_TIMEOUT_MS, CaptchaComponent, HONEYPOT_FIELD } from './captcha.component';
import { TurnstileService } from '../../../core/services/turnstile.service';
import { CaptchaUnavailableError } from '../../utils/public-form-errors';

describe('CaptchaComponent', () => {
  let fixture: ComponentFixture<CaptchaComponent>;
  let component: CaptchaComponent;
  let turnstile: { render: jasmine.Spy; reset: jasmine.Spy; remove: jasmine.Spy };

  /** Creates the component; `render` is the answer of TurnstileService.render(). */
  function create(render: Promise<string>): void {
    turnstile = {
      render: jasmine.createSpy('render').and.returnValue(render),
      reset: jasmine.createSpy('reset'),
      remove: jasmine.createSpy('remove')
    };
    TestBed.configureTestingModule({ imports: [CaptchaComponent], providers: [{ provide: TurnstileService, useValue: turnstile }] });
    fixture = TestBed.createComponent(CaptchaComponent);
    component = fixture.componentInstance;
    component.loadErrorText = 'No captcha';
    fixture.detectChanges();
  }

  /** Callback arguments of the render() call: [onSuccess, onExpired]. */
  const callbacks = () => turnstile.render.calls.mostRecent().args.slice(1, 3) as [(t: string) => void, () => void];

  /**
   * @description Invisible widget; nextToken() waits for the background check and emits at once
   *   when it is done; expiry and reset() drop the token (reset also restarts the check); the
   *   honeypot (`jsw_hp`) is hidden from people, ignored by password managers and its value is
   *   sent; destroy removes the widget.
   * @input render 'w1'; nextToken before / after the success callback; expired; reset; destroy.
   * @output render(container, …, {auto, interaction-only}); tokens 'tok' (awaited) and 'tok'
   *   (immediate); no token after expiry / reset; reset('w1'); FormData captcha_token + jsw_hp; the
   *   same two fields for a JSON body (fields()); remove('w1').
   */
  it('supplies the token of the invisible check', async () => {
    create(Promise.resolve('w1'));
    await fixture.whenStable();
    const [container, , , options] = turnstile.render.calls.mostRecent().args;
    expect(container).toBe(fixture.nativeElement.querySelector('.captcha-widget'));
    expect(options).toEqual({ theme: 'auto', appearance: 'interaction-only' });
    const [onSuccess, onExpired] = callbacks();

    const got: string[] = [];
    component.nextToken().subscribe(t => got.push(t));
    expect(got).toEqual([]);
    onSuccess('tok');
    component.nextToken().subscribe(t => got.push(t));
    expect(got).toEqual(['tok', 'tok']);

    onExpired();
    const late: string[] = [];
    const sub = component.nextToken().subscribe(t => late.push(t));
    component.reset();
    expect(late).toEqual([]);
    expect(turnstile.reset).toHaveBeenCalledWith('w1');
    sub.unsubscribe();

    const trap = fixture.nativeElement.querySelector('input[name="jsw_hp"]') as HTMLInputElement;
    expect(HONEYPOT_FIELD).toBe('jsw_hp');
    expect(trap.tabIndex).toBe(-1);
    expect(trap.getAttribute('autocomplete')).toBe('off');
    expect(['data-1p-ignore', 'data-lpignore', 'data-bwignore'].map(a => trap.getAttribute(a)))
      .toEqual(['true', 'true', 'true']);
    expect(trap.closest('[aria-hidden="true"]')).not.toBeNull();
    trap.value = 'bot';
    const fd = new FormData();
    component.appendTo(fd, 'tok');
    expect([fd.get('captcha_token'), fd.get('jsw_hp'), fd.get('website')]).toEqual(['tok', 'bot', null]);
    expect(component.fields('tok')).toEqual({ captcha_token: 'tok', jsw_hp: 'bot' });

    fixture.destroy();
    expect(turnstile.remove).toHaveBeenCalledWith('w1');
  });

  /**
   * @description A script that cannot be loaded shows the translated error; a waiting and a later
   *   nextToken() fail with CaptchaUnavailableError; reset() does not touch the widget.
   * @input nextToken() before the load fails; render rejects; nextToken() after.
   * @output '.captcha-error' 'No captcha'; two CaptchaUnavailableError; no turnstile.reset.
   */
  it('reports a captcha that cannot be loaded', async () => {
    let reject!: (e: Error) => void;
    create(new Promise<string>((_, r) => (reject = r)));
    const errors: unknown[] = [];
    component.nextToken().subscribe({ error: e => errors.push(e) });
    reject(new Error('blocked'));
    await fixture.whenStable();
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('.captcha-error').textContent.trim()).toBe('No captcha');
    component.nextToken().subscribe({ error: e => errors.push(e) });
    expect(errors.length).toBe(2);
    expect(errors.every(e => e instanceof CaptchaUnavailableError)).toBeTrue();
    component.reset();
    expect(turnstile.reset).not.toHaveBeenCalled();
  });

  /**
   * @description A failed background check (Turnstile error callback) ends a waiting submit at
   *   once with CaptchaUnavailableError - the visitor does not wait for the timeout (VP-26); a
   *   token after the retry is supplied again.
   * @input nextToken() waiting; error callback; nextToken() again; success callback 'tok2'.
   * @output First: CaptchaUnavailableError without any timer; second: 'tok2'.
   */
  it('fails a waiting submit at once when the check fails', async () => {
    create(Promise.resolve('w1'));
    await fixture.whenStable();
    const args = turnstile.render.calls.mostRecent().args;
    const onSuccess = args[1] as (t: string) => void;
    const onError = args[4] as () => void;
    const errors: unknown[] = [];
    component.nextToken().subscribe({ error: e => errors.push(e) });
    onError();
    expect(errors.length).toBe(1);
    expect(errors[0] instanceof CaptchaUnavailableError).toBeTrue();

    const got: string[] = [];
    component.nextToken().subscribe(t => got.push(t));
    onSuccess('tok2');
    expect(got).toEqual(['tok2']);
    fixture.destroy();
  });

  /**
   * @description A check that gives no token within the limit fails with CaptchaUnavailableError.
   * @input nextToken(); no callback for CAPTCHA_TOKEN_TIMEOUT_MS.
   * @output CaptchaUnavailableError.
   */
  it('gives up after the timeout', fakeAsync(() => {
    create(Promise.resolve('w1'));
    tick();
    let error: unknown;
    component.nextToken().subscribe({ error: e => (error = e) });
    tick(CAPTCHA_TOKEN_TIMEOUT_MS);
    expect(error instanceof CaptchaUnavailableError).toBeTrue();
    fixture.destroy();
  }));

  /**
   * @description A widget finishing its render after the form was closed is removed at once.
   * @input Destroy before render resolves 'late'.
   * @output remove('late').
   */
  it('removes a widget rendered after destroy', async () => {
    let resolve!: (id: string) => void;
    create(new Promise<string>(r => (resolve = r)));
    fixture.destroy();
    resolve('late');
    await Promise.resolve();
    await Promise.resolve();
    expect(turnstile.remove).toHaveBeenCalledWith('late');
  });

  /**
   * @description In the visual text editor of the admin the widget is not rendered - no request to
   *   Cloudflare, no error text; the honeypot stays (the page looks the same).
   * @input PublicTextEditorService active
   * @output render not called; no .captcha-error; the trap field present
   */
  it('stays off in the visual text editor', () => {
    const editorTurnstile = { render: jasmine.createSpy('render'), reset: jasmine.createSpy('reset'), remove: jasmine.createSpy('remove') };
    TestBed.configureTestingModule({
      imports: [CaptchaComponent],
      providers: [{ provide: TurnstileService, useValue: editorTurnstile }, { provide: PublicTextEditorService, useValue: { active: true } }],
    });
    const editorFixture = TestBed.createComponent(CaptchaComponent);
    editorFixture.detectChanges();
    expect(editorTurnstile.render).not.toHaveBeenCalled();
    expect(editorFixture.nativeElement.querySelector('.captcha-error')).toBeNull();
    expect(editorFixture.nativeElement.querySelector(`input[name="${HONEYPOT_FIELD}"]`)).not.toBeNull();
  });
});
