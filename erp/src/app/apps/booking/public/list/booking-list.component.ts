/**
 * @file booking-list.component.ts
 * @path src/app/apps/booking/public/list/booking-list.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description List of the public reservation events (/<language>/booking): name, place and
 *   description in the language of the page, a mark of an event that does not take reservations
 *   now, the link to its page. Loaded again when the visitor switches the language; the list
 *   remembered from the last visit in the tab is shown at once (no spinner on the way back). Also
 *   the list for embedding (/booking/embed): its links stay inside the frame (BOOKING_PATHS).
 *   An event with the secret link only is here for no one but the visitor who opened the link in
 *   this tab: its card comes first, marked, and leads back to the link (a public event opened by
 *   its link is not repeated below).
 * @dependencies BasePublicComponent (texts `list`), BookingPublicService, BOOKING_PATHS.
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { RouterLink } from '@angular/router';
import { Subject, distinctUntilChanged, forkJoin, merge, switchMap, takeUntil, map, catchError, of } from 'rxjs';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { BookingPublicService } from '../booking-public.service';
import { PublicBookingEvent, PublicBookingEventSummary } from '../booking-public.models';
import { BOOKING_FROM_LIST_STATE, BOOKING_PATHS } from '../booking-paths';

@Component({
  selector: 'app-booking-list',
  standalone: true,
  imports: [NgTemplateOutlet, RouterLink],
  templateUrl: './booking-list.component.html',
  styleUrls: ['../booking-theme.css', './booking-list.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class BookingListComponent extends BasePublicComponent {
  protected readonly translationKey = 'list';
  private readonly booking = inject(BookingPublicService);
  private readonly retry$ = new Subject<void>();
  /** Links of the standalone pages or of the pages for embedding (the events stay inside the frame). */
  readonly paths = inject(BOOKING_PATHS);
  /** Navigation state of a link to an event: it was opened from the list (its way back is shown). */
  readonly fromListState = { [BOOKING_FROM_LIST_STATE]: true };

  /** Events of the list; null while loading. */
  events: PublicBookingEventSummary[] | null = null;
  /** Event of the secret link opened in this tab. */
  linked: PublicBookingEvent | null = null;
  /** The list could not be loaded. */
  failed = false;

  /**
   * @description Loads the list now, on a change of the language and on "try again"; the list
   *   remembered by the service is shown at once and refreshed by the answer (an error then keeps it).
   */
  protected override onInit(): void {
    merge(this.localizationService.currentLanguage$.pipe(distinctUntilChanged()), this.retry$).pipe(
      switchMap(() => {
        this.failed = false;
        // the remembered list at once (no spinner on the way back), the answer refreshes it
        const remembered = this.booking.cachedEvents();
        if (remembered) this.show(remembered, this.booking.cachedLinkedEvent());
        this.cdr.markForCheck();
        const events$ = this.booking.events().pipe(
          map(events => events ?? []),
          catchError(() => {
            // an error with a remembered list keeps the list
            this.failed = remembered === null;
            return of(remembered);
          }),
        );
        return forkJoin({ events: events$, linked: this.booking.linkedEvent() });
      }),
      takeUntil(this.destroy$),
    ).subscribe(({ events, linked }) => {
      this.show(events, linked);
      this.cdr.markForCheck();
    });
  }

  /**
   * @description Sets the cards: the event of the opened secret link, the public events without it.
   * @param events Public events (null = not loaded).
   * @param linked Event of the secret link.
   */
  private show(events: PublicBookingEventSummary[] | null, linked: PublicBookingEvent | null): void {
    this.linked = linked;
    this.events = events?.filter(event => event.ref !== linked?.public_ref) ?? null;
  }

  /** @description Loads the list again after an error. */
  retry(): void {
    this.events = null;
    this.retry$.next();
  }
}
