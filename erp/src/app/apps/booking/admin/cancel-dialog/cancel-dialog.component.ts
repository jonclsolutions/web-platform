/**
 * @file cancel-dialog.component.ts
 * @path src/app/apps/booking/admin/cancel-dialog/cancel-dialog.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Popup of cancelling reservations by the administration: one reservation (its row
 *   button / record popup), or a whole day of one event (illness, a closed day) - the upcoming
 *   confirmed reservations of that day are listed first (begun / past ones are never cancelled -
 *   B5), and the day can be closed at once (an exception "closed", so the freed times are not
 *   booked again - B15, on by default). With a reason for the visitors and the e-mail about the
 *   cancellation (off by default - decision R5 of the brief).
 * @dependencies
 * - DataHandler: booking/reservations (GET of the day), booking/reservations/:id/cancel and
 *   booking/reservations/bulk-cancel (POST).
 * - AlertDialogService: the result.
 * - AdminModalComponent: the frame of the popup.
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { HttpErrorResponse } from '@angular/common/http';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { AdminModalComponent } from '../../../../admin/components/admin-modal/admin-modal.component';
import { BookingEvent, BookingReservation, formatWhen, localDay } from '../booking.models';

@Component({
  selector: 'app-booking-cancel-dialog',
  standalone: true,
  imports: [FormsModule, AdminModalComponent],
  templateUrl: './cancel-dialog.component.html',
  styleUrls: ['./cancel-dialog.component.css', '../../../../admin/shared-styles/modal.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CancelDialogComponent implements OnInit {
  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly alert = inject(AlertDialogService);
  private readonly cd = inject(ChangeDetectorRef);

  /** One reservation to cancel; null = a whole day (the events below). */
  @Input() reservation: BookingReservation | null = null;
  /** Events of the choice of the day mode. */
  @Input() events: BookingEvent[] = [];
  /** Event chosen at the start (the filter of the list), null = the first one. */
  @Input() initialEventId: number | null = null;
  /** Closed: true = something was cancelled (the list reloads). */
  @Output() closed = new EventEmitter<boolean>();

  eventId: number | null = null;
  day = localDay();
  /** Confirmed reservations of the day (null while loading). */
  dayReservations: BookingReservation[] | null = null;

  reason = '';
  /** E-mail about the cancellation to the visitors - off by default (decision R5). */
  sendEmail = false;
  /** Cancelling a day also closes it (an exception "closed" of the event). */
  closeDay = true;
  saving = false;

  /**
   * @description Text of the popup.
   * @param key Key in `booking-reservations`.
   */
  t(key: string): string {
    return this.i18n.getValue(`booking-reservations.${key}`);
  }

  ngOnInit(): void {
    if (this.reservation) return;
    const first = this.events.find(event => event.id === this.initialEventId) ?? this.events[0];
    this.eventId = first?.id ?? null;
    this.loadDay();
  }

  /** A whole day (not one reservation). */
  get dayMode(): boolean {
    return !this.reservation;
  }

  /** Number of the reservations the button cancels. */
  get count(): number {
    return this.dayMode ? (this.dayReservations?.length ?? 0) : 1;
  }

  /** Something to do: a reservation to cancel, or a day to close. */
  get canSubmit(): boolean {
    return this.count > 0 || (this.dayMode && this.closeDay && this.dayReservations !== null && !!this.eventId);
  }

  /** Label of the main button: cancel N reservations, or only close the day. */
  get submitLabel(): string {
    if (!this.dayMode) return this.t('cancel_button');
    return this.count > 0 ? this.t('cancel_day_button').replace('{count}', String(this.count)) : this.t('close_day_button');
  }

  /** Label of the cancel button of the footer (shared texts). */
  get closeLabel(): string {
    return this.i18n.getValue('shared.close');
  }

  /**
   * @description The time of a reservation for people.
   * @param reservation A reservation.
   */
  when(reservation: BookingReservation): string {
    return formatWhen(reservation.starts_at, reservation.ends_at, this.i18n.getDateLocale());
  }

  /** @description Loads the confirmed reservations of the chosen event and day. */
  loadDay(): void {
    if (!this.eventId || !/^\d{4}-\d{2}-\d{2}$/.test(this.day)) {
      this.dayReservations = [];
      return;
    }
    this.dayReservations = null;
    this.dataHandler.getCollection<BookingReservation>('booking/reservations', {
      event_id: this.eventId, day: this.day, preset: 'upcoming', no_pagination: 1, sort_by: 'starts_at', sort_direction: 'asc',
    }).subscribe({
      next: rows => {
        this.dayReservations = rows ?? [];
        this.cd.markForCheck();
      },
      error: () => {
        this.dayReservations = [];
        this.cd.markForCheck();
      },
    });
  }

  /**
   * @description Cancels the reservation / the reservations of the day (and closes the day when
   *   asked) and reports the result; a reservation cancelled meanwhile (409 BOOKING_CANCELLED)
   *   counts as done. A day without reservations can still be closed.
   */
  submit(): void {
    if (this.saving || !this.canSubmit) return;
    this.saving = true;
    const body = { reason: this.reason.trim() || null, send_email: this.sendEmail };
    const request$ = this.dayMode
      ? this.dataHandler.postQuietly<{ cancelled: number; day_closed?: boolean }>('booking/reservations/bulk-cancel', {
        // canSubmit: the reservations of the day are loaded
        ...body, ids: this.dayReservations!.map(r => r.id), ...(this.closeDay ? { close_event_id: this.eventId, close_date: this.day } : {}),
      })
      : this.dataHandler.postQuietly<unknown>(`booking/reservations/${this.reservation!.id}/cancel`, body);
    request$.subscribe({
      next: (answer: any) => {
        this.saving = false;
        const cancelled = this.dayMode ? Number(answer?.cancelled ?? 0) : 1;
        const closed = this.dayMode && answer?.day_closed ? ` ${this.t('cancel_day_closed')}` : '';
        this.alert.open(this.i18n.getValue('shared.success'), this.t('cancel_done').replace('{count}', String(cancelled)) + closed, 'success');
        this.closed.emit(true);
      },
      error: (error: HttpErrorResponse) => {
        this.saving = false;
        if (error?.status === 409 && error.error?.error_code === 'BOOKING_CANCELLED') {
          this.alert.open(this.i18n.getValue('shared.success'), this.t('cancel_already'), 'info');
          this.closed.emit(true);
        } else {
          this.dataHandler.reportError(error);
          this.cd.markForCheck();
        }
      },
    });
  }

  /** @description Closes the popup without cancelling. */
  close(): void {
    if (!this.saving) this.closed.emit(false);
  }
}
