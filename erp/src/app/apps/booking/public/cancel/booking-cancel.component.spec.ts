/**
 * @file booking-cancel.component.spec.ts
 * @path src/app/apps/booking/public/cancel/booking-cancel.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of BookingCancelComponent (the cancel link of a reservation): the summary
 *   of the reservation in the language and the zone, until when it can be cancelled, cancelling
 *   with a confirmation, a reservation cancelled / past / closed, a closed answer meanwhile, an
 *   unknown link, an error, and a new load after a change of the language.
 * @dependencies createPublicPageContext; an ActivatedRoute stub with the token.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap } from '@angular/router';
import { BehaviorSubject, of, throwError } from 'rxjs';
import { BookingCancelComponent } from './booking-cancel.component';
import { PublicPageContext, createPublicPageContext, textOf } from '../../../../../testing/public-test-helpers';
import { PUBLIC_AREA_DATA } from '../../../../public/public-area';
import { BOOKING_PUBLIC_AREA } from '../booking-public.routes';
import { PublicBookingCancelInfo } from '../booking-public.models';

describe('BookingCancelComponent', () => {
  const TEXTS = {
    list: { loading: 'Načítám' },
    cancel: {
      heading: 'Zrušení', lead: 'Tady zrušíte', until: 'Do {deadline}', button: 'Zrušit rezervaci', confirm: 'Opravdu?', confirm_yes: 'Ano',
      confirm_no: 'Ne', cancelling: 'Ruším', done_heading: 'Zrušeno', done_text: 'Poslali jsme e-mail', cancelled: 'Už zrušená',
      past: 'Už proběhla', closed: 'Nejde', not_found_heading: 'Odkaz nefunguje', not_found_text: 'Neznámý odkaz', back: 'Na rezervace',
    },
    summary: { event_label: 'Rezervace', when_label: 'Termín', location_label: 'Místo', persons_label: 'Osob' },
    errors: { generic: 'Chyba', network: 'Bez spojení' },
  };
  const INFO: PublicBookingCancelInfo = {
    event: 'Kurz', location: 'Praha', starts_at: '2026-12-07T08:00:00Z', ends_at: '2026-12-07T09:00:00Z', persons: 2, state: 'confirmed',
    can_cancel: true, cancel_until: '2026-12-06T08:00:00Z', zone: 'Europe/Prague',
  };

  let ctx: PublicPageContext;
  let params$: BehaviorSubject<any>;
  let fixture: ComponentFixture<BookingCancelComponent>;
  let component: BookingCancelComponent;
  const el = () => fixture.nativeElement as HTMLElement;

  beforeEach(() => {
    ctx = createPublicPageContext({ translations: TEXTS });
    params$ = new BehaviorSubject(convertToParamMap({ token: 'tok' }));
    const route = {
      snapshot: { data: { [PUBLIC_AREA_DATA]: BOOKING_PUBLIC_AREA }, parent: null, paramMap: convertToParamMap({}), queryParamMap: convertToParamMap({}) },
      paramMap: params$,
    };
    TestBed.configureTestingModule({ imports: [BookingCancelComponent], providers: [...ctx.providers, { provide: ActivatedRoute, useValue: route }] });
  });

  /** @description Creates the page. */
  const create = () => {
    fixture = TestBed.createComponent(BookingCancelComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  };

  /**
   * @description A reservation that can be cancelled: its summary, the deadline, the question
   *   (No closes it), Yes cancels it - the done texts, no button any more.
   * @input GET → INFO; click Zrušit, Ne, Zrušit, Ano → POST answers state cancelled.
   * @output 'Kurz', 'pondělí 7. prosince 2026, 09:00–10:00', 'Praha', persons 2, 'Do 6. prosince
   *   2026 …'; POST cancel/tok {lang cz}; 'Zrušeno' + 'Poslali jsme e-mail'.
   */
  it('cancels a reservation after the confirmation', () => {
    ctx.publicData.get.and.returnValue(of(INFO));
    create();
    expect(ctx.publicData.get.calls.mostRecent().args.slice(0, 2)).toEqual(['booking/public/cancel/tok', { lang: 'cz' }]);
    expect(textOf(el(), 'h1')).toBe('Zrušení');
    const summary = textOf(el(), '.bk-summary');
    for (const text of ['Kurz', 'pondělí 7. prosince 2026, 09:00–10:00', 'Praha', 'Osob2']) {
      expect(summary).toContain(text);
    }
    expect(textOf(el(), '.bc-until')).toContain('Do 6. prosince 2026');

    el().querySelector<HTMLButtonElement>('.bc-start')!.click();
    fixture.detectChanges();
    expect(textOf(el(), '.bc-confirm p')).toBe('Opravdu?');
    el().querySelector<HTMLButtonElement>('.bc-no')!.click();
    fixture.detectChanges();
    expect(el().querySelector('.bc-confirm')).toBeNull();

    ctx.publicData.post.and.returnValue(of({ ...INFO, state: 'cancelled', can_cancel: false }));
    el().querySelector<HTMLButtonElement>('.bc-start')!.click();
    fixture.detectChanges();
    el().querySelector<HTMLButtonElement>('.bc-yes')!.click();
    fixture.detectChanges();
    expect(ctx.publicData.post.calls.mostRecent().args.slice(0, 2)).toEqual(['booking/public/cancel/tok', { lang: 'cz' }]);
    expect(textOf(el(), 'h1')).toBe('Zrušeno');
    expect(textOf(el(), '.bk-lead')).toBe('Poslali jsme e-mail');
    expect(el().querySelector('.bc-start')).toBeNull();
    expect(el().querySelector('.bc-closed')).toBeNull();
    expect(component.confirming).toBeFalse();
    component.cancel();
    expect(ctx.publicData.post).toHaveBeenCalledTimes(1);
  });

  /**
   * @description Reservations that cannot be cancelled here say why; a cancelled one in its
   *   heading and line (never "Tady můžete…" - audit A3); one person and no place are left out;
   *   without a deadline no deadline line.
   * @input state cancelled; past; confirmed without can_cancel (with / without the text);
   *   can_cancel without cancel_until; no reservation.
   * @output heading 'Zrušeno' + line 'Už zrušená', no warning; 'Už proběhla' with the heading of
   *   the page and no line; 'Nejde' / ''; no deadline line; empty texts.
   */
  it('says why a reservation cannot be cancelled', () => {
    ctx.publicData.get.and.returnValue(of({ ...INFO, state: 'cancelled', can_cancel: false, persons: 1, location: null }));
    create();
    expect(textOf(el(), 'h1')).toBe('Zrušeno');
    expect(textOf(el(), '.bk-lead')).toBe('Už zrušená');
    expect(el().querySelector('.bc-closed')).toBeNull();
    expect(textOf(el(), '.bk-summary')).not.toContain('Osob');
    expect(textOf(el(), '.bk-summary')).not.toContain('Místo');

    component.info = { ...INFO, state: 'past', can_cancel: false };
    expect(component.closedText).toBe('Už proběhla');
    expect([component.heading, component.lead]).toEqual([TEXTS.cancel.heading, '']);
    component.info = { ...INFO, can_cancel: false };
    expect(component.closedText).toBe('Nejde');
    component.t = { ...TEXTS.cancel, closed: undefined };
    expect(component.closedText).toBe('');
    component.t = TEXTS.cancel;
    component.info = { ...INFO, cancel_until: null };
    expect(component.closedText).toBe('');
    expect(component.untilText).toBe('');
    component.info = null;
    expect(component.closedText).toBe('');
    expect(component.lead).toBe('');
    component.t = null as any;
    expect([component.heading, component.lead]).toEqual(['', '']);
    component.info = { ...INFO, state: 'cancelled', can_cancel: false };
    expect([component.heading, component.lead]).toEqual(['', '']);
    component.cancelledNow = true;
    expect(component.lead).toBe('');
    component.cancelledNow = false;
    component.info = INFO;
    expect(component.lead).toBe('');
    component.t = TEXTS.cancel;
    component.info = null;
    expect(component.when).toBe('');
    component.cancel();
    expect(ctx.publicData.post).not.toHaveBeenCalled();
  });

  /**
   * @description Refusals of cancelling: closed meanwhile (the page shows why), an unknown link,
   *   another error (its text); a second click while cancelling does nothing.
   * @input POST 409 CANCEL_CLOSED; 0 (network); CANCEL_CLOSED without the text; 404.
   * @output 'Nejde' and no button; 'Bez spojení'; no notice; the unknown link page.
   */
  it('handles a refused cancellation', () => {
    ctx.publicData.get.and.returnValue(of(INFO));
    create();
    component.ask(true);
    ctx.publicData.post.and.returnValue(throwError(() => ({ status: 409, error: { error_code: 'CANCEL_CLOSED' } })));
    component.cancel();
    fixture.detectChanges();
    expect(textOf(el(), '.bc-error')).toBe('Nejde');
    expect(component.info!.can_cancel).toBeFalse();
    expect(el().querySelector('.bc-start')).toBeNull();

    component.info = { ...INFO };
    ctx.publicData.post.and.returnValue(throwError(() => ({ status: 0 })));
    component.cancel();
    expect(component.errorText).toBe('Bez spojení');
    component.cancelling = true;
    component.cancel();
    expect(ctx.publicData.post).toHaveBeenCalledTimes(2);
    component.cancelling = false;

    // closed meanwhile with no text of the page: no notice
    component.t = { ...TEXTS.cancel, closed: undefined };
    ctx.publicData.post.and.returnValue(throwError(() => ({ status: 409, error: { error_code: 'CANCEL_CLOSED' } })));
    component.cancel();
    expect(component.errorText).toBe('');
    component.t = TEXTS.cancel;
    component.info = { ...INFO };

    ctx.publicData.post.and.returnValue(throwError(() => ({ status: 404 })));
    component.cancel();
    fixture.detectChanges();
    expect(component.state).toBe('not_found');
    expect(textOf(el(), 'h1')).toBe('Odkaz nefunguje');
  });

  /**
   * @description An unknown link, an error of the API (then loaded after a switch of the
   *   language), a reload in another language that fails keeps the page.
   * @input GET 404; another token 500; language en → INFO; language de → 500.
   * @output 'Odkaz nefunguje' + link to the list; 'Chyba'; summary; still the summary.
   */
  it('shows an unknown link and keeps the page after a failed reload', () => {
    ctx.publicData.get.and.returnValue(throwError(() => ({ status: 404 })));
    create();
    expect(textOf(el(), '.bc-missing h1')).toBe('Odkaz nefunguje');
    expect(el().querySelector('.bc-missing a')!.getAttribute('href')).toContain('/booking');

    ctx.publicData.get.and.returnValue(throwError(() => ({})));
    params$.next(convertToParamMap({ token: 'jiny' }));
    fixture.detectChanges();
    expect(component.state).toBe('error');
    expect(textOf(el(), '.bk-alert')).toBe('Chyba');

    ctx.publicData.get.and.returnValue(of(INFO));
    ctx.localization.setLanguage('en');
    fixture.detectChanges();
    expect(component.state).toBe('ready');
    expect(ctx.publicData.get.calls.mostRecent().args[1]).toEqual({ lang: 'en' });

    ctx.publicData.get.and.returnValue(throwError(() => ({ status: 500 })));
    ctx.localization.setLanguage('de');
    fixture.detectChanges();
    expect(component.state).toBe('ready');
    expect(textOf(el(), '.bk-summary')).toContain('Kurz');

    params$.next(convertToParamMap({}));
    fixture.detectChanges();
    expect(component.token).toBe('');
  });
});
