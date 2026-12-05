/**
 * @file my-booking-mail.service.spec.ts
 * @path src/app/apps/booking/admin/reservations/my-booking-mail.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of MyBookingMailService (the envelope of the own e-mails about new
 *   reservations): loaded once (again after a failure), flipped with the notice of what it does
 *   now (also when the e-mails cannot come), nothing before the load or while saving, a failed
 *   save puts the previous state back and reports the error.
 * @dependencies createAdminTestContext (DataHandler / AlertDialogService spies, texts = keys).
 */

import { TestBed } from '@angular/core/testing';
import { Subject, of, throwError } from 'rxjs';
import { MY_BOOKING_MAIL_URL, MyBookingMail, MyBookingMailService } from './my-booking-mail.service';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('MyBookingMailService', () => {
  let ctx: AdminTestContext;
  let service: MyBookingMailService;
  let dataHandler: any;

  beforeEach(() => {
    ctx = createAdminTestContext();
    TestBed.configureTestingModule({ providers: [...ctx.providers, MyBookingMailService] });
    service = TestBed.inject(MyBookingMailService);
    dataHandler = ctx.dataHandler as any;
  });

  /**
   * @description Loads the choice once; a failed load may be tried again.
   * @input load() failing, load() twice answering {email false}.
   * @output state null after the failure; one more GET; state {email false, delivered false}.
   */
  it('loads the choice once', () => {
    dataHandler.getQuietly.and.returnValue(throwError(() => new Error('x')));
    service.load();
    expect(service.state()).toBeNull();
    dataHandler.getQuietly.and.returnValue(of({ email: false, delivered: false }));
    service.load();
    service.load();
    expect(dataHandler.getQuietly).toHaveBeenCalledTimes(2);
    expect(dataHandler.getQuietly).toHaveBeenCalledWith(MY_BOOKING_MAIL_URL);
    expect(service.state()).toEqual({ email: false, delivered: false });
  });

  /**
   * @description Switching on and off: PUT of the new value, the answer kept, a notice of what
   *   it does (success when the e-mails come, the "cannot come" text otherwise).
   * @input flip() on → {true, true}; flip() off → {false, false}; flip() on → {true, false}.
   * @output PUT {email: true}; notice my_mail_label / 'my_mail_on. my_mail_hint' success; then
   *   'my_mail_off. my_mail_hint' info; then my_mail_not_delivered info.
   */
  it('switches the e-mails with a notice', () => {
    service.state.set({ email: false, delivered: false });
    dataHandler.putQuietly.and.returnValue(of({ email: true, delivered: true }));
    service.flip();
    expect(dataHandler.putQuietly).toHaveBeenCalledWith(MY_BOOKING_MAIL_URL, { email: true });
    expect(service.state()).toEqual({ email: true, delivered: true });
    expect(ctx.alert.open).toHaveBeenCalledWith('booking-reservations.my_mail_label',
      'booking-reservations.my_mail_on. booking-reservations.my_mail_hint', 'success');

    dataHandler.putQuietly.and.returnValue(of({ email: false, delivered: false }));
    service.flip();
    expect(dataHandler.putQuietly).toHaveBeenCalledWith(MY_BOOKING_MAIL_URL, { email: false });
    expect(ctx.alert.open).toHaveBeenCalledWith('booking-reservations.my_mail_label',
      'booking-reservations.my_mail_off. booking-reservations.my_mail_hint', 'info');

    dataHandler.putQuietly.and.returnValue(of({ email: true, delivered: false }));
    service.flip();
    expect(ctx.alert.open).toHaveBeenCalledWith('booking-reservations.my_mail_label', 'booking-reservations.my_mail_not_delivered', 'info');
    expect(service.saving()).toBeFalse();
  });

  /**
   * @description Nothing before the load and nothing while a change is being saved; a failed save
   *   puts the previous state back and reports the error.
   * @input flip() without a state; flip() twice with a pending PUT; a failing PUT.
   * @output no PUT; one PUT, state on while saving; state back to off, reportError called.
   */
  it('guards the flip and restores a failed save', () => {
    service.flip();
    expect(dataHandler.putQuietly).not.toHaveBeenCalled();

    const pending = new Subject<MyBookingMail>();
    service.state.set({ email: false, delivered: false });
    dataHandler.putQuietly.and.returnValue(pending);
    service.flip();
    service.flip();
    expect(dataHandler.putQuietly).toHaveBeenCalledTimes(1);
    expect(service.state()!.email).toBeTrue();
    expect(service.saving()).toBeTrue();
    pending.error({ status: 500 });
    expect(service.state()).toEqual({ email: false, delivered: false });
    expect(service.saving()).toBeFalse();
    expect(dataHandler.reportError).toHaveBeenCalledWith({ status: 500 } as any);
    expect(ctx.alert.open).not.toHaveBeenCalled();
  });
});
