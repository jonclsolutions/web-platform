/**
 * @file booking-public.service.ts
 * @path src/app/apps/booking/public/booking-public.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Requests of the public reservation pages (`booking/public/…`): every text of the
 *   API in the language of the page (`lang`), never with the admin session (the pages need no
 *   sign-in), and an answer 503 (the reservations were switched to maintenance meanwhile) leads to
 *   the maintenance page with the address to come back to. Also the guard of the pages: while the
 *   reservations are in maintenance every page of the layout leads there. The list and the events
 *   are remembered per language in memory of the tab, the free times per event (shown at once on the
 *   way back, always refreshed; forgotten when a reservation is sent). The secret link opened in
 *   the tab is remembered there too: the list then shows its event as well.
 * @dependencies PublicDataService (SKIP_ADMIN_AUTH_CONTEXT, getFresh), LocalizationService
 *   (language of the page), Router.
 */

import { Injectable, inject, signal } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { MonoTypeOperatorFunction, Observable, catchError, map, of, tap } from 'rxjs';
import { PublicDataService } from '../../../shared/services/public-data.service';
import { LocalizationService } from '../../../shared/services/localization.service';
import { SKIP_ADMIN_AUTH_CONTEXT } from '../../../core/interceptors/skip-admin-auth';
import { stripLanguagePrefix } from '../../../shared/utils/language-url';
import {
  BOOKING_LINK_TOKEN, PublicBookingAvailability, PublicBookingCancelInfo, PublicBookingConfirmation, PublicBookingEvent,
  PublicBookingEventSummary, PublicBookingStatus,
} from './booking-public.models';

/** @description Address of the maintenance page of the reservations (outside their layout). */
export const BOOKING_MAINTENANCE_URL = '/booking/maintenance';

/** @description Endpoint of the status of the public pages. */
export const BOOKING_STATUS_ENDPOINT = 'booking/public/status';

/**
 * @description An address of the reservations the maintenance page may return to: a path below
 *   /booking of letters, digits, `-` and `_` (never another site, never the maintenance page).
 * @param path Path without the language ("/booking/link/<token>").
 * @returns Whether it is such an address.
 */
export function isBookingReturnPath(path: unknown): path is string {
  return typeof path === 'string' && /^\/booking(\/[A-Za-z0-9_-]+)*$/.test(path) && !path.startsWith(BOOKING_MAINTENANCE_URL);
}

/**
 * @description A path of the pages for embedding (`/booking/embed…`).
 * @param path Path without the language.
 */
export function isBookingEmbedPath(path: string): boolean {
  return path === '/booking/embed' || path.startsWith('/booking/embed/');
}

@Injectable({ providedIn: 'root' })
export class BookingPublicService {
  private readonly data = inject(PublicDataService);
  private readonly localization = inject(LocalizationService);
  private readonly router = inject(Router);

  /** The reservations answered "in maintenance" (503) on an embedded page (its layout shows the notice). */
  readonly maintenance = signal(false);

  /** @description Translation code of the language of the page. */
  lang(): string {
    return this.localization.getCurrentLanguage();
  }

  /**
   * Last answers of the list and of the events per language - in memory of the tab only (no
   * personal data, gone with a reload): a page shows them at once and the answer refreshes them,
   * so going back to the list or to an event shows no spinner.
   */
  private readonly memory = new Map<string, unknown>();

  /** Secret link opened in this tab (null = none, or the event is no longer available). */
  private linkToken: string | null = null;

  /** @description Events of the public list, their texts in the language of the page (remembered). */
  events(): Observable<PublicBookingEventSummary[]> {
    const key = this.listKey();
    return this.get<PublicBookingEventSummary[]>('booking/public/events', { lang: this.lang() }).pipe(
      tap(events => this.memory.set(key, events)),
    );
  }

  /** @description The remembered list of the events in the language of the page (null before the first answer). */
  cachedEvents(): PublicBookingEventSummary[] | null {
    return (this.memory.get(this.listKey()) as PublicBookingEventSummary[] | undefined) ?? null;
  }

