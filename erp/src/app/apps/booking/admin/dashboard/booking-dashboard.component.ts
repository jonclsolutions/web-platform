/**
 * @file booking-dashboard.component.ts
 * @path src/app/apps/booking/admin/dashboard/booking-dashboard.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Dashboard of JS Rezervace (/admin/booking/dashboard, permission
 *   `booking-view-dashboard`): today's reservations as a list at the top (time, visitor, event,
 *   persons - with `booking-reservations-view`, audit 2026-12-04 B7), tiles of today's and the
 *   upcoming reservations, the events and the log, shortcuts to the pages, the recent activity of
 *   the log, and in the header the state of the public reservation pages with their maintenance
 *   switch. Same look as the other dashboards. A reservation made or changed anywhere reloads the
 *   dashboard at once - the list of today, the tiles and the activity (instant updates, a burst
 *   once; refresh() bypasses the cache of the tiles).
 * @dependencies
 * - BaseDashboardComponent: stat tiles, hero, activity feed, icons, refresh.
 * - DashboardViewComponent: the layout (with AppStatusControlComponent for `appId`).
 * - PermissionService (inherited): only the allowed tiles / shortcuts / activity are requested.
 * - AdminRealtimeService: booking.reservations.changed.
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { debounceTime, takeUntil } from 'rxjs';
import { AdminRealtimeService } from '../../../../core/realtime/admin-realtime.service';
import {
  BaseDashboardComponent, DashboardNavSection, DashboardStatDef
} from '../../../../admin/components/base-dashboard/base-dashboard.component';
import { DashboardViewComponent } from '../../../../admin/components/base-dashboard/dashboard-view.component';
import { BookingReservation, formatWhen } from '../booking.models';

/** Most reservations of today listed on the dashboard (the rest through the link). */
export const TODAY_LIST_LIMIT = 12;
/** A burst of signals reloads the dashboard once (ms). */
export const TODAY_SIGNAL_DEBOUNCE_MS = 1500;

