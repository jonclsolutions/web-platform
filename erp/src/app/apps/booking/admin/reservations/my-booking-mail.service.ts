/**
 * @file my-booking-mail.service.ts
 * @path src/app/apps/booking/admin/reservations/my-booking-mail.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The signed-in user's own e-mails about new reservations (zadání R7) -
 *   `GET / PUT booking/my-notifications`: off by default, each account switches it for itself.
 *   Shown as a small envelope toggle in the header of the page Rezervace - set once, so it stays
 *   out of the way; after a change a short notice says what it does (flip()), also when the
 *   account cannot get them now (`delivered` false - e.g. an e-mail the e-mail policy refuses).
 *   A failed save puts the previous state back. Provided by the page (ReservationsComponent) -
 *   loaded once per visit, never kept across a sign-out or another user.
 * @dependencies DataHandler (quiet variants + reportError), AlertDialogService (the notice),
 *   AdminLocalizationService (booking-reservations.my_mail_*)
 */

import { Injectable, inject, signal } from '@angular/core';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { DataHandler } from '../../../../core/services/data-handler.service';

/** @description The choice of the user. */
export interface MyBookingMail {
  /** Switched on. */
  email: boolean;
  /** The account gets the e-mails now (switched on and allowed). */
  delivered: boolean;
}

/** @description Endpoint of the choice. */
export const MY_BOOKING_MAIL_URL = 'booking/my-notifications';

@Injectable()
export class MyBookingMailService {
  private readonly dataHandler = inject(DataHandler);
  private readonly alert = inject(AlertDialogService);
  private readonly i18n = inject(AdminLocalizationService);

  /** The choice (null until loaded / when unavailable). */
  readonly state = signal<MyBookingMail | null>(null);
  /** A change is being saved. */
  readonly saving = signal(false);
  private requested = false;

  /** @description Loads the choice once (later calls keep the loaded state). */
  load(): void {
    if (this.requested) return;
    this.requested = true;
    this.dataHandler.getQuietly<MyBookingMail>(MY_BOOKING_MAIL_URL).subscribe({
      next: (state) => this.state.set(state),
      error: () => { this.requested = false; },
    });
  }

  /**
   * @description Turns the e-mails over (the envelope) and, once saved, says in a short notice
   *   what it does now - also that they cannot come to this account now. Nothing before the load
   *   or while saving; a failure keeps the previous state.
   */
  flip(): void {
    const previous = this.state();
    if (!previous || this.saving()) return;
    const on = !previous.email;
    this.state.set({ ...previous, email: on });
    this.saving.set(true);
    this.dataHandler.putQuietly<MyBookingMail>(MY_BOOKING_MAIL_URL, { email: on }).subscribe({
      next: (state) => {
        this.state.set(state);
        this.saving.set(false);
        const t = (key: string) => this.i18n.getValue(`booking-reservations.${key}`);
        const text = on && !state.delivered ? t('my_mail_not_delivered') : `${t(on ? 'my_mail_on' : 'my_mail_off')}. ${t('my_mail_hint')}`;
        this.alert.open(t('my_mail_label'), text, on && state.delivered ? 'success' : 'info');
      },
      error: (err) => {
        this.state.set(previous);
        this.saving.set(false);
        this.dataHandler.reportError(err);
      },
    });
  }
}
