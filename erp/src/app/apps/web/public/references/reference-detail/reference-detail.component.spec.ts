/**
 * @file reference-detail.component.spec.ts
 * @path src/app/apps/web/public/references/reference-detail/reference-detail.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ReferenceDetailComponent: the case study of the slug of the route
 *   (header, picture, the story only with its texts, the facts, the name
 *   in front of the tab title, no previous / next links) and "not found" for an unknown slug.
 * @dependencies createPublicPageContext, REFERENCES (references.testing)
 */
import { TestBed } from '@angular/core/testing';
import { BehaviorSubject, of } from 'rxjs';
import { ActivatedRoute, ParamMap, TitleStrategy, convertToParamMap } from '@angular/router';

import { ReferenceDetailComponent } from './reference-detail.component';
import { REFERENCES } from '../references.testing';
import { PageTitleStrategy } from '../../../../../shared/services/page-title.strategy.service';
import { createPublicPageContext } from '../../../../../../testing/public-test-helpers';

describe('ReferenceDetailComponent', () => {
  const projects = {
    back_to_list: 'All projects', label_challenge: 'The challenge', label_solution: 'The solution', label_result: 'Result',
    label_features: 'Key features', label_client: 'Client', label_year: 'Year', label_role: 'Our role', label_stack: 'Technologies',
    not_found_heading: 'Not found', not_found_text: 'Old link',
  };

  /**
   * @description Renders the page of a slug.
   * @param slug Slug of the route.
   * @returns The element and the title strategy spy.
   */
  function render(slug: string): { el: HTMLElement; subject: jasmine.Spy } {
    const ctx = createPublicPageContext({ translations: { projects } });
    ctx.publicData.get.and.callFake((endpoint: string) => of(endpoint === 'public/web/references' ? REFERENCES : {}));
    const params = new BehaviorSubject<ParamMap>(convertToParamMap({ slug }));
    const route = { paramMap: params, snapshot: { data: {}, parent: null, paramMap: convertToParamMap({ slug }), queryParamMap: convertToParamMap({}) } };
    TestBed.configureTestingModule({
      imports: [ReferenceDetailComponent],
      providers: [...ctx.providers, { provide: ActivatedRoute, useValue: route }, { provide: TitleStrategy, useClass: PageTitleStrategy }],
    });
    const subject = spyOn(TestBed.inject(TitleStrategy) as PageTitleStrategy, 'setSubject');
    const fixture = TestBed.createComponent(ReferenceDetailComponent);
    fixture.detectChanges();
    return { el: fixture.nativeElement as HTMLElement, subject };
  }

  /**
   * @description The case study of 'alfa': header, picture, the challenge but no solution / result
   *   (empty), features, the facts (client, year, chips; no role), no previous / next links, the name
   *   in front of the tab title.
   * @input slug alfa.
   * @output title Alfa, index 01, picture alt Alfa; blocks [The challenge, Key features]; facts
   *   [Client, Year, Technologies]; no previous / next links; setSubject('Alfa', '/references/alfa').
   */
  it('shows the case study of the slug', () => {
    const { el, subject } = render('alfa');
    expect(el.querySelector('#case-title')).not.toBeNull();
    expect(el.querySelector('.case-tags .ref-index')!.textContent).toBe('01');
    expect(el.querySelector('.case-image img')!.getAttribute('alt')).toBe('Alfa');
    expect(Array.from(el.querySelectorAll('.case-block-title')).map(h => h.textContent)).toEqual(['The challenge', 'Key features']);
    expect(el.querySelector('.case-result')).toBeNull();
    expect(Array.from(el.querySelectorAll('.case-fact dt')).map(d => d.textContent)).toEqual(['Client', 'Year', 'Technologies']);
    expect(el.querySelector('.case-nav')).toBeNull();
    expect(el.querySelector('.case-back')!.getAttribute('href')).toBe('/references');
    expect(subject).toHaveBeenCalledWith('Alfa', '/references/alfa');
  });

  /**
   * @description 'beta': the result and the role; no picture.
   * @input slug beta.
   * @output .case-result 'Výsledek'; no picture; facts [Our role].
   */
  it('shows the result and the role', () => {
    const { el } = render('beta');
    expect(el.querySelector('.case-result')!.textContent).toContain('Výsledek');
    expect(el.querySelector('.case-image')).toBeNull();
    expect(Array.from(el.querySelectorAll('.case-fact dt')).map(d => d.textContent)).toEqual(['Our role']);
  });

  /**
   * @description An unknown slug: "not found" with the link to the list, no subject in the title.
   * @input slug nope.
   * @output .case-missing with 'Not found' and /references; setSubject(null, …).
   */
  it('shows not found for an unknown slug', () => {
    const { el, subject } = render('nope');
    expect(el.querySelector('.case-missing')!.textContent).toContain('Not found');
    expect(el.querySelector('.case-missing a')!.getAttribute('href')).toBe('/references');
    expect(subject).toHaveBeenCalledWith(null, '/references/nope');
  });
});
