/**
 * @file reservation-dialog.component.ts
 * @path src/app/apps/booking/admin/reservation-dialog/reservation-dialog.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Popup "Nová rezervace" of the administration (a reservation by phone or in person):
 *   the event, the length of stay and the persons, a day with its coming times (free, full and
 *   over the window are all shown - the administration may book outside the window of the
 *   visitors) and the contact. A full time asks first and is booked over the capacity after
 *   "yes"; the confirmation e-mail only when ticked (off by default - decision #7). The times are
 *   a radio group: arrows move the choice (B32). With more languages of the reservations the
 *   language of the visitor is chosen too (his e-mails and cancel link; Czech by default).
 * @dependencies
 * - DataHandler: booking/events/:id/availability (GET), booking/reservations (POST, quiet - the
 *   refusals have their own texts here), languages/booking (cached by ResourceCacheService).
 * - ConfirmDialogService: booking over the capacity.
 * - AdminModalComponent: the frame of the popup.
 * @note The times of the API are the wall times of the place of the event (`zone` of the answer);
 *   a browser in another zone gets a note.
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { HttpErrorResponse } from '@angular/common/http';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import { AdminModalComponent } from '../../../../admin/components/admin-modal/admin-modal.component';
import { browserTimeZone } from '../../../../core/interceptors/timezone.interceptor';
import { ResourceCacheService } from '../../../../core/services/resource-cache.service';
import { BookingDay, BookingEvent, BookingSlot, formatLength, languagesOf, localDay } from '../booking.models';

/** The answer of the availability of the administration. */
interface AdminAvailability {
  days: BookingDay[];
  zone?: string;
}

/**
 * Days looked through for the first free time when the popup opens (audit C2 - not today without
 * times): today and 30 more - one request of the API takes less than `booking.availability_max_days`
 * (31) days.
 */
export const FIRST_FREE_DAYS = 30;

/** Simple check of an e-mail address (the API checks it properly). */
const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

