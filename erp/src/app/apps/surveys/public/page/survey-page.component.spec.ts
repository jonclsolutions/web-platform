/**
 * @file survey-page.component.spec.ts
 * @path src/app/apps/surveys/public/page/survey-page.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of SurveyPageComponent with its form: a survey by its slug and by its
 *   secret link, the parts along a jump, the check of a required question, sending with the
 *   captcha and the thank-you, the problems of the API, a closed and an unknown survey, and the
 *   page inside a frame (no way back).
 * @dependencies createPublicPageContext (PublicDataService / LocalizationService / Turnstile stubs),
 *   an ActivatedRoute stub with the parameters of the address; the captcha token spied.
 */

import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { ActivatedRoute, ParamMap, convertToParamMap } from '@angular/router';
import { HttpErrorResponse } from '@angular/common/http';
import { BehaviorSubject, of, throwError } from 'rxjs';
import { SurveyPageComponent } from './survey-page.component';
import { PublicPageContext, createPublicPageContext, textOf } from '../../../../../testing/public-test-helpers';
import { PUBLIC_AREA_DATA } from '../../../../public/public-area';
import { SURVEYS_PUBLIC_AREA } from '../surveys-public.routes';
import { SURVEY_EMBEDDED } from '../surveys-public.service';
import { PublicSurvey } from '../surveys-public.models';

