/**
 * @file booking-embed-layout.component.ts
 * @path src/app/apps/booking/public/embed/booking-embed-layout.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Layout of the reservation pages for embedding into a page of the site (`/<language>/
 *   booking/embed…` - EmbedRegistry, e.g. at the end of a page of the website): no header, footer
 *   or offer of a language - only the page, on a transparent background (the page around it shows
 *   through); its height is reported to the page around it on every change (embed-height.ts).
 *   While the reservations are in maintenance it shows a short notice in place of the page (an
 *   embedded page never leaves its frame for the full maintenance page). A move to another page
 *   inside the frame (list → event → back) is reported too - the frame shows its top (audit B1).
 * @note Not indexed (route data + robots.txt); the privacy policy opens on a new tab as everywhere.
 * @dependencies BasePublicComponent (texts `booking_maintenance` of the module booking),
 *   BookingPublicService (status, maintenance answered by the API), embed-height.ts, booking-theme.css
 */

import { AfterViewInit, ChangeDetectionStrategy, Component, DestroyRef, ElementRef, ViewChild, inject } from '@angular/core';
import { NavigationEnd, Router, RouterOutlet } from '@angular/router';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { filter, skip } from 'rxjs';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { prepareEmbeddedDocument, reportEmbedHeight, reportEmbedNavigation } from '../../../../shared/utils/embed-height';
import { BookingPublicService } from '../booking-public.service';
import { PublicBookingStatus } from '../booking-public.models';

@Component({
  selector: 'app-booking-embed-layout',
  standalone: true,
  imports: [RouterOutlet],
  templateUrl: './booking-embed-layout.component.html',
  styleUrls: ['../booking-theme.css', './booking-embed-layout.component.css'],
  host: { class: 'bk-embedded' },
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class BookingEmbedLayoutComponent extends BasePublicComponent implements AfterViewInit {
  protected readonly translationKey = 'booking_maintenance';
  readonly booking = inject(BookingPublicService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly router = inject(Router);

  /** The content whose height is reported. */
  @ViewChild('content', { static: true }) content!: ElementRef<HTMLElement>;

  /** The message of the maintenance set in the admin (null = the texts only). */
  maintenanceMessage: string | null = null;

  /** @description The document of an embedded page and the status of the reservations (maintenance notice). */
  protected override onInit(): void {
    prepareEmbeddedDocument(document);
    this.booking.maintenance.set(false);
    this.publicDataService.getFresh<PublicBookingStatus>('booking/public/status').subscribe({
      next: status => {
        this.booking.maintenance.set(status?.is_booking_active === false);
        this.maintenanceMessage = status?.maintenance_message ?? null;
        this.cdr.markForCheck();
      },
      error: () => undefined,
    });
  }

  /**
   * @description Reports the height now and after every change of the size of the content, and
   *   every move to another page inside the frame (not the first page).
   */
  ngAfterViewInit(): void {
    this.router.events.pipe(
      filter(event => event instanceof NavigationEnd),
      // the first page of the frame is where the page around put it
      skip(this.router.navigated ? 0 : 1),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe(() => reportEmbedNavigation(window));
    const element = this.content.nativeElement;
    const report = () => reportEmbedHeight(window, Math.ceil(element.getBoundingClientRect().height));
    report();
    if (typeof ResizeObserver === 'function') {
      const observer = new ResizeObserver(report);
      observer.observe(element);
      this.destroyRef.onDestroy(() => observer.disconnect());
    }
  }
}