@Component({
  selector: 'app-booking-reservation-dialog',
  standalone: true,
  imports: [FormsModule, AdminModalComponent],
  templateUrl: './reservation-dialog.component.html',
  styleUrls: ['./reservation-dialog.component.css', '../../../../admin/shared-styles/modal.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ReservationDialogComponent implements OnInit {
  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly confirm = inject(ConfirmDialogService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly resourceCache = inject(ResourceCacheService);

  /** Events that take reservations (not archived). */
  @Input() events: BookingEvent[] = [];
  /** Event chosen at the start (the filter of the list), null = the first one. */
  @Input() initialEventId: number | null = null;
  /** Closed: true = a reservation was created (the list reloads). */
  @Output() closed = new EventEmitter<boolean>();

  eventId: number | null = null;
  duration: number | null = null;
  persons = 1;
  day = localDay();
  /**
   * The day follows the first free time (from today) until the admin chooses a day himself
   * (arrows, the date) - audit C2: a popup opened late in the day starts on a day with times.
   */
  private seekFreeDay = true;

  /** The times of the day (null while loading). */
  slots: BookingSlot[] | null = null;
  loadingSlots = false;
  /** Zone of the times of the API (the place of the event). */
  zone = '';
  /** The chosen time. */
  slot: BookingSlot | null = null;

  name = '';
  email = '';
  phone = '';
  note = '';
  adminNote = '';
  /** Confirmation e-mail to the visitor - off by default (decision #7 of the brief). */
  sendEmail = false;
  /** Languages of the reservations (the choice is shown with more of them). */
  languages: { code: string; name: string }[] = [];
  /** Language of the visitor (his e-mails and cancel link). */
  lang = 'cz';

  saving = false;
  /** Mistakes of the form by field. */
  errors: Record<string, string> = {};

  /**
   * @description Text of the popup.
   * @param key Key in `booking-reservations`.
   */
  t(key: string): string {
    return this.i18n.getValue(`booking-reservations.${key}`);
  }

  ngOnInit(): void {
    const first = this.events.find(event => event.id === this.initialEventId) ?? this.events[0];
    if (first) this.selectEvent(first.id);
    this.resourceCache.get('booking:languages', () => this.dataHandler.getQuietly<{ code: string; name: string }[]>('languages/booking'), 60_000).subscribe({
      next: languages => {
        this.languages = languagesOf(languages, []);
        this.cd.markForCheck();
      },
      error: () => { /* Czech only - no choice */ },
    });
  }

  /** The chosen event. */
  get event(): BookingEvent | null {
    return this.events.find(event => event.id === this.eventId) ?? null;
  }

  /** The event counts persons (the field Persons is shown). */
  get countsPersons(): boolean {
    return this.event?.capacity_unit === 'persons';
  }

  /** Most persons of one reservation. */
  get maxPersons(): number {
    const event = this.event;
    return event ? (event.max_persons ?? event.capacity) : 1;
  }

  /** The times are in another zone than the browser (a note above them). */
  get otherZone(): boolean {
    const browser = browserTimeZone();
    return !!this.zone && !!browser && this.zone !== browser;
  }

  /**
   * @description A length for people ("1 h 30 min").
   * @param minutes The length.
   */
  lengthLabel(minutes: number): string {
    return formatLength(minutes, { h: this.t('length_hours'), min: this.t('length_minutes') });
  }

  /**
   * @description Chooses the event: its first length of stay, one person, then its times.
   * @param id Id of the event.
   */
  selectEvent(id: number | string): void {
    this.eventId = Number(id);
    const event = this.event;
    this.duration = event?.mode === 'duration' ? (event.durations?.[0] ?? null) : null;
    this.persons = 1;
    this.loadSlots();
  }

  /**
   * @description Moves the day (the arrows next to the date).
   * @param offset Days (−1 / +1).
   */
  shiftDay(offset: number): void {
    this.seekFreeDay = false;
    const [year, month, day] = this.day.split('-').map(Number);
    this.day = localDay(0, new Date(year, month - 1, day + offset));
    this.loadSlots();
  }

  /** @description The admin chose the day in the date field: from now on that day is kept. */
  chooseDay(): void {
    this.seekFreeDay = false;
    this.loadSlots();
  }

  /**
   * @description Loads the times of the chosen day (a change of the event, length, persons, day);
   *   until the admin chose a day, the times of the first day from today with a free time (else
   *   today with its message).
   */
  loadSlots(): void {
    this.slot = null;
    const event = this.event;
    if (!event || !/^\d{4}-\d{2}-\d{2}$/.test(this.day)) {
      this.slots = [];
      return;
    }
    this.slots = null;
    this.loadingSlots = true;
    const seek = this.seekFreeDay;
    const from = seek ? localDay() : this.day;
    const to = seek ? localDay(FIRST_FREE_DAYS) : this.day;
    const params = new URLSearchParams({ from, to, persons: String(Math.max(1, Number(this.persons) || 1)) });
    if (this.duration) params.set('duration', String(this.duration));
    this.dataHandler.get<AdminAvailability>(`booking/events/${event.id}/availability?${params.toString()}`).subscribe({
      next: answer => {
        this.loadingSlots = false;
        this.zone = answer?.zone ?? '';
        if (seek) {
          this.day = answer?.days?.find(day => day.slots.some(slot => slot.free))?.date ?? from;
        }
        this.slots = answer?.days?.find(day => day.date === this.day)?.slots ?? [];
        this.cd.markForCheck();
      },
      error: () => {
        this.loadingSlots = false;
        this.slots = [];
        this.cd.markForCheck();
      },
    });
  }

  /** The chosen day is today (the text of a day without more times). */
  get isToday(): boolean {
    return this.day === localDay();
  }

  /**
   * @description Arrows in the times move the choice (a radio group): right / down the next time,
   *   left / up the previous one, Home / End the first / last; the focus follows.
   * @param event The key.
   */
  onSlotKey(event: KeyboardEvent): void {
    const slots = this.slots ?? [];
    if (slots.length === 0) return;
    const current = slots.findIndex(item => item.starts_at === this.slot?.starts_at);
    const moves: Record<string, number> = {
      ArrowRight: current + 1, ArrowDown: current + 1, ArrowLeft: current - 1, ArrowUp: current - 1, Home: 0, End: slots.length - 1,
    };
    if (!(event.key in moves)) return;
    event.preventDefault();
    const next = Math.min(slots.length - 1, Math.max(0, moves[event.key]));
    this.pick(slots[next]);
    const buttons = (event.currentTarget as HTMLElement | null)?.querySelectorAll<HTMLElement>('[role="radio"]');
    buttons?.[next]?.focus();
  }

  /**
   * @description Which time takes the Tab focus: the chosen one, else the first (one stop of the
   *   keyboard for the whole group).
   * @param index Place of the time.
   */
  slotTabIndex(index: number): number {
    const chosen = (this.slots ?? []).findIndex(item => item.starts_at === this.slot?.starts_at);
    return index === (chosen >= 0 ? chosen : 0) ? 0 : -1;
  }

  /**
   * @description Text of the free places of a time: "volno 3", "plno".
   * @param slot A time of the day.
   */
  freeLabel(slot: BookingSlot): string {
    return slot.free ? this.t('slot_free').replace('{count}', String(slot.available)) : this.t('slot_full');
  }

  /**
   * @description Chooses a time.
   * @param slot A time of the day.
   */
  pick(slot: BookingSlot): void {
    this.slot = slot;
    const { slot: _done, ...rest } = this.errors;
    this.errors = rest;
  }

  /**
   * @description Checks the form: a time, a name, an e-mail and the persons.
   * @returns Field → text; empty = all right.
   */
  validate(): Record<string, string> {
    const errors: Record<string, string> = {};
    if (!this.slot) errors['slot'] = this.t('error_slot');
    if (!this.name.trim()) errors['name'] = this.t('field_name_error');
    if (!EMAIL_PATTERN.test(this.email.trim())) errors['email'] = this.t('field_email_error');
    const persons = Number(this.persons);
    if (this.countsPersons && (!Number.isInteger(persons) || persons < 1 || persons > this.maxPersons)) {
      errors['persons'] = this.t('error_persons').replace('{max}', String(this.maxPersons));
    }
    return errors;
  }

  /**
   * @description Creates the reservation. A full time (409 SLOT_TAKEN) asks whether to book it over
   *   the capacity and tries again; a time the event no longer offers reloads the times.
   * @param overCapacity Book even when the time is full (after the question).
   */
  save(overCapacity = false): void {
    if (this.saving) return;
    this.errors = this.validate();
    if (Object.keys(this.errors).length > 0) {
      this.cd.markForCheck();
      return;
    }
    this.saving = true;
    const body: Record<string, unknown> = {
      event_id: this.eventId,
      starts_at: this.slot!.starts_at,
      persons: this.countsPersons ? Number(this.persons) : 1,
      name: this.name.trim(),
      email: this.email.trim(),
      phone: this.phone.trim() || null,
      note: this.note.trim() || null,
      admin_note: this.adminNote.trim() || null,
      send_email: this.sendEmail,
      lang: this.lang,
      over_capacity: overCapacity,
    };
    if (this.duration) body['duration'] = this.duration;
    this.dataHandler.postQuietly('booking/reservations', body).subscribe({
      next: () => {
        this.saving = false;
        this.closed.emit(true);
      },
      error: (error: HttpErrorResponse) => this.onSaveError(error),
    });
  }

  /**
   * @description A refused reservation: full → the question about the capacity; a time no longer
   *   offered → reload of the times; a wrong field → its text; anything else → the error dialog.
   * @param error The error of the request.
   */
  private async onSaveError(error: HttpErrorResponse): Promise<void> {
    this.saving = false;
    const code = error?.error?.error_code;
    if (error?.status === 409 && code === 'SLOT_TAKEN') {
      const available = Number(error.error?.available ?? 0);
      const yes = await this.confirm.open(this.t('over_title'), this.t('over_message').replace('{count}', String(Math.max(0, available))), {
        confirm: this.t('over_confirm'), cancel: this.i18n.getValue('shared.cancel'),
      });
      if (yes) {
        this.save(true);
      } else {
        this.loadSlots();
      }
    } else if (error?.status === 422 && code === 'SLOT_INVALID') {
      this.errors = { slot: this.t('error_slot_invalid') };
      this.loadSlots();
    } else if (error?.status === 422 && error.error?.errors?.email) {
      this.errors = { email: this.t('field_email_error') };
    } else if (error?.status === 422 && error.error?.errors?.phone) {
      this.errors = { phone: this.t('error_phone') };
    } else {
      this.dataHandler.reportError(error);
    }
    this.cd.markForCheck();
  }

  /** Label of the cancel button (shared texts). */
  get i18nCancel(): string {
    return this.i18n.getValue('shared.cancel');
  }

  /** @description Closes the popup without a reservation. */
  close(): void {
    if (!this.saving) this.closed.emit(false);
  }
}
