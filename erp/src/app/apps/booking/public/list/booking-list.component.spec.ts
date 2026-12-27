/**
 * @file booking-list.component.spec.ts
 * @path src/app/apps/booking/public/list/booking-list.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of BookingListComponent: the events of the API in the language of the
 *   page (cards with the paused mark, place, description and the link to the event), the empty
 *   list, an error with "try again", and a new load after a change of the language.
 * @dependencies createPublicPageContext (area booking).
 */

import { TestBed } from '@angular/core/testing';
import { NEVER, of, throwError } from 'rxjs';
import { BookingListComponent } from './booking-list.component';
import { BookingPublicService } from '../booking-public.service';
import { BOOKING_EMBED_PATHS, BOOKING_FROM_LIST_STATE, BOOKING_PATHS } from '../booking-paths';
import { Router } from '@angular/router';
import { PublicPageContext, createPublicPageContext, textOf } from '../../../../../testing/public-test-helpers';
import { BOOKING_PUBLIC_AREA } from '../booking-public.routes';

describe('BookingListComponent', () => {
  const TEXTS = {
    list: { heading: 'Rezervace', lead: 'Vyberte', empty: 'Nic tu není', linked: 'Z odkazu', paused_badge: 'Pozastaveno', select: 'Vybrat termín', view: 'Zobrazit', error: 'Chyba', retry: 'Znovu', loading: 'Načítám' },
  };
  let ctx: PublicPageContext;

  beforeEach(() => {
    ctx = createPublicPageContext({ translations: TEXTS, area: BOOKING_PUBLIC_AREA });
    TestBed.configureTestingModule({ imports: [BookingListComponent], providers: ctx.providers });
  });

  /**
   * @description The events as cards; a paused one marked; the list asked again in the new
   *   language after a switch.
   * @input Two events (one not accepting, one without place / description); language cz → en.
   * @output 2 cards, 1 badge, link /booking/kurz; the paused one a quiet "Zobrazit" (audit A2),
   *   the other "Vybrat termín"; GET with lang cz, then with lang en.
   */
  it('shows the events and reloads them in another language', () => {
    ctx.publicData.get.and.returnValue(of([
      { ref: 'kurz', name: 'Kurz', description: 'Popis kurzu', location: 'Praha', accepting: false },
      { ref: 'konzultace', name: 'Konzultace', description: null, location: null, accepting: true },
    ]));
    const fixture = TestBed.createComponent(BookingListComponent);
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;

    expect(textOf(el, '.bk-title')).toBe('Rezervace');
    expect(el.querySelectorAll('.bl-card').length).toBe(2);
    expect(el.querySelectorAll('.bl-badge').length).toBe(1);
    expect(textOf(el, '.bl-location')).toBe('Praha');
    expect(textOf(el, '.bl-description')).toBe('Popis kurzu');
    expect(el.querySelector('.bl-select')!.getAttribute('href')).toContain('/booking/kurz');
    const buttons = Array.from(el.querySelectorAll('.bl-select'));
    expect(buttons.map(b => b.textContent!.trim())).toEqual(['Zobrazit', 'Vybrat termín']);
    expect(buttons.map(b => b.classList.contains('bk-btn--ghost'))).toEqual([true, false]);
    expect(ctx.publicData.get.calls.mostRecent().args[1]).toEqual({ lang: 'cz' });

    ctx.localization.setLanguage('en');
    fixture.detectChanges();
    expect(ctx.publicData.get.calls.mostRecent().args[1]).toEqual({ lang: 'en' });
  });

  /**
   * @description No event → the empty text; an answer without a body → empty too.
   * @input [] ; null.
   * @output .bl-empty 'Nic tu není' both times.
   */
  it('says when there is nothing to book', () => {
    ctx.publicData.get.and.returnValue(of([]));
    const fixture = TestBed.createComponent(BookingListComponent);
    fixture.detectChanges();
    expect(textOf(fixture.nativeElement, '.bl-empty')).toBe('Nic tu není');

    ctx.publicData.get.and.returnValue(of(null));
    fixture.componentInstance.retry();
    fixture.detectChanges();
    expect(textOf(fixture.nativeElement, '.bl-empty')).toBe('Nic tu není');
  });

  /**
   * @description An error → the error text and "try again", which loads the list again.
   * @input GET fails, then answers one event.
   * @output .bk-alert 'Chyba'; after the button one card, no alert.
   */
  it('offers another try after an error', () => {
    ctx.publicData.get.and.returnValue(throwError(() => ({ status: 500 })));
    const fixture = TestBed.createComponent(BookingListComponent);
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    expect(textOf(el, '.bk-alert')).toBe('Chyba');

    ctx.publicData.get.and.returnValue(of([{ ref: 'kurz', name: 'Kurz', description: null, location: null, accepting: true }]));
    el.querySelector<HTMLButtonElement>('.bl-state button')!.click();
    fixture.detectChanges();
    expect(el.querySelector('.bk-alert')).toBeNull();
    expect(el.querySelectorAll('.bl-card').length).toBe(1);
  });

  /**
   * @description Back on the list: the remembered list at once (no spinner) and refreshed by the
   *   answer; a failed refresh keeps the remembered list without the error.
   * @input First visit answers one event; second visit: the answer never comes; third visit: error.
   * @output Second visit: 1 card, no spinner while waiting; third visit: 1 card, no alert.
   */
  it('shows the remembered list at once on the way back', () => {
    ctx.publicData.get.and.returnValue(of([{ ref: 'kurz', name: 'Kurz', description: null, location: null, accepting: true }]));
    TestBed.createComponent(BookingListComponent).detectChanges();

    ctx.publicData.get.and.returnValue(NEVER);
    const waiting = TestBed.createComponent(BookingListComponent);
    waiting.detectChanges();
    expect(waiting.nativeElement.querySelector('.bk-spinner')).toBeNull();
    expect(waiting.nativeElement.querySelectorAll('.bl-card').length).toBe(1);

    ctx.publicData.get.and.returnValue(throwError(() => ({ status: 500 })));
    const failed = TestBed.createComponent(BookingListComponent);
    failed.detectChanges();
    expect(failed.nativeElement.querySelector('.bk-alert')).toBeNull();
    expect(failed.componentInstance.failed).toBeFalse();
    expect(failed.nativeElement.querySelectorAll('.bl-card').length).toBe(1);
  });

  /**
   * @description The secret link opened in this tab: its event is the first card, marked and
   *   leading back to the link; a public event opened by its link is not repeated; an event no
   *   longer available goes.
   * @input An event of a token (link only) and an empty list; then the same event public with its
   *   slug in the list; then 404 of the token.
   * @output 1 marked card with /booking/link/<token>, no "empty"; still 1 card; the empty text.
   */
  it('shows the event of the secret link opened in this tab', () => {
    const token = '0123456789abcdef0123456789abcdef';
    const event = { ref: token, public_ref: null as string | null, name: 'Tajná', description: null, location: null, accepting: true };
    let list: unknown[] = [];
    let gone = false;
    ctx.publicData.get.and.callFake(((endpoint: string) => endpoint === 'booking/public/events' ? of(list)
      : gone ? throwError(() => ({ status: 404 })) : of(event)) as any);
    TestBed.inject(BookingPublicService).event(token).subscribe();
    const open = () => {
      const fixture = TestBed.createComponent(BookingListComponent);
      fixture.detectChanges();
      return fixture.nativeElement as HTMLElement;
    };

    let el = open();
    expect(el.querySelectorAll('.bl-card').length).toBe(1);
    expect(textOf(el, '.bl-card--linked .bl-linked')).toBe('Z odkazu');
    expect(el.querySelector('.bl-select')!.getAttribute('href')).toContain(`/booking/link/${token}`);
    expect(el.querySelector('.bl-empty')).toBeNull();

    event.public_ref = 'kurz';
    list = [{ ref: 'kurz', name: 'Tajná', description: null, location: null, accepting: true }];
    el = open();
    expect(el.querySelectorAll('.bl-card').length).toBe(1);

    gone = true;
    list = [];
    el = open();
    expect(textOf(el, '.bl-empty')).toBe('Nic tu není');
  });

  /**
   * @description The list for embedding: its links stay inside the frame and say they come from
   *   the list (the event shows its way back there).
   * @input BOOKING_PATHS = BOOKING_EMBED_PATHS; one event; a click on its link.
   * @output href …/booking/embed/kurz; the navigation state bookingFromList true.
   */
  it('keeps the links inside the frame when embedded', () => {
    TestBed.overrideProvider(BOOKING_PATHS, { useValue: BOOKING_EMBED_PATHS });
    ctx.publicData.get.and.returnValue(of([{ ref: 'kurz', name: 'Kurz', description: null, location: null, accepting: true }]));
    const fixture = TestBed.createComponent(BookingListComponent);
    fixture.detectChanges();
    const link = fixture.nativeElement.querySelector('.bl-select') as HTMLAnchorElement;
    expect(link.getAttribute('href')).toContain('/booking/embed/kurz');
    const navigate = spyOn(TestBed.inject(Router), 'navigateByUrl').and.resolveTo(true);
    link.click();
    expect(navigate.calls.mostRecent().args[1]?.state).toEqual({ [BOOKING_FROM_LIST_STATE]: true });
  });
});
