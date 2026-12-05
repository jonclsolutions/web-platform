/**
 * @file booking-maintenance.component.ts
 * @path src/app/apps/booking/public/maintenance/booking-maintenance.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Maintenance page of the reservations (/<language>/booking/maintenance) - the shared
 *   page of BaseMaintenanceComponent (one maintenance look with the language switcher) with the
 *   texts `booking_maintenance` of the module `booking`. Once the reservations are on again it
 *   returns to the page the visitor came from (`?return=` - only an address of the reservations,
 *   e.g. the secret link of an event or a cancel link), otherwise to the list.
 * @dependencies BaseMaintenanceComponent, MaintenanceShellComponent, isBookingReturnPath.
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { Observable, map } from 'rxjs';
import { BaseMaintenanceComponent, MaintenanceStatus } from '../../../../public/shared/maintenance/base-maintenance.component';
import { MaintenanceShellComponent } from '../../../../shared/components/maintenance-shell/maintenance-shell.component';
import { BOOKING_STATUS_ENDPOINT, isBookingReturnPath } from '../booking-public.service';
import { PublicBookingStatus } from '../booking-public.models';

@Component({
  selector: 'app-booking-maintenance',
  standalone: true,
  imports: [MaintenanceShellComponent],
  templateUrl: '../../../../public/shared/maintenance/maintenance-page.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class BookingMaintenanceComponent extends BaseMaintenanceComponent {
  protected readonly translationKey = 'booking_maintenance';
  protected override readonly translationModule = 'booking';
  private readonly activatedRoute = inject(ActivatedRoute);

  /** @description Where to go once the reservations are on: the page of `?return=` or the list. */
  protected get activeUrl(): string {
    const back = this.activatedRoute.snapshot.queryParamMap.get('return');
    return isBookingReturnPath(back) ? back : '/booking';
  }

  /** @description Status of the reservations: on, and the text of the administration while off. */
  protected sectionStatus(): Observable<MaintenanceStatus> {
    return this.publicDataService.getFresh<PublicBookingStatus>(BOOKING_STATUS_ENDPOINT)
      .pipe(map(res => ({ active: !!res?.is_booking_active, message: res?.maintenance_message ?? null })));
  }
}
