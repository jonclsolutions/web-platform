/**
 * @file booking-dashboard.component.ts
 * @path src/app/apps/booking/admin/dashboard/booking-dashboard.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Dashboard of JS Rezervace (/admin/booking/dashboard, permission
 *   `booking-view-dashboard`) - the shared module dashboard (ModuleDashboardComponent) for the
 *   module booking: in the header the state of the public reservation pages with their
 *   maintenance switch; what needs attention (reservations waiting for their result, the pause of
 *   the reservations, errors of the log); right under it today's reservations (time, visitor,
 *   event and persons, a state other than confirmed - with `booking-reservations-view`, audit
 *   2026-12-04 B7); the nodes of the reservations and of the log with the chart for 1 / 3 / 6
 *   months; the latest actions of the log (only with its permission). A reservation made or
 *   changed anywhere reloads the whole dashboard at once (instant updates, a burst once).
 * @dependencies ModuleDashboardComponent, DashboardListComponent, BOOKING_AUDIT_LOG,
 *   APP_ACTIVITY_FILTERS, DataHandler (getInBackground), PermissionService, AdminLocalizationService,
 *   AdminRealtimeService (booking.reservations.changed).
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, OnInit, ViewChild, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { Subscription, debounceTime } from 'rxjs';

import { DataHandler } from '../../../../core/services/data-handler.service';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { AdminRealtimeService } from '../../../../core/realtime/admin-realtime.service';
import { ModuleDashboardComponent } from '../../../../admin/components/dashboard/module-dashboard.component';
import { DashboardListComponent, DashboardListRow } from '../../../../admin/components/dashboard/dashboard-list.component';
import { APP_ACTIVITY_FILTERS } from '../../../../admin/components/dashboard/dashboard.models';
import { BOOKING_AUDIT_LOG } from '../booking-logs.config';
import { formatWhen } from '../booking.models';

/** @description One reservation of today (API booking/dashboard/today - only the columns shown). */
export interface TodayReservation {
  id: number;
  starts_at: string;
  ends_at: string;
  name: string;
  persons: number;
  status: string;
  event: { id: number; name: string; capacity_unit: string } | null;
}

/** @description Answer of today's reservations. */
interface TodayAnswer {
  items: TodayReservation[];
  total: number;
}

/** Most reservations of today listed on the dashboard (the rest through the link). */
export const TODAY_LIST_LIMIT = 12;
/** A burst of signals reloads the dashboard once (ms). */
export const TODAY_SIGNAL_DEBOUNCE_MS = 1500;
/** Today's reservations that take place, from the earliest - only the columns shown (API BookingDashboardController). */
export const TODAY_URL = 'booking/dashboard/today';
/** Permission of the reservations (today's list). */
const RESERVATIONS_PERMISSION = 'booking-reservations-view';
/** Badge tone of a state of a reservation other than confirmed. */
const STATE_TONES: Record<string, NonNullable<DashboardListRow['badge']>['tone']> = {
  attended: 'good', no_show: 'bad', cancelled_client: 'neutral', cancelled_admin: 'neutral',
};

