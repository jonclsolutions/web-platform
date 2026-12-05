/**
 * @file booking-maintenance.component.spec.ts
 * @path src/app/apps/booking/public/maintenance/booking-maintenance.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of BookingMaintenanceComponent (the shared maintenance page with the texts
 *   of the reservations): back to the page the visitor came from (only an address of the
 *   reservations) or to the list once the reservations are on; the text of the administration and
 *   the contacts while they are off.
 * @dependencies createPublicPageContext (status of getFresh); an ActivatedRoute stub with `?return=`;
 *   Router spied.
 */

import { TestBed } from '@angular/core/testing';
import { ActivatedRoute, Router, convertToParamMap } from '@angular/router';
import { of } from 'rxjs';
import { BookingMaintenanceComponent } from './booking-maintenance.component';
import { PublicPageContext, createPublicPageContext } from '../../../../../testing/public-test-helpers';

describe('BookingMaintenanceComponent', () => {
  let ctx: PublicPageContext;
  let router: Router;

  /**
   * @description Sets up the page with a query.
   * @param query Query parameters of the address.
   */
  const setup = (query: Record<string, string>) => {
    ctx = createPublicPageContext({
      translations: { booking_maintenance: { heading: 'Údržba rezervací', text: 'Brzy zpět' } },
      settings: { settings: { contact_email: 'info@firma.cz' }, social_links: [] },
    });
    const route = { snapshot: { data: {}, parent: null, paramMap: convertToParamMap({}), queryParamMap: convertToParamMap(query) } };
    TestBed.configureTestingModule({ imports: [BookingMaintenanceComponent], providers: [...ctx.providers, { provide: ActivatedRoute, useValue: route }] });
    router = TestBed.inject(Router);
    spyOn(router, 'navigate').and.resolveTo(true);
  };

  /**
   * @description On again → back to the address of `?return=` (the secret link).
   * @input is_booking_active true; return '/booking/link/<token>'.
   * @output navigate(['/booking/link/<token>']); the module `booking`; status of booking/public/status.
   */
  it('returns to the page of the reservations the visitor came from', () => {
    setup({ return: '/booking/link/abc' });
    ctx.publicData.getFresh.and.returnValue(of({ is_booking_active: true }));
    TestBed.createComponent(BookingMaintenanceComponent).detectChanges();
    expect(ctx.publicData.getFresh).toHaveBeenCalledWith('booking/public/status');
    expect(ctx.localization.setModule).toHaveBeenCalledWith('booking');
    expect(router.navigate).toHaveBeenCalledWith(['/booking/link/abc']);
  });

  /**
   * @description A foreign return address leads to the list; without an answer the page stays.
   * @input return '//evil.com', active; then an empty answer.
   * @output navigate(['/booking']); then nothing.
   */
  it('returns only to an address of the reservations', () => {
    setup({ return: '//evil.com' });
    ctx.publicData.getFresh.and.returnValue(of({ is_booking_active: true }));
    TestBed.createComponent(BookingMaintenanceComponent).detectChanges();
    expect(router.navigate).toHaveBeenCalledWith(['/booking']);

    (router.navigate as jasmine.Spy).calls.reset();
    ctx.publicData.getFresh.and.returnValue(of(null));
    TestBed.createComponent(BookingMaintenanceComponent).detectChanges();
    expect(router.navigate).not.toHaveBeenCalled();
  });

  /**
   * @description Off: the heading of the texts, the text of the administration instead of the
   *   default one, the contacts.
   * @input is_booking_active false with maintenance_message 'Stěhujeme se'.
   * @output No navigation; 'Údržba rezervací', 'Stěhujeme se', 'info@firma.cz'.
   */
  it('shows the maintenance while the reservations are off', () => {
    setup({});
    ctx.publicData.getFresh.and.returnValue(of({ is_booking_active: false, maintenance_message: 'Stěhujeme se' }));
    const fixture = TestBed.createComponent(BookingMaintenanceComponent);
    fixture.detectChanges();
    const text = (fixture.nativeElement as HTMLElement).textContent!;
    expect(router.navigate).not.toHaveBeenCalled();
    expect(text).toContain('Údržba rezervací');
    expect(text).toContain('Stěhujeme se');
    expect(text).toContain('info@firma.cz');

    ctx.publicData.getFresh.and.returnValue(of({ is_booking_active: false }));
    fixture.componentInstance.checkStatusAndRedirect();
    fixture.componentRef.changeDetectorRef.markForCheck();
    fixture.detectChanges();
    expect((fixture.nativeElement as HTMLElement).textContent).toContain('Brzy zpět');
  });
});
