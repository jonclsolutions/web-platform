/**
 * @file booking-cancel.component.ts
 * @path src/app/apps/booking/public/cancel/booking-cancel.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Cancel page of a reservation - /<language>/booking/cancel/<token> (the link of the
 *   confirmation e-mail, in the language of the reservation). Shows only the event, the time, the
 *   place and the number of persons (never the name or the e-mail), whether the reservation can
 *   still be cancelled here and until when; cancelling asks once more and confirms by e-mail.
 *   A cancelled, past or closed reservation says so; an unknown link says it does not work.
 *   Switching the language reloads the texts of the event.
 * @dependencies BasePublicComponent (texts `cancel`, `summary`, `errors`), BookingPublicService,
 *   booking-public.models (dates in the language and the zone of the reservations).
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { catchError, combineLatest, distinctUntilChanged, finalize, map, of, switchMap, takeUntil } from 'rxjs';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { BookingPublicService } from '../booking-public.service';
import { PublicBookingCancelInfo, bookingErrorKey, fillText, formatMoment, formatRange, localeOf } from '../booking-public.models';

@Component({
  selector: 'app-booking-cancel',
  standalone: true,
  imports: [RouterLink],
  templateUrl: './booking-cancel.component.html',
  styleUrls: ['../booking-theme.css', './booking-cancel.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class BookingCancelComponent extends BasePublicComponent {
  protected readonly translationKey = 'cancel';
  private readonly booking = inject(BookingPublicService);
  private readonly route = inject(ActivatedRoute);

  /** All texts of the module (sections summary, errors). */
  texts: Record<string, any> = {};
  /** Cancel token of the address. */
  token = '';
  /** The reservation; null while loading or when the link is unknown. */
  info: PublicBookingCancelInfo | null = null;
  /** State of the page. */
  state: 'loading' | 'ready' | 'not_found' | 'error' = 'loading';
  /** The visitor is asked to confirm. */
  confirming = false;
  /** Cancelling is running. */
  cancelling = false;
  /** Cancelled on this page now. */
  cancelledNow = false;
  /** Key (section `errors` / `cancel`) of a refusal of cancelling. */
  errorText = '';

  /** @description Keeps every section of the texts. */
  protected override onTranslationsLoaded(translations: any): void {
    this.texts = translations;
  }

  /** @description Loads the reservation of the link (again after a change of the language). */
  protected override onInit(): void {
    combineLatest([this.route.paramMap, this.localizationService.currentLanguage$.pipe(distinctUntilChanged())]).pipe(
      switchMap(([params]) => {
        const token = params.get('token') ?? '';
        if (token !== this.token) {
          this.token = token;
          this.state = 'loading';
          this.info = null;
          this.cdr.markForCheck();
        }
        return this.booking.cancelInfo(token).pipe(
          map(info => ({ info, status: 200 })),
          catchError(err => of({ info: null, status: Number(err?.status ?? 0) })),
        );
      }),
      takeUntil(this.destroy$),
    ).subscribe(({ info, status }) => {
      if (info) {
        this.info = info;
        this.state = 'ready';
      } else if (status === 404 || !this.info) {
        this.info = null;
        this.state = status === 404 ? 'not_found' : 'error';
      }
      this.cdr.markForCheck();
    });
  }

  /**
   * @description A text of a section of the module with its placeholders.
   * @param section Section.
   * @param key Key.
   * @param params Placeholders.
   */
  tx(section: string, key: string, params: Record<string, string | number> = {}): string {
    return fillText(this.texts?.[section]?.[key], params);
  }

  /** @description Locale of the page. */
  private get locale(): string {
    return localeOf(this.localizationService.getCurrentLanguage());
  }

  /** @description The time of the reservation written out. */
  get when(): string {
    return this.info ? formatRange(this.info.starts_at, this.info.ends_at, this.info.zone, this.locale) : '';
  }

  /** @description Until when it can be cancelled ('' when it cannot). */
  get untilText(): string {
    return this.info?.cancel_until ? fillText(this.t?.until, { deadline: formatMoment(this.info.cancel_until, this.info.zone, this.locale) }) : '';
  }

  /** @description Why it cannot be cancelled here ('' when it can; a cancelled one says it in its heading). */
  get closedText(): string {
    if (!this.info || this.info.can_cancel || this.info.state === 'cancelled') return '';
    return this.t?.[this.info.state === 'past' ? 'past' : 'closed'] ?? '';
  }

  /**
   * @description Heading of the page by the state (audit A3): cancelled (now or before) "Rezervace
   *   je zrušená", otherwise "Zrušení rezervace".
   */
  get heading(): string {
    return (this.cancelledNow || this.info?.state === 'cancelled' ? this.t?.done_heading : this.t?.heading) ?? '';
  }

  /**
   * @description Line under the heading by the state (audit A3): just cancelled - the e-mail was
   *   sent; cancelled before - it is cancelled; can be cancelled - "Tady můžete…"; else none (the
   *   reason is in the card).
   */
  get lead(): string {
    if (this.cancelledNow) return this.t?.done_text ?? '';
    if (this.info?.state === 'cancelled') return this.t?.cancelled ?? '';
    return this.info?.can_cancel ? this.t?.lead ?? '' : '';
  }

  /**
   * @description Shows / hides the question "really cancel?".
   * @param open Show.
   */
  ask(open: boolean): void {
    this.confirming = open;
    this.errorText = '';
  }

  /** @description Cancels the reservation (after the confirmation). */
  cancel(): void {
    if (this.cancelling || !this.info?.can_cancel) return;
    this.cancelling = true;
    this.errorText = '';
    this.booking.cancel(this.token).pipe(
      finalize(() => {
        this.cancelling = false;
        this.confirming = false;
        this.cdr.markForCheck();
      }),
      takeUntil(this.destroy$),
    ).subscribe({
      next: info => {
        this.info = info;
        this.cancelledNow = true;
      },
      error: err => {
        if (err?.status === 404) {
          this.state = 'not_found';
          this.info = null;
        } else if (err?.error?.error_code === 'CANCEL_CLOSED') {
          // cancelled meanwhile (another tab) or the deadline passed: the page shows why
          this.info = { ...this.info!, can_cancel: false };
          this.errorText = this.t?.closed ?? '';
        } else {
          this.errorText = this.tx('errors', bookingErrorKey(err));
        }
      },
    });
  }
}
