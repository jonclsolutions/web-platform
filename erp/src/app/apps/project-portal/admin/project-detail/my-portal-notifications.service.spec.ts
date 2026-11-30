/**
 * @file my-portal-notifications.service.spec.ts
 * @path src/app/apps/project-portal/admin/project-detail/my-portal-notifications.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of MyPortalNotificationsService (the user's own e-mails about the
 *   clients' activity, VP-16): loaded once (again only after a failed load), one switch saved at a
 *   time, the answer of the API taken over, a failed save restoring the previous state, turning the
 *   checkbox back and reporting the error.
 * @dependencies testing/admin-test-helpers (DataHandler double); the service is provided by the
 *   test like the project page does.
 */

import { TestBed } from '@angular/core/testing';
import { Subject, of, throwError } from 'rxjs';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';
import { MY_PORTAL_NOTIFICATIONS_URL, MyPortalNotificationsService } from './my-portal-notifications.service';

describe('MyPortalNotificationsService', () => {
  let ctx: AdminTestContext;
  let service: MyPortalNotificationsService;
  const dh = () => ctx.dataHandler as any;

  beforeEach(() => {
    ctx = createAdminTestContext();
    TestBed.configureTestingModule({ providers: [...ctx.providers, MyPortalNotificationsService] });
    service = TestBed.inject(MyPortalNotificationsService);
  });

  /**
   * @description load() asks once; a failed load may be tried again; the answer is the state.
   * @input load() failing; load() ×2 answering { true, false }.
   * @output getQuietly(MY_PORTAL_NOTIFICATIONS_URL) twice in total; state { true, false }.
   */
  it('loads the switches once', () => {
    dh().getQuietly.and.returnValue(throwError(() => new Error('offline')));
    service.load();
    expect(service.state()).toBeNull();
    dh().getQuietly.and.returnValue(of({ notify_client_messages: true, notify_approval_decisions: false }));
    service.load();
    service.load();
    expect(dh().getQuietly).toHaveBeenCalledTimes(2);
    expect(dh().getQuietly).toHaveBeenCalledWith(MY_PORTAL_NOTIFICATIONS_URL);
    expect(service.state()).toEqual({ notify_client_messages: true, notify_approval_decisions: false });
  });

  /**
   * @description A switch is shown changed at once and saved alone; while saving another change
   *   waits (refused, its checkbox turned back); the answer of the API wins; a failure restores
   *   the previous state, calls onFailure and reports the error; nothing is saved before the load.
   * @input set before load; loaded { true, true }; set(client, false) pending + set(approval, false);
   *   answer { false, true }; set(approval, false) failing.
   * @output no request; state { false, true } while saving, saving true, second refused with its
   *   callback; answer taken over; previous { false, true } back, callback, reportError(err).
   */
  it('saves one switch and restores it after a failure', () => {
    const refused = jasmine.createSpy('refused');
    service.set('notify_client_messages', false, refused);
    expect(dh().putQuietly).not.toHaveBeenCalled();
    expect(refused).toHaveBeenCalled();

    dh().getQuietly.and.returnValue(of({ notify_client_messages: true, notify_approval_decisions: true }));
    service.load();
    const pending = new Subject<any>();
    dh().putQuietly.and.returnValue(pending);
    service.set('notify_client_messages', false);
    expect(dh().putQuietly).toHaveBeenCalledWith(MY_PORTAL_NOTIFICATIONS_URL, { notify_client_messages: false });
    expect(service.state()).toEqual({ notify_client_messages: false, notify_approval_decisions: true });
    expect(service.saving()).toBeTrue();
    const waiting = jasmine.createSpy('waiting');
    service.set('notify_approval_decisions', false, waiting);
    expect(dh().putQuietly).toHaveBeenCalledTimes(1);
    expect(waiting).toHaveBeenCalled();
    pending.next({ notify_client_messages: false, notify_approval_decisions: true });
    expect(service.saving()).toBeFalse();

    const failure = new Error('500');
    const failed = jasmine.createSpy('failed');
    dh().putQuietly.and.returnValue(throwError(() => failure));
    service.set('notify_approval_decisions', false, failed);
    expect(service.state()).toEqual({ notify_client_messages: false, notify_approval_decisions: true });
    expect(failed).toHaveBeenCalled();
    expect(dh().reportError).toHaveBeenCalledWith(failure);
    expect(service.saving()).toBeFalse();
  });

  /**
   * @description toggle() saves the new state of the checkbox and turns it back after a failure.
   * @input checkbox checked → unchecked by the user; save fails; then unchecked → checked, save ok.
   * @output putQuietly { notify_client_messages: false }; checkbox checked again; then
   *   { notify_client_messages: true } and the checkbox stays checked.
   */
  it('turns the checkbox back after a failed save', () => {
    dh().getQuietly.and.returnValue(of({ notify_client_messages: true, notify_approval_decisions: true }));
    service.load();
    const box = document.createElement('input');
    box.type = 'checkbox';
    box.checked = false;
    dh().putQuietly.and.returnValue(throwError(() => new Error('offline')));
    service.toggle('notify_client_messages', box);
    expect(dh().putQuietly).toHaveBeenCalledWith(MY_PORTAL_NOTIFICATIONS_URL, { notify_client_messages: false });
    expect(box.checked).toBeTrue();

    dh().putQuietly.and.returnValue(of({ notify_client_messages: true, notify_approval_decisions: true }));
    box.checked = true;
    service.toggle('notify_client_messages', box);
    expect(box.checked).toBeTrue();
  });
});