describe('SurveyPageComponent', () => {
  const TEXTS = {
    survey: {
      back: 'Všechny', loading: 'Načítám', error: 'Chyba načtení', retry: 'Znovu', required_note: '* povinná', progress: 'Část {n} z {total}', progress_open: 'Část {n}', closed_while_filling: 'Mezitím uzavřeno',
      next: 'Další', previous: 'Zpět', submit: 'Odeslat', sending: 'Odesílám', choose: 'Vyberte', other: 'Jiné:', other_placeholder: 'Vlastní',
      thank_you_heading: 'Odesláno', thank_you_default: 'Díky', closed_heading: 'Uzavřeno', closed_text: 'Už ne',
      not_found_heading: 'Nenalezeno', not_found_text: 'Neexistuje', anonymous_note: 'Anonymní', privacy_link: 'Zásady',
    },
    errors: { required: 'Povinné', generic: 'Chyba', check_fields: 'Zkontrolujte', captcha_load: 'Captcha nejde', closed: 'Zavřeno' },
  };
  const SURVEY: PublicSurvey = {
    closed: false, slug: 'spokojenost', lang: 'cz', title: 'Spokojenost', description: 'Úvod', thank_you: 'Děkujeme!', closes_at: null,
    sections: [
      { id: 10, title: 'Úvod', description: '', next: null, questions: [
        { id: 1, type: 'single', required: true, allow_other: false, title: 'Web?', help: '', scale: null,
          options: [{ id: 5, label: 'Ano', go_to: null }, { id: 6, label: 'Ne', go_to: 'end' }] },
      ] },
      { id: 11, title: 'Detail', description: '', next: 'end', questions: [
        { id: 2, type: 'short_text', required: false, allow_other: false, title: 'Firma', help: '', scale: null, options: [] },
      ] },
    ],
  };

  let ctx: PublicPageContext;
  let params$: BehaviorSubject<ParamMap>;
  let fixture: ComponentFixture<SurveyPageComponent>;
  let component: SurveyPageComponent;
  const el = () => fixture.nativeElement as HTMLElement;
  const redraw = () => { (component as any).cdr.markForCheck(); fixture.detectChanges(); };
  const click = (selector: string) => { el().querySelector<HTMLElement>(selector)!.click(); fixture.detectChanges(); };

  beforeEach(() => sessionStorage.clear());
  afterEach(() => sessionStorage.clear());

  function setup(answer: unknown = SURVEY, params: Record<string, string> = { slug: 'spokojenost' }, embedded = false): void {
    ctx = createPublicPageContext({ translations: TEXTS });
    params$ = new BehaviorSubject(convertToParamMap(params));
    const route = { snapshot: { data: { [PUBLIC_AREA_DATA]: SURVEYS_PUBLIC_AREA }, parent: null, paramMap: convertToParamMap(params), queryParamMap: convertToParamMap({}) }, paramMap: params$ };
    TestBed.configureTestingModule({
      imports: [SurveyPageComponent],
      providers: [...ctx.providers, { provide: ActivatedRoute, useValue: route }, { provide: SURVEY_EMBEDDED, useValue: embedded }],
    });
    ctx.publicData.get.and.callFake((() => (answer instanceof HttpErrorResponse ? throwError(() => answer) : of(answer))) as any);
    fixture = TestBed.createComponent(SurveyPageComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  }

  /**
   * @description A public survey by its slug: its form with the first part and the way back; the
   *   secret link asks the link endpoint.
   * @input Slug; then a token.
   * @output surveys/public/spokojenost {lang: cz}; h1, progress "Část 1" (the path branches - no
   *   total), 2 choices; surveys/public/link/abc without the way to the list.
   */
  it('shows a survey by its slug and by its secret link', () => {
    setup();
    expect(ctx.publicData.get.calls.first().args.slice(0, 2)).toEqual(['surveys/public/spokojenost', { lang: 'cz' }]);
    expect(textOf(el(), 'h1')).toBe('Spokojenost');
    expect(textOf(el(), '.sp-progress')).toBe('Část 1');
    expect(el().querySelectorAll('.sp-choice').length).toBe(2);
    expect(el().querySelector('.sp-back')).not.toBeNull();
    TestBed.resetTestingModule();
    setup(SURVEY, { token: 'abc' });
    expect(ctx.publicData.get.calls.first().args[0]).toBe('surveys/public/link/abc');
    expect(component.viaLink).toBeTrue();
    expect(el().querySelector('.sp-back')).toBeNull();
  });

  /**
   * @description A required question stops the part; "Ano" goes to the next part, "Ne" makes the
   *   first part the last (Send).
   * @input Next without an answer; "Ne"; "Ano" + Next.
   * @output the problem "Povinné"; the button "Odeslat"; part 2 "Část 2".
   */
  it('checks a part and follows the jump', fakeAsync(() => {
    setup();
    click('button[type=submit]');
    tick();
    expect(textOf(el(), '.sp-error')).toBe('Povinné');
    click('.sp-choice:nth-child(2) input');
    expect(textOf(el(), 'button[type=submit]')).toBe('Odeslat');
    click('.sp-choice:nth-child(1) input');
    click('button[type=submit]');
    tick();
    expect(textOf(el(), '.sp-progress')).toBe('Část 2');
    expect(textOf(el(), '.sp-card-title')).toBe('Detail');
  }));

  /**
   * @description Sending: the captcha token, the answers of the path and the seconds; the
   *   thank-you of the API; a 422 marks the question; a closed survey shows its state.
   * @input "Ne" + Send; then a 422 with answers.1; then 409 SURVEY_CLOSED.
   * @output POST surveys/public/spokojenost/responses {answers {1: 6}, other {}, duration, captcha};
   *   "Děkujeme!"; the problem at question 1; state closed.
   */
  it('sends the answers and shows the thank-you or the refusal', fakeAsync(() => {
    setup();
    click('.sp-choice:nth-child(2) input');
    const captcha = component.form!.captcha!;
    spyOn(captcha, 'nextToken').and.returnValue(of('tok'));
    spyOn(captcha, 'reset');
    spyOn(captcha, 'loadFailed').and.returnValue(false);
    ctx.publicData.post.and.returnValue(of({ thank_you: 'Děkujeme!' }));
    click('button[type=submit]');
    tick();
    const [endpoint, body] = ctx.publicData.post.calls.mostRecent().args;
    expect(endpoint).toBe('surveys/public/spokojenost/responses');
    expect(body).toEqual(jasmine.objectContaining({ answers: { 1: 6 }, other: {}, lang: 'cz', captcha_token: 'tok' }));
    expect(typeof body.duration).toBe('number');
    redraw();
    expect(textOf(el(), '.sp-done .sp-lead')).toBe('Děkujeme!');

    TestBed.resetTestingModule();
    setup();
    click('.sp-choice:nth-child(2) input');
    const second = component.form!.captcha!;
    spyOn(second, 'nextToken').and.returnValue(of('tok'));
    spyOn(second, 'reset');
    ctx.publicData.post.and.returnValue(throwError(() => new HttpErrorResponse({ status: 422, error: { errors: { 'answers.1': ['required'] } } })));
    component.form!.submit();
    tick();
    redraw();
    expect(second.reset).toHaveBeenCalled();
    expect(component.problems).toEqual({ 1: 'required' });
    expect(textOf(el(), '.sp-alert')).toBe('Zkontrolujte');

    ctx.publicData.post.and.returnValue(throwError(() => new HttpErrorResponse({ status: 409, error: { error_code: 'SURVEY_CLOSED' } })));
    component.form!.submit();
    tick();
    expect(component.state).toBe('closed');
    redraw();
    expect(textOf(el(), '.sp-state-card .sp-lead')).toBe('Mezitím uzavřeno');
    // one way to the list only: the button of the card, not the link above it (re-audit N7)
    expect(el().querySelector('.sp-back')).toBeNull();
  }));

  /**
   * @description A new language right after the closing date keeps the open form (the API still
   *   takes it for a while) - re-audit N10.
   * @input An open form; the API answering {closed: true} for the new language.
   * @output state open, the same survey.
   */
  it('keeps the open form when the survey closes during a language switch', () => {
    setup();
    ctx.publicData.get.and.returnValue(of({ closed: true, slug: 'spokojenost', lang: 'en', title: 'Satisfaction' }) as any);
    (component as any).load().subscribe();
    expect(component.state).toBe('open');
    expect(component.survey?.sections?.length).toBe(2);
  });

  /**
   * @description The answers and the part are kept in the tab: a new page (a reload) continues
   *   where the respondent was; a sent survey forgets them (UX audit A1).
   * @input "Ano" + Next, a text; a new page; then the thank-you.
   * @output the new page on part 2 with the text; after sending nothing kept.
   */
  it('keeps the answers in the tab', fakeAsync(() => {
    setup();
    click('.sp-choice:nth-child(1) input');
    click('button[type=submit]');
    tick();
    component.form!.set(SURVEY.sections![1].questions[0], 'Acme');
    TestBed.resetTestingModule();
    setup();
    expect(textOf(el(), '.sp-card-title')).toBe('Detail');
    expect(component.form!.textOf(SURVEY.sections![1].questions[0])).toBe('Acme');
    expect(component.form!.hasAnswers).toBeTrue();
    const captcha = component.form!.captcha!;
    spyOn(captcha, 'nextToken').and.returnValue(of('tok'));
    ctx.publicData.post.and.returnValue(of({ thank_you: 'Děkujeme!' }));
    component.form!.submit();
    tick();
    expect(sessionStorage.getItem('jsw-survey:slug:spokojenost')).toBeNull();
  }));

  /**
   * @description A closed survey says so; an unknown one shows "not found"; in a frame no way back.
   * @input {closed: true}; 404; embedded.
   * @output "Uzavřeno"; "Nenalezeno"; no .sp-back.
   */
  it('shows a closed, an unknown and a framed survey', () => {
    setup({ closed: true, slug: 'x', lang: 'cz', title: 'Stará' });
    expect(textOf(el(), 'h1')).toBe('Uzavřeno');
    TestBed.resetTestingModule();
    setup(new HttpErrorResponse({ status: 404 }));
    expect(textOf(el(), 'h1')).toBe('Nenalezeno');
    TestBed.resetTestingModule();
    setup(SURVEY, { slug: 'spokojenost' }, true);
    expect(el().querySelector('.sp-back')).toBeNull();
  });
});
