/**
 * @file page-embeds.component.spec.ts
 * @path src/app/public/page-embeds/page-embeds.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of PublicEmbedsService and PageEmbedsComponent: the parts of a host are
 *   asked once and a failure means none; a page shows its parts in frames with the address in the
 *   language of the page and the title in that language (the Czech one, else the key); another
 *   page / no page shows nothing; a change of the language changes the addresses.
 * @dependencies HttpTestingController; LocalizationService stub (createPublicPageContext)
 */

import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { PageEmbedsComponent } from './page-embeds.component';
import { PageEmbed, PublicEmbedsService } from './public-embeds.service';
import { of } from 'rxjs';
import { createPublicPageContext } from '../../../testing/public-test-helpers';
import { environment } from '../../../environments/environment';

const API = environment.base_api_url;

const EMBEDS: PageEmbed[] = [
  { page: 'home', key: 'booking.event.1', path: '/booking/embed/kurz', label_i18n: { cz: 'Rezervace – Kurz', en: 'Booking – Course' } },
  { page: 'home', key: 'booking.list', path: '/booking/embed', label_i18n: { de: 'Buchungen' } },
  { page: 'contact', key: 'booking.event.2', path: '/booking/embed/porada', label_i18n: { cz: 'Rezervace – Porada' } },
];

describe('PublicEmbedsService', () => {
  /**
   * @description Asked once per host; an error = no parts; another host is its own request.
   * @input embeds('web') twice; flush; embeds('shop') answering 500.
   * @output One GET public/embeds/web with the parts; shop [].
   */
  it('asks once and survives an error', () => {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
    const http = TestBed.inject(HttpTestingController);
    const service = TestBed.inject(PublicEmbedsService);
    const got: PageEmbed[][] = [];
    service.embeds('web').subscribe(list => got.push(list));
    service.embeds('web').subscribe(list => got.push(list));
    http.expectOne(`${API}/public/embeds/web`).flush({ data: EMBEDS });
    service.embeds('shop').subscribe(list => got.push(list));
    http.expectOne(`${API}/public/embeds/shop`).flush({}, { status: 500, statusText: 'Error' });
    expect(got).toEqual([EMBEDS, EMBEDS, []]);
    http.verify();
  });

  /**
   * @description An answer without a list is no parts.
   * @input { data: null }.
   * @output [].
   */
  it('reads an answer without a list as none', () => {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
    const http = TestBed.inject(HttpTestingController);
    let got: PageEmbed[] | null = null;
    TestBed.inject(PublicEmbedsService).embeds('web').subscribe(list => (got = list));
    http.expectOne(`${API}/public/embeds/web`).flush({ data: null });
    expect(got as unknown).toEqual([]);
  });
});

describe('PageEmbedsComponent', () => {
  /**
   * @description The parts of the page in order with the language of the page; a title in that
   *   language, else Czech, else the key; another page none; no page none; a change of the
   *   language changes the address and the title.
   * @input home in cz; contact; null; home after en.
   * @output home: 2 frames /cs/booking/embed/kurz 'Rezervace – Kurz', /cs/booking/embed 'booking.list';
   *   contact 1; null 0; en: /en/booking/embed/kurz 'Booking – Course'.
   */
  it('shows the parts of a page in its language', () => {
    const ctx = createPublicPageContext();
    const embeds = jasmine.createSpy('embeds').and.returnValue(of(EMBEDS));
    TestBed.configureTestingModule({
      imports: [PageEmbedsComponent],
      providers: [...ctx.providers, { provide: PublicEmbedsService, useValue: { embeds } }],
    });
    const fixture = TestBed.createComponent(PageEmbedsComponent);
    fixture.componentRef.setInput('module', 'web');
    fixture.componentRef.setInput('page', 'home');
    fixture.detectChanges();
    const frames = () => Array.from(fixture.nativeElement.querySelectorAll('iframe')) as HTMLIFrameElement[];
    expect(embeds).toHaveBeenCalledWith('web');
    expect(frames().map(f => [f.getAttribute('src'), f.title])).toEqual([
      ['/cs/booking/embed/kurz', 'Rezervace – Kurz'],
      ['/cs/booking/embed', 'booking.list'],
    ]);

    fixture.componentRef.setInput('page', 'contact');
    fixture.detectChanges();
    expect(frames().length).toBe(1);
    fixture.componentRef.setInput('page', null);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.pe-embeds')).toBeNull();

    fixture.componentRef.setInput('page', 'home');
    ctx.localization.setLanguage('en');
    fixture.detectChanges();
    expect([frames()[0].getAttribute('src'), frames()[0].title]).toEqual(['/en/booking/embed/kurz', 'Booking – Course']);
  });
});