  /**
   * @description One event (slug of a public one, or the secret link token); remembered, an event
   *   that no longer exists (404) is forgotten.
   * @param ref Slug or token.
   */
  event(ref: string): Observable<PublicBookingEvent> {
    const key = this.eventKey(ref);
    return this.get<PublicBookingEvent>(`booking/public/events/${encodeURIComponent(ref)}`, { lang: this.lang() }).pipe(
      tap({
        next: event => {
          this.memory.set(key, event);
          if (BOOKING_LINK_TOKEN.test(ref)) this.linkToken = ref;
        },
        error: (err: any) => {
          if (err?.status !== 404) return;
          this.memory.delete(key);
          if (this.linkToken === ref) this.linkToken = null;
        },
      }),
    );
  }

  /** @description The remembered event of the secret link opened in this tab (null = none). */
  cachedLinkedEvent(): PublicBookingEvent | null {
    return this.linkToken ? this.cachedEvent(this.linkToken) : null;
  }

  /**
   * @description The event of the secret link opened in this tab, asked again (its language, the
   *   pause); an error other than 404 keeps the remembered one.
   */
  linkedEvent(): Observable<PublicBookingEvent | null> {
    if (!this.linkToken) return of(null);
    return this.event(this.linkToken).pipe(catchError(() => of(this.cachedLinkedEvent())));
  }

  /**
   * @description The remembered event in the language of the page (null before its first answer).
   * @param ref Slug or token.
   */
  cachedEvent(ref: string): PublicBookingEvent | null {
    return (this.memory.get(this.eventKey(ref)) as PublicBookingEvent | undefined) ?? null;
  }

  /** @description Memory key of the list in the language of the page. */
  private listKey(): string {
    return `events|${this.lang()}`;
  }

  /**
   * @description Memory key of an event in the language of the page.
   * @param ref Slug or token.
   */
  private eventKey(ref: string): string {
    return `event|${this.lang()}|${ref}`;
  }

  /**
   * @description Free times of the days from–to (remembered - shown at once next time, always
   *   asked again; the server checks every reservation, a time taken meanwhile is refused).
   * @param ref Slug or token.
   * @param from First day "Y-m-d".
   * @param to Last day "Y-m-d".
   * @param duration Chosen length (mode duration).
   * @param persons Number of persons.
   */
  availability(ref: string, from: string, to: string, duration: number | null, persons: number): Observable<PublicBookingAvailability> {
    const params: Record<string, string> = { from, to, persons: String(persons) };
    if (duration) params['duration'] = String(duration);
    const key = this.availabilityKey(ref, from, to, duration, persons);
    return this.get<PublicBookingAvailability>(`booking/public/events/${encodeURIComponent(ref)}/availability`, params).pipe(
      tap(answer => this.memory.set(key, answer)),
    );
  }

  /**
   * @description The remembered free times of the days from–to (null before their first answer).
   * @param ref Slug or token.
   * @param from First day "Y-m-d".
   * @param to Last day "Y-m-d".
   * @param duration Chosen length.
   * @param persons Number of persons.
   */
  cachedAvailability(ref: string, from: string, to: string, duration: number | null, persons: number): PublicBookingAvailability | null {
    return (this.memory.get(this.availabilityKey(ref, from, to, duration, persons)) as PublicBookingAvailability | undefined) ?? null;
  }

  /**
   * @description Forgets the remembered free times of an event (a reservation was sent - a time
   *   just taken must not be shown free even for a moment).
   * @param ref Slug or token.
   */
  forgetAvailability(ref: string): void {
    const prefix = `availability|${ref}|`;
    for (const key of [...this.memory.keys()]) {
      if (key.startsWith(prefix)) this.memory.delete(key);
    }
  }

