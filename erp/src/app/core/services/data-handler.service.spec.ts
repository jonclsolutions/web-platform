/**
 * @file data-handler.service.spec.ts
 * @path src/app/core/services/data-handler.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of DataHandler (admin HTTP wrapper; one API envelope `{data, meta?}`,
 *   finding #6): request shaping (headers, query
 *   params, `{data}` unwrapping, multipart PUT / PATCH via POST + `_method`) and the single error
 *   dialog of handleError (translated texts with placeholders, original error rethrown).
 * @dependencies
 * - HttpTestingController (no real request), AlertDialogService spy, AdminLocalizationService stub
 *   whose templates contain the placeholders the service fills in.
 */

import { TestBed } from '@angular/core/testing';
import { provideHttpClient, HttpErrorResponse, HttpEventType } from '@angular/common/http';
import { provideHttpClientTesting, HttpTestingController } from '@angular/common/http/testing';

import { DataHandler } from './data-handler.service';
import { BACKGROUND_REQUEST } from '../interceptors/background-request';
import { AlertDialogService } from './alert-dialog.service';
import { AdminLocalizationService } from './admin-localization.service';
import { environment } from '../../../environments/environment';

/** Translation templates of the `data-handler` section used by the stub. */
const TEMPLATES: Record<string, string> = {
  'data-handler.unknown_error': 'Unknown error',
  'data-handler.client_side_error': 'Client-side error: {message}',
  'data-handler.network_error': 'No connection',
  'data-handler.cannot_delete_own_account': 'Cannot delete own account',
  'data-handler.forbidden_fallback': 'Forbidden',
  'data-handler.validation_error': 'Validation ({status}): {errors}',
  'data-handler.form_refused': 'Not saved. {errors}',
  'data-handler.client_error_with_message': 'Client ({status}): {message}',
  'data-handler.client_error': 'Client error {status} {statusText}',
  'data-handler.server_error': 'Server ({status}): {statusText}',
  'data-handler.server_error_default_text': 'Internal error',
  'data-handler.dialog_title': 'Error'
};

