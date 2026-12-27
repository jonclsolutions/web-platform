/**
 * @file survey-list.component.spec.ts
 * @path src/app/apps/surveys/public/list/survey-list.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of SurveyListComponent: the open public surveys, the empty list, an error
 *   with another try, and the survey of the secret link opened in this tab.
 * @dependencies createPublicPageContext (PublicDataService / LocalizationService stubs).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';
import { SurveyListComponent } from './survey-list.component';
import { SurveysPublicService } from '../surveys-public.service';
import { SURVEYS_PUBLIC_AREA } from '../surveys-public.routes';
import { PublicPageContext, createPublicPageContext, textOf } from '../../../../../testing/public-test-helpers';

describe('SurveyListComponent', () => {
  const TEXTS = {
    list: { heading: 'Dotazníky', lead: 'Vyberte', empty: 'Nic', open: 'Vyplnit', linked: 'Z odkazu', continue: 'Pokračovat',
      questions_one: '{count} otázka', questions_few: '{count} otázky', questions_other: '{count} otázek', closes: 'Do {date}', error: 'Chyba', retry: 'Znovu', loading: 'Načítám' },
  };
  const TOKEN = 'a'.repeat(48);
  const PUBLIC = { slug: 'verejny', title: 'Veřejný', description: 'Popis', closes_at: '2030-01-02T10:00:00Z', questions: 5 };
  const LINKED = { closed: false, slug: 'tajny', lang: 'cz', title: 'Tajný', sections: [{ questions: [{}, {}] }, { questions: [{}] }] };

  let ctx: PublicPageContext;
  /** Answers of the API: the list (null = an error) and the survey of the link (a number = an error). */
  let list: unknown[] | null;
  let linked: unknown;

  beforeEach(() => {
    ctx = createPublicPageContext({ translations: TEXTS, area: SURVEYS_PUBLIC_AREA });
    list = [PUBLIC];
    linked = LINKED;
    ctx.publicData.get.and.callFake(((endpoint: string) => {
      if (endpoint === 'surveys/public/surveys') return list ? of(list) : throwError(() => ({ status: 500 }));
      return typeof linked === 'number' ? throwError(() => ({ status: linked })) : of(linked);
    }) as any);
    TestBed.configureTestingModule({ imports: [SurveyListComponent], providers: ctx.providers });
  });

  /** @description Opens the list as a new visit of the page. */
  function open(): { fixture: ComponentFixture<SurveyListComponent>; el: HTMLElement } {
    const fixture = TestBed.createComponent(SurveyListComponent);
    fixture.detectChanges();
    return { fixture, el: fixture.nativeElement as HTMLElement };
  }

  /** @description Opens the secret link in this tab. */
  const openLink = () => TestBed.inject(SurveysPublicService).survey(TOKEN, true).subscribe({ error: () => undefined });

  /**
   * @description Without a secret link: only the public surveys, and only the list is asked for;
   *   an empty list says so.
   * @input One public survey; then none.
   * @output 1 card with 5 questions and /survey/verejny, one request; then 'Nic'.
   */
  it('shows the open public surveys', () => {
    const { el } = open();
    expect(el.querySelectorAll('.sl-card').length).toBe(1);
    expect(textOf(el, '.sl-meta')).toContain('5 otázek');
    expect(el.querySelector('.sl-open')!.getAttribute('href')).toContain('/survey/verejny');
    expect(el.querySelector('.sl-linked')).toBeNull();
    expect(ctx.publicData.get).toHaveBeenCalledTimes(1);

    list = [];
    expect(textOf(open().el, '.sp-empty')).toBe('Nic');
  });

  /**
   * @description The visitor who opened a secret link finds its survey first in the list, also when
   *   no public one is open; a public survey opened by its link is not repeated.
   * @input Link opened; an empty list; then the list with the same survey.
   * @output The marked card with 3 questions and the link, no empty text; still one card.
   */
  it('shows the survey of the secret link opened in this tab', () => {
    openLink();
    list = [];
    const { el } = open();
    expect(textOf(el, '.sl-card--linked .sl-linked')).toBe('Z odkazu');
    expect(textOf(el, '.sp-card-title')).toBe('Tajný');
    expect(textOf(el, '.sl-meta')).toContain('3 otázky');
    expect(textOf(el, '.sl-open')).toBe('Pokračovat');
    expect(el.querySelector('.sl-open')!.getAttribute('href')).toContain(`/survey/link/${TOKEN}`);
    expect(el.querySelector('.sp-empty')).toBeNull();

    list = [{ ...PUBLIC, slug: 'tajny' }, PUBLIC];
    expect(Array.from(open().el.querySelectorAll('.sp-card-title')).map(h => h.textContent)).toEqual(['Tajný', 'Veřejný']);
  });

  /**
   * @description The survey leaves the list once it is answered, closed or not available, and is not
   *   asked for again.
   * @input A response sent; closed meanwhile; 404 - each after opening the link.
   * @output No marked card; the next list asks only for the public surveys.
   */
  it('forgets a survey that was answered, closed or removed', () => {
    ctx.publicData.post.and.returnValue(of({ thank_you: '' }));
    const ends: (() => void)[] = [
      () => TestBed.inject(SurveysPublicService).submit(TOKEN, true, {}).subscribe(),
      () => { linked = { ...LINKED, closed: true }; },
      () => { linked = 404; },
    ];
    for (const end of ends) {
      linked = LINKED;
      openLink();
      end();
      expect(open().el.querySelector('.sl-linked')).toBeNull();
      ctx.publicData.get.calls.reset();
      open();
      expect(ctx.publicData.get).toHaveBeenCalledTimes(1);
    }
  });

  /**
   * @description The public list fails: the error with another try, the survey of the link stays
   *   reachable; the other try loads the list.
   * @input Link opened, the list 500; then it answers.
   * @output 'Chyba' and the marked card; then no error and 2 cards.
   */
  it('offers another try after an error', () => {
    openLink();
    list = null;
    const { fixture, el } = open();
    expect(textOf(el, '.sp-alert')).toBe('Chyba');
    expect(el.querySelectorAll('.sl-card--linked').length).toBe(1);

    list = [PUBLIC];
    el.querySelector<HTMLButtonElement>('.sp-btn--ghost')!.click();
    fixture.detectChanges();
    expect(el.querySelector('.sp-alert')).toBeNull();
    expect(el.querySelectorAll('.sl-card').length).toBe(2);
  });
});