@Component({
  selector: 'app-booking-dashboard',
  standalone: true,
  imports: [ModuleDashboardComponent, DashboardListComponent],
  templateUrl: './booking-dashboard.component.html',
  styleUrls: ['./booking-dashboard.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class BookingDashboardComponent implements OnInit {
  /** Translation section of the dashboard. */
  readonly section = 'booking-dashboard';
  /** Log of the reservations (endpoint and labels of the activity). */
  readonly log = BOOKING_AUDIT_LOG;
  /**
   * Filters of the activity of an application log (the preset "changes" counts the own event
   * types of the reservations too - API BookingLog::changeEvents()).
   */
  readonly activityFilters = APP_ACTIVITY_FILTERS;

  @ViewChild(ModuleDashboardComponent) dashboard?: ModuleDashboardComponent;

  private readonly dataHandler = inject(DataHandler);
  private readonly permissionService = inject(PermissionService);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly realtime = inject(AdminRealtimeService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);

  /** Today's reservations, at most TODAY_LIST_LIMIT (null = not loaded yet). */
  today: TodayReservation[] | null = null;
  /** Number of all of today's reservations (the link names it when some are not listed). */
  todayTotal = 0;
  /** Rows of today's list (at most TODAY_LIST_LIMIT; null while loading) - built on each load / language. */
  todayRows: DashboardListRow[] | null = null;
  /** The last load of today's reservations failed. */
  todayFailed = false;
  /** The load in flight (a newer one replaces it). */
  private todayRequest: Subscription | null = null;

  constructor() {
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.buildTodayRows();
      this.cd.markForCheck();
    });
  }

  /** @description Loads today's list; a signal of the reservations reloads the whole dashboard. */
  ngOnInit(): void {
    this.loadToday();
    this.realtime.on('booking.reservations.changed').pipe(
      debounceTime(TODAY_SIGNAL_DEBOUNCE_MS),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe(() => this.dashboard?.reload());
  }

  /** @description Text of the dashboard (its own section). */
  t(key: string): string {
    return this.i18n.getValue(`${this.section}.${key}`);
  }

  /** @description The user may see the reservations (the list of today). */
  get canSeeToday(): boolean {
    return this.permissionService.hasPermission(RESERVATIONS_PERMISSION);
  }

  /**
   * @description Loads today's reservations that take place, from the earliest - in the
   *   background like the other parts (no overlay, no error dialog of a failed minute reload); a
   *   newer load replaces the running one, so an older answer never overwrites a newer one.
   */
  loadToday(): void {
    if (!this.canSeeToday) return;
    this.todayRequest?.unsubscribe();
    this.todayRequest = this.dataHandler.getInBackground<TodayAnswer>(TODAY_URL).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: answer => {
        this.today = Array.isArray(answer?.items) ? answer.items : [];
        this.todayTotal = answer?.total ?? this.today.length;
        this.todayFailed = false;
        this.buildTodayRows();
        this.cd.markForCheck();
      },
      error: () => {
        this.todayFailed = true;
        this.cd.markForCheck();
      },
    });
  }

  /** @description Builds the rows of today's list from the loaded reservations (texts of the current language). */
  private buildTodayRows(): void {
    if (this.today === null) {
      this.todayRows = null;
      return;
    }
    this.todayRows = this.today.slice(0, TODAY_LIST_LIMIT).map(item => ({
      id: item.id,
      lead: this.timeOf(item),
      title: item.name,
      text: this.eventText(item),
      badge: item.status !== 'confirmed' ? { label: this.t(`today_status_${item.status}`), tone: STATE_TONES[item.status] ?? 'neutral' } : undefined,
      link: '/admin/booking/reservations',
      query: { preset: 'today', record: item.id },
      tooltip: this.whenOf(item),
    }));
  }

  /**
   * @description The event of a reservation of today, with the persons when the event counts them
   *   ("Sauna · 3 os.").
   * @param reservation The reservation.
   */
  private eventText(reservation: TodayReservation): string {
    const event = reservation.event;
    if (!event) return '';
    return event.capacity_unit === 'persons' ? `${event.name} · ${this.t('today_persons').replace('{count}', String(reservation.persons))}` : event.name;
  }

  /** @description Label of the link to the whole list ("Všech 14 dnešních" when some are not listed). */
  get todayAllLabel(): string {
    return this.todayTotal > (this.today?.length ?? 0) ? this.t('today_more').replace('{count}', String(this.todayTotal)) : this.t('today_all');
  }

  /**
   * @description Time of a reservation of today ("9:00–10:00").
   * @param reservation The reservation.
   */
  timeOf(reservation: TodayReservation): string {
    const time = new Intl.DateTimeFormat(this.i18n.getDateLocale(), { hour: 'numeric', minute: '2-digit' });
    return `${time.format(new Date(reservation.starts_at))}–${time.format(new Date(reservation.ends_at))}`;
  }

  /**
   * @description Full time of a reservation (the tooltip).
   * @param reservation The reservation.
   */
  whenOf(reservation: TodayReservation): string {
    return formatWhen(reservation.starts_at, reservation.ends_at, this.i18n.getDateLocale());
  }
}
