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
 * @dependencies BasePublicComponent (texts `list`), BookingPublicService, BOOKING_PATHS.
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Subject, distinctUntilChanged, merge, switchMap, takeUntil, map, catchError, of } from 'rxjs';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { BookingPublicService } from '../booking-public.service';
import { PublicBookingEventSummary } from '../booking-public.models';
import { BOOKING_FROM_LIST_STATE, BOOKING_PATHS } from '../booking-paths';

@Component({
  selector: 'app-booking-list',
  standalone: true,
  imports: [RouterLink],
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
        if (remembered) this.events = remembered;
        this.cdr.markForCheck();
        return this.booking.events().pipe(
          map(events => events ?? []),
          catchError(() => {
            // an error with a remembered list keeps the list
            this.failed = remembered === null;
            return of(remembered);
          }),
        );
      }),
      takeUntil(this.destroy$),
    ).subscribe(events => {
      this.events = events;
      this.cdr.markForCheck();
    });
  }

  /** @description Loads the list again after an error. */
  retry(): void {
    this.events = null;
    this.retry$.next();
  }
}