  /**
   * @description Memory key of free times (the same for every language).
   * @param ref Slug or token.
   * @param from First day.
   * @param to Last day.
   * @param duration Length.
   * @param persons Persons.
   */
  private availabilityKey(ref: string, from: string, to: string, duration: number | null, persons: number): string {
    return `availability|${ref}|${from}|${to}|${duration ?? ''}|${persons}`;
  }

  /**
   * @description A new reservation (the confirmation e-mail and the cancel link in the language of
   *   the page).
   * @param ref Slug or token.
   * @param body Fields of the form with the captcha fields.
   * @returns The confirmation; null after the honeypot (204).
   */
  book(ref: string, body: Record<string, unknown>): Observable<PublicBookingConfirmation | null> {
    // whatever the answer, the remembered times of the event are no longer sure
    this.forgetAvailability(ref);
    return this.data.post<PublicBookingConfirmation | null>(`booking/public/events/${encodeURIComponent(ref)}/reservations`,
      { ...body, lang: this.lang() }, undefined, SKIP_ADMIN_AUTH_CONTEXT).pipe(this.leaveOnMaintenance());
  }

  /**
   * @description The reservation of a cancel link.
   * @param token Cancel token.
   */
  cancelInfo(token: string): Observable<PublicBookingCancelInfo> {
    return this.get<PublicBookingCancelInfo>(`booking/public/cancel/${encodeURIComponent(token)}`, { lang: this.lang() });
  }

  /**
   * @description Cancels the reservation of a cancel link.
   * @param token Cancel token.
   * @returns The reservation after cancelling.
   */
  cancel(token: string): Observable<PublicBookingCancelInfo> {
    return this.data.post<PublicBookingCancelInfo>(`booking/public/cancel/${encodeURIComponent(token)}`, { lang: this.lang() },
      undefined, SKIP_ADMIN_AUTH_CONTEXT).pipe(this.leaveOnMaintenance());
  }

  /**
   * @description GET of the public API without the admin session.
   * @param endpoint Path below the API.
   * @param params Query.
   */
  private get<T>(endpoint: string, params: Record<string, string>): Observable<T> {
    return this.data.get<T>(endpoint, params, undefined, SKIP_ADMIN_AUTH_CONTEXT).pipe(this.leaveOnMaintenance());
  }

  /**
   * @description An answer 503 (maintenance) leads to the maintenance page with the current
   *   address to return to; the error still reaches the page.
   */
  private leaveOnMaintenance<T>(): MonoTypeOperatorFunction<T> {
    return tap<T>({
      error: (err: any) => {
        const path = stripLanguagePrefix(this.router.url).split(/[?#]/)[0];
        if (err?.status === 503 && isBookingEmbedPath(path)) {
          // an embedded page never leaves its frame - its layout shows the notice instead
          this.maintenance.set(true);
          return;
        }
        if (err?.status === 503 && !path.startsWith(BOOKING_MAINTENANCE_URL)) {
          this.router.navigate([BOOKING_MAINTENANCE_URL], isBookingReturnPath(path) ? { queryParams: { return: path } } : {});
        }
      },
    });
  }
}

/**
 * @description Guard of the pages of the reservation layout: while the reservations are in
 *   maintenance → the maintenance page (with the address to return to); an error of the status
 *   lets the page open (the page itself reports a problem of the API).
 * @param _route Route of the page.
 * @param state Address being opened.
 * @returns true or the address of the maintenance page.
 */
export const bookingMaintenanceGuard: CanActivateFn = (_route, state) => {
  const data = inject(PublicDataService);
  const router = inject(Router);
  return data.getFresh<PublicBookingStatus>(BOOKING_STATUS_ENDPOINT).pipe(
    map(status => {
      if (status?.is_booking_active !== false) return true;
      const path = stripLanguagePrefix(state.url).split(/[?#]/)[0];
      return router.createUrlTree([BOOKING_MAINTENANCE_URL], isBookingReturnPath(path) ? { queryParams: { return: path } } : {});
    }),
    catchError(() => of(true)),
  );
};