describe('DataHandler', () => {
  let service: DataHandler;
  let http: HttpTestingController;
  let alert: jasmine.SpyObj<AlertDialogService>;
  let getValue: jasmine.Spy;
  /** Texts of the refusals with their own code (`data-handler.codes`). */
  const CODES: Record<string, string> = { ACCOUNT_ABOVE_YOU: 'Account above you' };
  const base = environment.base_api_url;

  beforeEach(() => {
    alert = jasmine.createSpyObj<AlertDialogService>('AlertDialogService', ['open']);
    getValue = jasmine.createSpy('getValue').and.callFake((key: string) => TEMPLATES[key] ?? key);
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(), provideHttpClientTesting(),
        { provide: AlertDialogService, useValue: alert },
        { provide: AdminLocalizationService, useValue: { getValue, getMergedSection: (section: string) => (section === 'data-handler' ? { codes: CODES, rules: { unique: 'Used already' } } : {}) } }
      ]
    });
    service = TestBed.inject(DataHandler);
    http = TestBed.inject(HttpTestingController);
    spyOn(console, 'error');
  });

  afterEach(() => http.verify());

  /**
   * @description Fails a GET with the given error and returns what reached the subscriber.
   * @param error HttpErrorResponse init (status, statusText, error body).
   * @returns The error passed to the subscriber's error callback.
   */
  function failWith(error: { status: number; statusText?: string; error?: any }): any {
    let received: any;
    service.get('items').subscribe({ error: e => (received = e) });
    http.expectOne(`${base}/items`).flush(error.error ?? null, { status: error.status, statusText: error.statusText ?? '' });
    return received;
  }

  /**
   * @description Collections: JSON headers, params without null / undefined, the `data` of the
   *   envelope returned (finding #6 - one envelope, no guessing any more).
   * @input getCollection('items', {page: 2, search: null, sort: undefined}) answered {data: [A]}.
   * @output GET with Accept + Content-Type JSON and only page=2; result [A].
   */
  it('getCollection unwraps data and skips empty params', () => {
    let first: any;
    service.getCollection('items', { page: 2, search: null, sort: undefined }).subscribe(r => (first = r));
    const req = http.expectOne(r => r.url === `${base}/items`);
    expect(req.request.method).toBe('GET');
    expect(req.request.headers.get('Accept')).toBe('application/json');
    expect(req.request.headers.get('Content-Type')).toBe('application/json');
    expect(req.request.params.keys()).toEqual(['page']);
    expect(req.request.params.get('page')).toBe('2');
    req.flush({ data: [{ id: 1 }] });

    expect(first).toEqual([{ id: 1 }]);
  });

  /**
   * @description get / getOne return the payload; getPaginatedCollection and getWithMeta keep
   *   the envelope (`meta` = pagination / extra information, finding #6).
   * @input get → {data: {a: 1}}; getPaginatedCollection → {data: [], meta: {total: 0, …}};
   *   getOne → {data: {id: 1}}; getWithMeta → {data: [x], meta: {has_more_older_messages: true}}.
   * @output {a: 1}; the page; {id: 1}; the envelope.
   */
  it('get, getPaginatedCollection, getOne and getWithMeta', () => {
    const results: any[] = [];
    const page = { data: [], meta: { total: 0, per_page: 15, current_page: 1, last_page: 1 } };
    service.get('a').subscribe(r => results.push(r));
    http.expectOne(`${base}/a`).flush({ data: { a: 1 } });
    service.getPaginatedCollection('p').subscribe(r => results.push(r));
    http.expectOne(`${base}/p`).flush(page);
    service.getOne('o').subscribe(r => results.push(r));
    http.expectOne(`${base}/o`).flush({ data: { id: 1 } });
    service.getWithMeta('m').subscribe(r => results.push(r));
    http.expectOne(`${base}/m`).flush({ data: ['x'], meta: { has_more_older_messages: true } });

    expect(results).toEqual([{ a: 1 }, page, { id: 1 }, { data: ['x'], meta: { has_more_older_messages: true } }]);
  });

  /**
   * @description getQuietly returns the payload and passes an error on WITHOUT the error dialog.
   * @input getQuietly → {data: [1]}; getQuietly → 500.
   * @output [1]; the error reaches the subscriber (status 500); alert not opened.
   */
  it('getQuietly does not open the error dialog', () => {
    const results: any[] = [];
    let status = 0;
    service.getQuietly('q').subscribe(r => results.push(r));
    http.expectOne(`${base}/q`).flush({ data: [1] });
    service.getQuietly('q').subscribe({ error: e => (status = e.status) });
    http.expectOne(`${base}/q`).flush(null, { status: 500, statusText: 'Server Error' });
    expect(results).toEqual([[1]]);
    expect(status).toBe(500);
    expect(alert.open).not.toHaveBeenCalled();
  });

  /**
   * @description getInBackground returns the payload, passes an error on WITHOUT the error dialog
   *   and marks the request as a background one (no global loading overlay); each request has
   *   its own context.
   * @input getInBackground → {data: [1]}; getInBackground → 500.
   * @output [1]; BACKGROUND_REQUEST true; two different contexts; the error reaches the subscriber
   *   (status 500); alert not opened.
   */
  it('getInBackground runs without the dialog and the loading overlay', () => {
    const results: any[] = [];
    let status = 0;
    service.getInBackground('b').subscribe(r => results.push(r));
    const first = http.expectOne(`${base}/b`);
    expect(first.request.context.get(BACKGROUND_REQUEST)).toBeTrue();
    first.flush({ data: [1] });
    service.getInBackground('b').subscribe({ error: e => (status = e.status) });
    const second = http.expectOne(`${base}/b`);
    expect(second.request.context).not.toBe(first.request.context);
    second.flush(null, { status: 500, statusText: 'Server Error' });
    expect(results).toEqual([[1]]);
    expect(status).toBe(500);
    expect(alert.open).not.toHaveBeenCalled();
  });

  /**
   * @description getWithMetaQuietly keeps the envelope and passes an error on WITHOUT the dialog.
   * @input getWithMetaQuietly → {data: [1], meta: {total: 1}}; → 404.
   * @output the envelope; the error reaches the subscriber (status 404); alert not opened.
   */
  it('getWithMetaQuietly does not open the error dialog', () => {
    const results: any[] = [];
    let status = 0;
    service.getWithMetaQuietly('h').subscribe(r => results.push(r));
    http.expectOne(`${base}/h`).flush({ data: [1], meta: { total: 1 } });
    service.getWithMetaQuietly('h').subscribe({ error: e => (status = e.status) });
    http.expectOne(`${base}/h`).flush(null, { status: 404, statusText: 'Not Found' });
    expect(results).toEqual([{ data: [1], meta: { total: 1 } }]);
    expect(status).toBe(404);
    expect(alert.open).not.toHaveBeenCalled();
  });

  /**
   * @description reportError shows the standard error dialog of an error a quiet request handled
   *   itself and did not recognise (one place for the texts).
   * @input postQuietly → 500 (error kept by the caller); reportError(error).
   * @output no dialog before; alert opened once after reportError; nothing thrown.
   */
  it('reportError shows the dialog of a quietly handled error', () => {
    let error: any;
    service.postQuietly('q', {}).subscribe({ error: e => (error = e) });
    http.expectOne(`${base}/q`).flush(null, { status: 500, statusText: 'Server Error' });
    expect(alert.open).not.toHaveBeenCalled();
    expect(() => service.reportError(error)).not.toThrow();
    expect(alert.open).toHaveBeenCalledTimes(1);
  });

  /**
   * @description putQuietly sends a JSON PUT, returns the payload and passes an error on WITHOUT
   *   the error dialog (the caller explains e.g. a version conflict itself).
   * @input putQuietly({n: 1}) → {data: 'saved'}; putQuietly → 409.
   * @output Method PUT with the body; 'saved'; the error reaches the subscriber (status 409); alert not opened.
   */
  it('putQuietly does not open the error dialog', () => {
    const results: any[] = [];
    let status = 0;
    service.putQuietly('t/1', { n: 1 }).subscribe(r => results.push(r));
    const req = http.expectOne(`${base}/t/1`);
    expect(req.request.method).toBe('PUT');
    expect(req.request.body).toEqual({ n: 1 });
    req.flush({ data: 'saved' });
    service.putQuietly('t/1', { n: 2 }).subscribe({ error: e => (status = e.status) });
    http.expectOne(`${base}/t/1`).flush({ error_code: 'version_conflict' }, { status: 409, statusText: 'Conflict' });
    expect(results).toEqual(['saved']);
    expect(status).toBe(409);
    expect(alert.open).not.toHaveBeenCalled();
  });

  /**
   * @description post / put / patch send JSON and return `data`; delete sends DELETE and returns
   *   null for 204 or the payload of an answer with a body (e.g. kept trash records).
   * @input post({n: 1}), put({n: 2}), patch({n: 3}) answered {data: …}; delete ×2 (204; {data: {skipped_count: 1}}).
   * @output Methods POST / PUT / PATCH / DELETE with the bodies; 'created', 'replaced', 'patched', null, {skipped_count: 1}.
   */
  it('post, put, patch and delete with JSON bodies', () => {
    const results: any[] = [];
    service.post('items', { n: 1 }).subscribe(r => results.push(r));
    service.put('items/1', { n: 2 }).subscribe(r => results.push(r));
    service.patch('items/1', { n: 3 }).subscribe(r => results.push(r));
    service.delete('items/1').subscribe(r => results.push(r));
    service.delete('items/force-delete-all').subscribe(r => results.push(r));

    const reqs = http.match(() => true);
    expect(reqs.map(r => [r.request.method, r.request.body])).toEqual([
      ['POST', { n: 1 }], ['PUT', { n: 2 }], ['PATCH', { n: 3 }], ['DELETE', null], ['DELETE', null]
    ]);
    reqs[0].flush({ data: 'created' });
    reqs[1].flush({ data: 'replaced' });
    reqs[2].flush({ data: 'patched' });
    reqs[3].flush(null, { status: 204, statusText: 'No Content' });
    reqs[4].flush({ data: { skipped_count: 1 }, message: 'kept' });

    expect(results).toEqual(['created', 'replaced', 'patched', null, { skipped_count: 1 }]);
  });

  /**
   * @description uploadWithProgress reports the sending progress (%) and then the `data` of the
   *   answer; an error shows the one dialog and is rethrown.
   * @input upload of FormData; progress events 0/0, 50/200, 200/200; answer {data: {id: 3}}; a
   *   second upload answered 422 with an error_code without a text.
   * @output [{progress 0}, {progress 25}, {progress 100}, {done {id 3}}]; second: error 422, dialog.
   */
  it('uploadWithProgress reports the progress and the answer', () => {
    const events: any[] = [];
    const form = new FormData();
    form.append('file', new Blob(['x']), 'a.mp4');
    service.uploadWithProgress('media/web/home.demo_video', form).subscribe(e => events.push(e));
    const req = http.expectOne(`${base}/media/web/home.demo_video`);
    expect(req.request.reportProgress).toBeTrue();
    req.event({ type: HttpEventType.UploadProgress, loaded: 0 } as any);
    req.event({ type: HttpEventType.UploadProgress, loaded: 50, total: 200 } as any);
    req.event({ type: HttpEventType.UploadProgress, loaded: 200, total: 200 } as any);
    req.flush({ data: { id: 3 } });
    expect(events).toEqual([{ progress: 0 }, { progress: 25 }, { progress: 100 }, { done: { id: 3 } }]);

    let status = 0;
    service.uploadWithProgress('media/web/home.hero', form).subscribe({ error: e => (status = e.status) });
    http.expectOne(`${base}/media/web/home.hero`).flush({ message: 'x', error_code: 'UNKNOWN_X' }, { status: 422, statusText: 'Unprocessable' });
    expect(status).toBe(422);
    expect(alert.open).toHaveBeenCalled();
  });

  /**
   * @description postWithMeta returns the whole envelope - the record in `data`, extra information
   *   in `meta` (e.g. `activation_email_sent` of a new account, findings #11 / #6).
   * @input postWithMeta answered {data: {id: 1}, meta: {activation_email_sent: false}}.
   * @output The same envelope.
   */
  it('postWithMeta keeps the meta', () => {
    let result: any;
    service.postWithMeta('core/users', { a: 1 }).subscribe(r => (result = r));
    http.expectOne(`${base}/core/users`).flush({ data: { id: 1 }, meta: { activation_email_sent: false } });
    expect(result).toEqual({ data: { id: 1 }, meta: { activation_email_sent: false } });
  });

  /**
   * @description Multipart bodies: PUT / PATCH with FormData go as POST with `_method` (PHP does
   *   not parse multipart PUT), without a JSON Content-Type (browser sets the boundary);
   *   upload / uploadPut POST the FormData; all return the `data` of the answer.
   * @input put('items/1', FormData), patch('items/1', FormData), upload('files', FormData), uploadPut('files/1', FormData).
   * @output 4 × POST; `_method` PUT / PATCH; no Content-Type; results 'put', 'patch', {id 9}, {id 10}.
   */
  it('sends FormData as POST with a method override', () => {
    const results: any[] = [];
    const form = () => { const f = new FormData(); f.append('file', new Blob(['x']), 'a.txt'); return f; };
    service.put('items/1', form()).subscribe(r => results.push(r));
    service.patch('items/1', form()).subscribe(r => results.push(r));
    service.upload('files', form()).subscribe(r => results.push(r));
    service.uploadPut('files/1', form()).subscribe(r => results.push(r));

    const reqs = http.match(() => true);
    expect(reqs.map(r => r.request.method)).toEqual(['POST', 'POST', 'POST', 'POST']);
    expect((reqs[0].request.body as FormData).get('_method')).toBe('PUT');
    expect((reqs[1].request.body as FormData).get('_method')).toBe('PATCH');
    expect(reqs.every(r => r.request.headers.has('Content-Type'))).toBeFalse();
    reqs[0].flush({ data: 'put' });
    reqs[1].flush({ data: 'patch' });
    reqs[2].flush({ data: { id: 9 } });
    reqs[3].flush({ data: { id: 10 } });

    expect(results).toEqual(['put', 'patch', { id: 9 }, { id: 10 }]);
  });

  /**
   * @description Network / client-side failures: status 0 shows the connection text, an
   *   ErrorEvent its message; the ORIGINAL HttpErrorResponse reaches the caller.
   * @input Request failing with status 0; request failing with an ErrorEvent('reset').
   * @output Dialog ('Error', 'No connection', 'danger'); dialog 'Client-side error: reset'; the
   *   subscriber gets the HttpErrorResponse.
   */
  it('reports network and client-side errors', () => {
    const received = failWith({ status: 0 });
    expect(alert.open).toHaveBeenCalledWith('Error', 'No connection', 'danger');
    expect(received instanceof HttpErrorResponse).toBeTrue();
    expect(received.status).toBe(0);

    service.get('items').subscribe({ error: () => undefined });
    http.expectOne(`${base}/items`).error(new ErrorEvent('network', { message: 'reset' }));
    expect(alert.open).toHaveBeenCalledWith('Error', 'Client-side error: reset', 'danger');
  });

  /**
   * @description 403: own-account code, backend message, fallback text.
   * @input 403 {error_code: CANNOT_DELETE_OWN_ACCOUNT}; 403 {message: 'No access'}; 403 without body.
   * @output 'Cannot delete own account'; 'No access'; 'Forbidden'.
   */
  it('reports forbidden errors', () => {
    failWith({ status: 403, error: { error_code: 'CANNOT_DELETE_OWN_ACCOUNT' } });
    failWith({ status: 403, error: { message: 'No access' } });
    failWith({ status: 403 });

    expect(alert.open.calls.allArgs().map(a => a[1])).toEqual(['Cannot delete own account', 'No access', 'Forbidden']);
  });

  /**
   * @description A refused form with the broken rules: the known one in the language of the administration (with the name of its field), a
   *   message of the API for the others.
   * @input 422 {errors: {sku: [Taken], x: [Own message]}, failed: {sku: unique}}.
   * @output 'Not saved. sku: Used already; Own message'.
   */
  it('translates the rules of a refused form', () => {
    failWith({ status: 422, error: { errors: { sku: ['Taken'], x: ['Own message'] }, failed: { sku: { rule: 'unique' } } } });
    expect(alert.open.calls.mostRecent().args[1]).toBe('Not saved. sku: Used already; Own message');
  });

  /**
   * @description 4xx: validation errors joined, backend message, errors without 422, status
   *   text only (trimmed when empty). Placeholder values from the backend are inserted literally.
   * @input 422 {errors: {name: [a], email: [b]}}; 409 {message: 'Locked $1 {status}'}; 400 {errors: {x: [c]}};
   *        404 'Not Found' without body; 404 with a blank status text (HTTP/2 sends none).
   * @output 'Validation (422): a; b'; 'Client (409): Locked $1 {status}'; 'Validation (400): c';
   *   'Client error 404 Not Found'; 'Client error 404'.
   */
  it('reports client errors', () => {
    failWith({ status: 422, error: { errors: { name: ['a'], email: ['b'] } } });
    failWith({ status: 409, error: { message: 'Locked $1 {status}' } });
    failWith({ status: 400, error: { errors: { x: ['c'] } } });
    failWith({ status: 404, statusText: 'Not Found' });
    failWith({ status: 404, statusText: ' ' });

    expect(alert.open.calls.allArgs().map(a => a[1])).toEqual([
      'Validation (422): a; b', 'Client (409): Locked $1 {status}', 'Validation (400): c', 'Client error 404 Not Found', 'Client error 404'
    ]);
  });

  /**
   * @description 422 EMAIL_POLICY_SELF_LOCKOUT (e-mail policy change that would lock out the
   *   acting sysadmin, 2026-10-24) shows the translated text, not the English API message.
   * @input 422 {message: 'This change would block…', error_code: 'EMAIL_POLICY_SELF_LOCKOUT'}.
   * @output dialog text = data-handler.email_policy_self_lockout.
   */
  it('translates the self lock-out refusal of the e-mail policy', () => {
    failWith({ status: 422, error: { message: 'This change would block your own login', error_code: 'EMAIL_POLICY_SELF_LOCKOUT' } });
    expect(alert.open.calls.mostRecent().args[1]).toBe('data-handler.email_policy_self_lockout');
  });

  /**
   * @description 403 PASSWORD_CONFIRMATION_REQUIRED refused again after a confirmation shows the
   *   translated text, not the English API message; a prompt the user cancelled (marked by the
   *   interceptor, 2026-11-27) shows no dialog at all.
   * @input 403 {message: 'Confirm this operation with your password.', error_code: 'PASSWORD_CONFIRMATION_REQUIRED', scope: 'user:1'};
   *   the same with confirmation_cancelled true.
   * @output dialog text = data-handler.password_confirmation_required; no further dialog for the cancelled one.
   */
  it('translates a refused password confirmation and stays silent on a cancelled one', () => {
    failWith({ status: 403, error: { message: 'Confirm this operation with your password.', error_code: 'PASSWORD_CONFIRMATION_REQUIRED', scope: 'user:1' } });
    expect(alert.open.calls.mostRecent().args[1]).toBe('data-handler.password_confirmation_required');
    const shown = alert.open.calls.count();
    failWith({ status: 403, error: { message: 'Confirm', error_code: 'PASSWORD_CONFIRMATION_REQUIRED', scope: 'user:1', confirmation_cancelled: true } });
    expect(alert.open.calls.count()).toBe(shown);
  });

  /**
   * @description 5xx: status text or the default text; an unexpected status (3xx) keeps the
   *   unknown-error text; a template placeholder without value stays visible.
   * @input 500 'Internal Server Error'; 503 with blank status text; 302; server_error template
   *        changed to contain {unknown}.
   * @output 'Server (500): Internal Server Error'; 'Server (503): Internal error'; 'Unknown error';
   *   '{unknown} 500'.
   */
  it('reports server errors and keeps unknown placeholders', () => {
    failWith({ status: 500, statusText: 'Internal Server Error' });
    failWith({ status: 503, statusText: '  ' });
    failWith({ status: 302 });
    TEMPLATES['data-handler.server_error'] = '{unknown} {status}';
    failWith({ status: 500, statusText: 'X' });
    TEMPLATES['data-handler.server_error'] = 'Server ({status}): {statusText}';

    expect(alert.open.calls.allArgs().map(a => a[1])).toEqual([
      'Server (500): Internal Server Error', 'Server (503): Internal error', 'Unknown error', '{unknown} 500'
    ]);
  });

  /**
   * @description The localization service is resolved lazily on the first error and reused.
   * @input Two failing requests.
   * @output getValue called for both dialogs (same stub instance), dialog_title read per error.
   */
  it('resolves the localization lazily', () => {
    expect(getValue).not.toHaveBeenCalled();
    failWith({ status: 0 });
    failWith({ status: 0 });
    expect(getValue.calls.allArgs().filter(a => a[0] === 'data-handler.dialog_title').length).toBe(2);
  });

  /**
   * @description A refusal with its own code gets the text of `data-handler.codes` (whatever the
   *   status); a code without a text falls back to the general messages.
   * @input 403 {error_code: ACCOUNT_ABOVE_YOU, message}; 429 {error_code: UNKNOWN_CODE, message: 'Slow down'}.
   * @output 'Account above you'; the general 4xx text with 'Slow down'.
   */
  it('translates a refusal by its code', () => {
    failWith({ status: 403, error: { error_code: 'ACCOUNT_ABOVE_YOU', message: 'English text' } });
    failWith({ status: 429, error: { error_code: 'UNKNOWN_CODE', message: 'Slow down' } });

    const texts = alert.open.calls.allArgs().map(a => a[1]);
    expect(texts[0]).toBe('Account above you');
    expect(texts[1]).toContain('Slow down');
  });
});