@Component({
  selector: 'app-booking-dashboard',
  standalone: true,
  imports: [DashboardViewComponent, RouterLink],
  templateUrl: './booking-dashboard.component.html',
  styleUrls: ['../../../../admin/shared-styles/dashboard-cards.css', './booking-dashboard.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class BookingDashboardComponent extends BaseDashboardComponent {
  protected override translationSection = 'booking-dashboard';
  /** Instant updates of the session. */
  private readonly realtime = inject(AdminRealtimeService);

  /** The header shows the state of the public reservation pages with their maintenance switch. */
  override readonly appId = 'booking';

  /** Reservations, events and log rows are not parts of one whole - no distribution bar. */
  override readonly showDistribution = false;

  protected readonly logsEndpoint = 'booking/logs';

  /** Permission key of the `booking/logs` endpoint. */
  readonly logsPermission = 'booking-view-logs';

  readonly logsRoute = '/admin/booking/logs';

  /** Tiles of the dashboard - only the ones the user may see are requested. */
  protected readonly statDefs: DashboardStatDef[] = [
    { key: 'today', isAllowed: () => this.can('booking-reservations-view'), labelKey: 'stat_today_label', icon: 'inbox', endpoint: 'booking/reservations?preset=today&per_page=1' },
    { key: 'upcoming', isAllowed: () => this.can('booking-reservations-view'), labelKey: 'stat_upcoming_label', icon: 'users', endpoint: 'booking/reservations?preset=upcoming&per_page=1' },
    { key: 'events', isAllowed: () => this.can('booking-events-manage'), labelKey: 'stat_events_label', icon: 'link', endpoint: 'booking/events?status=active&per_page=1' },
    { key: 'logs', isAllowed: () => this.can(this.logsPermission), labelKey: 'stat_logs_label', icon: 'logs', endpoint: 'booking/logs?per_page=1' },
  ];

  readonly navSections: DashboardNavSection[] = [
    { titleKey: 'nav_reservations_title', icon: 'inbox', route: '/admin/booking/reservations', descriptionKey: 'nav_reservations_desc', isAllowed: () => this.can('booking-reservations-view') },
    { titleKey: 'nav_events_title', icon: 'link', route: '/admin/booking/events', descriptionKey: 'nav_events_desc', isAllowed: () => this.can('booking-events-manage') },
    // the texts of the public pages (and their editor right on the pages) - audit C8
    { titleKey: 'nav_texts_title', icon: 'globe', route: '/admin/booking/texts', descriptionKey: 'nav_texts_desc', isAllowed: () => this.can('booking-settings-view') },
    { titleKey: 'nav_settings_title', icon: 'settings', route: '/admin/booking/settings', descriptionKey: 'nav_settings_desc', isAllowed: () => this.can('booking-settings-view') },
    { titleKey: 'nav_logs_title', icon: 'logs', route: '/admin/booking/logs', descriptionKey: 'nav_logs_desc', isAllowed: () => this.can(this.logsPermission) },
  ];

  /** @description event_type -> translation key for `eventTypeLabel()` (`ev_label_*` shared `dashboard` texts, `ev_*` own). */
  protected readonly eventTypeLabelKeys: Record<string, string> = {
    event_created: 'ev_label_create',
    reservation_created: 'ev_label_create',
    event_updated: 'ev_label_update',
    reservation_updated: 'ev_label_update',
    event_deleted: 'ev_label_hard_delete',
    event_link_regenerated: 'ev_link_regenerated',
    reservation_cancelled: 'ev_reservation_cancelled',
    reservations_bulk_cancelled: 'ev_reservations_bulk_cancelled',
    reservations_paused: 'ev_reservations_paused',
    reservations_resumed: 'ev_reservations_resumed',
    maintenance_status_changed: 'ev_maintenance_status_changed',
    export_csv: 'ev_label_export',
    export_xlsx: 'ev_label_export',
    export_json: 'ev_label_export',
    export_txt: 'ev_label_export',
    error: 'ev_label_error',
  };

  /** @description event_type -> CSS badge class. */
  protected readonly eventTypeClassMap: Record<string, string> = {
    event_created: 'ev-create', reservation_created: 'ev-create', event_updated: 'ev-update', reservation_updated: 'ev-update',
    event_deleted: 'ev-delete', reservation_cancelled: 'ev-delete', reservations_bulk_cancelled: 'ev-delete',
    export_csv: 'ev-export', export_xlsx: 'ev-export', export_json: 'ev-export', export_txt: 'ev-export', error: 'ev-error',
  };

  /** Today's reservations (null = not loaded / not allowed). */
  today: BookingReservation[] | null = null;

  /** The user may see the reservations (the list of today). */
  get canSeeToday(): boolean {
    return this.can('booking-reservations-view');
  }

  /** The listed reservations of today (at most TODAY_LIST_LIMIT). */
  get todayShown(): BookingReservation[] {
    return (this.today ?? []).slice(0, TODAY_LIST_LIMIT);
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.loadToday();
    this.realtime.on('booking.reservations.changed').pipe(
      debounceTime(TODAY_SIGNAL_DEBOUNCE_MS),
      takeUntil(this.destroy$),
    ).subscribe(() => this.refresh());
  }

  /** @description The refresh of the dashboard reloads the list of today too. */
  protected override refreshExtras(): void {
    this.loadToday();
  }

  /** @description Loads today's reservations that are not cancelled, from the earliest. */
  loadToday(): void {
    if (!this.canSeeToday) return;
    this.dataHandler.getCollection<BookingReservation>('booking/reservations', {
      preset: 'today', sort_by: 'starts_at', sort_direction: 'asc', no_pagination: 1,
    }).subscribe({
      next: rows => {
        this.today = rows ?? [];
        this.cd.markForCheck();
      },
      error: () => {
        this.today = [];
        this.cd.markForCheck();
      },
    });
  }

  /**
   * @description Time of a reservation of today ("9:00–10:00").
   * @param reservation The reservation.
   */
  timeOf(reservation: BookingReservation): string {
    const time = new Intl.DateTimeFormat(this.i18n.getDateLocale(), { hour: 'numeric', minute: '2-digit' });
    return `${time.format(new Date(reservation.starts_at))}–${time.format(new Date(reservation.ends_at))}`;
  }

  /**
   * @description Full time of a reservation (the tooltip).
   * @param reservation The reservation.
   */
  whenOf(reservation: BookingReservation): string {
    return formatWhen(reservation.starts_at, reservation.ends_at, this.i18n.getDateLocale());
  }

  /**
   * @description Synchronous permission check of the tile / shortcut guards.
   * @param permission Permission key.
   */
  private can(permission: string): boolean {
    return this.permissionService.hasPermission(permission);
  }
}
