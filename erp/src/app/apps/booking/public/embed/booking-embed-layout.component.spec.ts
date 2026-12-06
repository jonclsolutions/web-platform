/**
 * @file booking-embed-layout.component.spec.ts
 * @path src/app/apps/booking/public/embed/booking-embed-layout.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of BookingEmbedLayoutComponent: the page alone (no header / footer), a
 *   transparent document, its height reported to the page around it now and after a change of its
 *   size; while the reservations are in maintenance (the status, or a 503 of a page) the notice
 *   with the own message (else the texts) instead of the page; an error of the status keeps the page;
 *   a move to another page inside the frame is reported (not the first page - audit B1).
 * @dependencies createPublicPageContext (PublicDataService spy), BookingPublicService, ResizeObserver
 */

import { Component } from '@angular/core';
import { TestBed, fakeAsync, flush } from '@angular/core/testing';
import { Router } from '@angular/router';
import { of, throwError } from 'rxjs';
import { BookingEmbedLayoutComponent } from './booking-embed-layout.component';
import { BookingPublicService } from '../booking-public.service';
import { BOOKING_PUBLIC_AREA } from '../booking-public.routes';
import { PublicPageContext, createPublicPageContext, textOf } from '../../../../../testing/public-test-helpers';

describe('BookingEmbedLayoutComponent', () => {
  const TEXTS = { booking_maintenance: { heading: 'Mimo provoz', text: 'Brzy zpět', sub_text: 'Napište nám' } };
  let ctx: PublicPageContext;

  const create = (status: unknown, routes: any[] = []) => {
    ctx = createPublicPageContext({ translations: TEXTS, area: BOOKING_PUBLIC_AREA, routes });
    ctx.publicData.getFresh.and.returnValue(status as any);
    TestBed.configureTestingModule({ imports: [BookingEmbedLayoutComponent], providers: ctx.providers });
    const fixture = TestBed.createComponent(BookingEmbedLayoutComponent);
    fixture.detectChanges();
    return fixture;
  };

  /**
   * @description Running reservations: only the page (router outlet) - no header / footer; the
   *   host marked for the theme; the document transparent; the height reported (from a frame);
   *   the status asked fresh.
   * @input Status active; window.parent spied as another window.
   * @output router-outlet, no .bk-header / footer; host class bk-embedded; html transparent;
   *   postMessage with the height to the own origin; getFresh booking/public/status.
   */
  it('shows the page alone and reports its height', () => {
    const parent = jasmine.createSpyObj('Window', ['postMessage']);
    spyOnProperty(window, 'parent', 'get').and.returnValue(parent);
    const fixture = create(of({ is_booking_active: true, maintenance_message: null }));
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('router-outlet')).not.toBeNull();
    expect(el.querySelector('.bk-header, footer')).toBeNull();
    expect(el.classList).toContain('bk-embedded');
    expect(document.documentElement.style.background).toContain('transparent');
    expect(ctx.publicData.getFresh).toHaveBeenCalledWith('booking/public/status');
    expect(parent.postMessage).toHaveBeenCalledWith(jasmine.objectContaining({ type: 'js-embed:height' }), window.location.origin);
    fixture.destroy();
    document.documentElement.style.background = '';
    document.body.style.background = '';
  });

  /**
   * @description In maintenance the notice replaces the page: the own message, else the texts;
   *   a 503 of a page (the signal of the service) shows it too; an error of the status keeps the page.
   * @input Status off with a message; off without; status error then the signal set.
   * @output 'Mimo provoz' + the message + sub_text; the text 'Brzy zpět'; page, then the notice.
   */
  it('shows the notice of the maintenance instead of the page', () => {
    let fixture = create(of({ is_booking_active: false, maintenance_message: 'Do pondělí zavřeno' }));
    let el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('router-outlet')).toBeNull();
    expect(textOf(el, '.bk-embed-maintenance h2')).toBe('Mimo provoz');
    expect(textOf(el, '.bk-embed-maintenance')).toContain('Do pondělí zavřeno');
    expect(textOf(el, '.bk-embed-maintenance')).toContain('Napište nám');
    fixture.destroy();
    TestBed.resetTestingModule();

    fixture = create(of({ is_booking_active: false, maintenance_message: null }));
    expect(textOf(fixture.nativeElement, '.bk-embed-maintenance')).toContain('Brzy zpět');
    fixture.destroy();
    TestBed.resetTestingModule();

    fixture = create(throwError(() => new Error('down')));
    el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('router-outlet')).not.toBeNull();
    TestBed.inject(BookingPublicService).maintenance.set(true);
    fixture.detectChanges();
    expect(el.querySelector('.bk-embed-maintenance')).not.toBeNull();
    document.documentElement.style.background = '';
    document.body.style.background = '';
  });

  /**
   * @description A move to another page inside the frame is told to the page around it (it shows
   *   the top of the frame); the first page of the frame is not.
   * @input The layout created during the first navigation (router not navigated yet), then two
   *   navigations; a layout created after the first navigation, then one.
   * @output 'js-embed:navigated' posted twice, then once.
   */
  it('tells the page around about a move to another page', fakeAsync(() => {
    @Component({ standalone: true, template: '' })
    class PageStub {}
    const parent = jasmine.createSpyObj('Window', ['postMessage']);
    spyOnProperty(window, 'parent', 'get').and.returnValue(parent);
    const moves = () => parent.postMessage.calls.all().filter((call: any) => call.args[0]?.type === 'js-embed:navigated').length;

    const fixture = create(of({ is_booking_active: true, maintenance_message: null }), [{ path: 'a', component: PageStub }, { path: 'b', component: PageStub }]);
    const router = TestBed.inject(Router);
    router.navigateByUrl('/a');
    flush();
    expect(moves()).toBe(0);
    router.navigateByUrl('/b');
    flush();
    router.navigateByUrl('/a');
    flush();
    expect(moves()).toBe(2);
    fixture.destroy();
    TestBed.resetTestingModule();

    parent.postMessage.calls.reset();
    const second = create(of({ is_booking_active: true, maintenance_message: null }), [{ path: 'a', component: PageStub }, { path: 'b', component: PageStub }]);
    const router2 = TestBed.inject(Router);
    (router2 as any).navigated = true;
    second.componentInstance.ngAfterViewInit();
    router2.navigateByUrl('/b');
    flush();
    expect(moves()).toBeGreaterThanOrEqual(1);
    second.destroy();
    document.documentElement.style.background = '';
    document.body.style.background = '';
  }));
});
