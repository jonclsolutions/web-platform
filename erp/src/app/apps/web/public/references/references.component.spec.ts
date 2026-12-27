/**
 * @file references.component.spec.ts
 * @path src/app/apps/web/public/references/references.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ReferencesComponent (variant B, 2026-12): the projects of
 *   public/web/references in the current language as alternating rows linking to their case
 *   studies (optional fields hidden, plain text, a picture or the initial) and an old link
 *   ?project=<id> leading to the case study.
 * @dependencies
 * - createPublicPageContext (translations, language, PublicDataService stub).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { ActivatedRoute, Router, convertToParamMap } from '@angular/router';

import { ReferencesComponent } from './references.component';
import { PublicPageContext, createPublicPageContext } from '../../../../../testing/public-test-helpers';
import { REFERENCES } from './references.testing';

describe('ReferencesComponent', () => {
  let ctx: PublicPageContext;
  let fixture: ComponentFixture<ReferencesComponent>;
  const projects = { header_1: 'References', label_result: 'Result', read_case: 'Read the case study' };

  /**
   * @description Creates the page (optionally with an own route).
   * @param route ActivatedRoute stub or null.
   */
  function create(route: object | null = null): void {
    ctx = createPublicPageContext({ translations: { projects } });
    ctx.publicData.get.and.callFake((endpoint: string) => of(endpoint === 'public/web/references' ? REFERENCES : {}));
    TestBed.configureTestingModule({ imports: [ReferencesComponent], providers: [...ctx.providers, ...(route ? [{ provide: ActivatedRoute, useValue: route }] : [])] });
    fixture = TestBed.createComponent(ReferencesComponent);
    fixture.detectChanges();
  }

  /**
   * @description Projects in the order of the API and the current language (cz): optional fields
   *   empty everywhere are null, the description is plain text, the image a storage URL; every row
   *   links to /references/{slug}; the rows alternate sides; without a picture the initial.
   * @input Two references.
   * @output [alfa Alfa, beta Beta]; category / result / challenge; image URL / null; chips; links
   *   /references/alfa x3; row 2 reversed with the initial 'B'; description as text; Beta result.
   */
  it('shows the projects as rows linking to their case studies', () => {
    create();
    const list = fixture.componentInstance.projects;
    expect(ctx.publicData.get).toHaveBeenCalledWith('public/web/references');
    expect(list.map(p => [p.slug, p.name])).toEqual([['alfa', 'Alfa'], ['beta', 'Beta']]);
    expect(list.map(p => [p.category, p.role, p.result, p.challenge])).toEqual([['Webový vývoj', null, null, 'Výzva A'], [null, 'Vývoj', 'Výsledek', null]]);
    expect(list.map(p => p.image)).toEqual(['/storage/references/4-abc.webp', null]);
    expect(list.map(p => p.stackChips)).toEqual([['Angular', 'TypeScript', 'MariaDB'], []]);

    const el: HTMLElement = fixture.nativeElement;
    const rows = Array.from(el.querySelectorAll('.ref-row')) as HTMLElement[];
    expect(rows.length).toBe(2);
    expect(Array.from(rows[0].querySelectorAll('a')).map(a => a.getAttribute('href'))).toEqual(['/references/alfa', '/references/alfa', '/references/alfa']);
    expect(rows[0].querySelector('.ref-row-media img')!.getAttribute('src')).toBe('/storage/references/4-abc.webp');
    expect(rows[1].classList).toContain('ref-row--reverse');
    expect(rows[1].querySelector('.ref-row-initial')!.textContent).toBe('B');
    const description = rows[0].querySelector('.ref-row-desc') as HTMLElement;
    expect(description.textContent).toBe('Řádek 1\nŘádek <b>2</b>');
    expect(description.querySelector('b')).toBeNull();
    expect(rows[0].textContent).toContain('A s.r.o.');
    expect(rows[1].querySelector('.ref-result')!.textContent).toContain('Výsledek');
    expect(rows[0].querySelector('.ref-row-link')!.getAttribute('aria-label')).toBe('Read the case study: Alfa');
  });

  /**
   * @description Another language: its texts, 'Cannot load text' where missing.
   * @input Switch to en.
   * @output names [Alpha, Cannot load text]; category 'Web development'; features [Cart, Cannot load text].
   */
  it('follows the language', () => {
    create();
    const component = fixture.componentInstance;
    ctx.localization.currentLanguage$.next('en');
    fixture.detectChanges();
    expect(component.projects.map(p => p.name)).toEqual(['Alpha', 'Cannot load text']);
    expect(component.projects[0].category).toBe('Web development');
    expect(component.projects[0].features).toEqual(['Cart', 'Cannot load text']);
  });

  /**
   * @description An old link ?project=<id> goes to the case study of the project (address
   *   replaced); an invalid or unknown one stays on the list.
   * @input project=7; project=abc; project=99.
   * @output navigate(['/references', 'beta'], { replaceUrl: true }); then no navigation.
   */
  it('leads an old link to the case study', () => {
    const route = (project: string) => ({ snapshot: { data: {}, parent: null, paramMap: convertToParamMap({}), queryParamMap: convertToParamMap({ project }) } });
    for (const [value, expected] of [['7', ['/references', 'beta']], ['abc', null], ['99', null]] as const) {
      TestBed.resetTestingModule();
      ctx = createPublicPageContext({ translations: { projects } });
      ctx.publicData.get.and.callFake((endpoint: string) => of(endpoint === 'public/web/references' ? REFERENCES : {}));
      TestBed.configureTestingModule({ imports: [ReferencesComponent], providers: [...ctx.providers, { provide: ActivatedRoute, useValue: route(value) }] });
      const navigate = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
      TestBed.createComponent(ReferencesComponent).detectChanges();
      if (expected) {
        expect(navigate).toHaveBeenCalledWith([...expected], { replaceUrl: true });
      } else {
        expect(navigate).not.toHaveBeenCalled();
      }
    }
  });

  /**
   * @description After the last project the page leads on to Services and to the contact form.
   * @input The page.
   * @output Links of the call: /services, /contact.
   */
  it('leads on after the last project', () => {
    create();
    const links = Array.from((fixture.nativeElement as HTMLElement).querySelectorAll('.ref-cta a'));
    expect(links.map(a => a.getAttribute('href'))).toEqual(['/services', '/contact']);
  });
});
