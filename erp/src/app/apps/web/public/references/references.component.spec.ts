/**
 * @file references.component.spec.ts
 * @path src/app/apps/web/public/references/references.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ReferencesComponent: project cards from public/web/references in the
 *   current language (missing text placeholder, optional fields hidden, plain text), the image
 *   layout (one column of key features + image), expanding a card (kept over a language
 *   switch) and opening a project from the address (?project=<id>).
 * @dependencies
 * - createPublicPageContext (translations, language, PublicDataService stub).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of } from 'rxjs';

import { ReferencesComponent } from './references.component';
import { ActivatedRoute, convertToParamMap } from '@angular/router';
import { PublicPageContext, createPublicPageContext } from '../../../../../testing/public-test-helpers';

describe('ReferencesComponent', () => {
  let ctx: PublicPageContext;
  let fixture: ComponentFixture<ReferencesComponent>;
  const projects = { header_1: 'References', label_features: 'Key features', label_role: 'Our role', label_stack: 'Technologies', label_result: 'Result' };
  /** References of public/web/references. */
  const REFERENCES = [
    { id: 4, category: { cz: 'Webový vývoj', en: 'Web development' }, duration: '2025', client: 'A s.r.o.', image: 'references/4-abc.webp',
      name: { cz: 'Alfa', en: 'Alpha' }, size: { cz: 'Na míru' }, role: {}, description: { cz: 'Řádek 1\nŘádek <b>2</b>' }, result: {},
      features: [{ cz: 'Košík', en: 'Cart' }, { cz: 'Sklad' }], stack: [{ label: { cz: 'Frontend' }, value: { cz: 'Angular, TypeScript' } }, { label: { cz: 'Databáze' }, value: { cz: 'MariaDB, TypeScript' } }] },
    { id: 7, category: {}, duration: null, client: null, image: null,
      name: { cz: 'Beta' }, size: {}, role: { cz: 'Vývoj' }, description: { cz: 'Popis' }, result: { cz: 'Výsledek' }, features: [{ cz: 'F1' }], stack: [] },
  ];

  beforeEach(() => {
    ctx = createPublicPageContext({ translations: { projects } });
    ctx.publicData.get.and.callFake((endpoint: string) => of(endpoint === 'public/web/references' ? REFERENCES : {}));
    TestBed.configureTestingModule({ imports: [ReferencesComponent], providers: ctx.providers });
    fixture = TestBed.createComponent(ReferencesComponent);
    fixture.detectChanges();
  });

  /**
   * @description Projects in the order of the API and the current language (cz): optional fields
   *   empty everywhere are null, the description is plain text, the image a storage URL.
   * @input Two references.
   * @output [Alfa, Beta] collapsed; category 'Webový vývoj' / null; size 'Na míru' / null; role
   *   null / 'Vývoj'; result null / 'Výsledek'; technologies as chips, each once;
   *   image '/storage/references/4-abc.webp' / null; client rendered; description shown as text.
   */
  it('builds the project cards of the current language', () => {
    const list = fixture.componentInstance.projects;
    expect(ctx.publicData.get).toHaveBeenCalledWith('public/web/references');
    expect(list.map(p => [p.id, p.name, p.isActive])).toEqual([[4, 'Alfa', false], [7, 'Beta', false]]);
    expect(list.map(p => [p.category, p.size, p.role, p.result])).toEqual([['Webový vývoj', 'Na míru', null, null], [null, null, 'Vývoj', 'Výsledek']]);
    expect(list.map(p => p.image)).toEqual(['/storage/references/4-abc.webp', null]);
    expect(list[0].stack).toEqual([{ label: 'Frontend', value: 'Angular, TypeScript' }, { label: 'Databáze', value: 'MariaDB, TypeScript' }]);
    expect(list.map(p => p.stackChips)).toEqual([['Angular', 'TypeScript', 'MariaDB'], []]);
    const el: HTMLElement = fixture.nativeElement;
    expect(el.textContent).toContain('A s.r.o.');
    const description = el.querySelector('.ref-description') as HTMLElement;
    expect(description.textContent).toBe('Řádek 1\nŘádek <b>2</b>');
    expect(description.querySelector('b')).toBeNull();
  });

  /**
   * @description A project with an image shows its key features in one column next to the image;
   *   one without keeps the two-column list.
   * @input Alfa (image), Beta (no image).
   * @output Alfa: .ref-showcase--image with the image (alt = name, lazy); Beta: no image layout.
   */
  it('shows the image next to the key features', () => {
    const items = fixture.nativeElement.querySelectorAll('.ref-item') as NodeListOf<HTMLElement>;
    const image = items[0].querySelector('.ref-showcase--image .ref-image img') as HTMLImageElement;
    expect(image.getAttribute('src')).toBe('/storage/references/4-abc.webp');
    expect(image.alt).toBe('Alfa');
    expect(image.getAttribute('loading')).toBe('lazy');
    expect(items[1].querySelector('.ref-showcase--image')).toBeNull();
    expect(items[1].querySelectorAll('.ref-features li').length).toBe(1);
  });

  /**
   * @description Another language: its texts, 'Cannot load text' where missing; an expanded card
   *   stays expanded.
   * @input Expand Alfa; switch to en.
   * @output names [Alpha, Cannot load text]; category 'Web development'; features [Cart, Cannot
   *   load text]; Alfa still open.
   */
  it('follows the language and keeps the expanded cards', () => {
    const component = fixture.componentInstance;
    component.toggleProject(component.projects[0]);
    ctx.localization.currentLanguage$.next('en');
    fixture.detectChanges();
    expect(component.projects.map(p => p.name)).toEqual(['Alpha', 'Cannot load text']);
    expect(component.projects[0].category).toBe('Web development');
    expect(component.projects[0].features).toEqual(['Cart', 'Cannot load text']);
    expect(component.projects.map(p => p.isActive)).toEqual([true, false]);
  });

  /**
   * @description Toggling a card expands / collapses it. The detail (2026-12): the result right
   *   after the description; no category / scope rows; role and technologies (chips) in one block.
   * @input toggleProject twice; the two cards.
   * @output true → false; Alfa: no result, chips Angular / TypeScript / MariaDB, no role row,
   *   'Webový vývoj' and 'Na míru' not shown; Beta: result as the element after the description,
   *   role row 'Vývoj', no chips.
   */
  it('toggles cards and puts the result first, role and technologies last', () => {
    const component = fixture.componentInstance;
    const beta = component.projects[1];
    component.toggleProject(beta);
    expect(beta.isActive).toBeTrue();
    component.toggleProject(beta);
    expect(beta.isActive).toBeFalse();
    fixture.detectChanges();

    const items = fixture.nativeElement.querySelectorAll('.ref-item') as NodeListOf<HTMLElement>;
    const terms = (item: HTMLElement) => Array.from(item.querySelectorAll('.ref-facts dt')).map(dt => dt.textContent?.trim());
    expect(items[0].querySelector('.ref-result')).toBeNull();
    expect(Array.from(items[0].querySelectorAll('.ref-chip')).map(c => c.textContent?.trim())).toEqual(['Angular', 'TypeScript', 'MariaDB']);
    expect(terms(items[0])).toEqual(['Technologies']);
    expect(items[0].textContent).not.toContain('Webový vývoj');
    expect(items[0].textContent).not.toContain('Na míru');
    expect(items[1].querySelector('.ref-description')!.nextElementSibling!.classList).toContain('ref-result');
    expect(terms(items[1])).toEqual(['Our role']);
    expect(items[1].querySelector('.ref-chip')).toBeNull();
  });

  /**
   * @description `?project=<id>` (a card of the Services page) opens that project, scrolls to it and
   *   focuses its button; an invalid value opens nothing.
   * @input query project=7; then project=abc.
   * @output Beta open, Alfa closed, focus on ref-trigger-7, scrollIntoView called; then none open.
   */
  it('opens the project of the address', async () => {
    const open = async (project: string) => {
      TestBed.resetTestingModule();
      const route = { snapshot: { data: {}, parent: null, paramMap: convertToParamMap({}), queryParamMap: convertToParamMap({ project }) } };
      TestBed.configureTestingModule({ imports: [ReferencesComponent], providers: [...ctx.providers, { provide: ActivatedRoute, useValue: route }] });
      const page = TestBed.createComponent(ReferencesComponent);
      document.body.appendChild(page.nativeElement);
      page.detectChanges();
      await new Promise(resolve => setTimeout(resolve));
      return page;
    };
    const scroll = spyOn(HTMLElement.prototype, 'scrollIntoView');
    const page = await open('7');
    expect(page.componentInstance.projects.map(p => p.isActive)).toEqual([false, true]);
    expect(scroll).toHaveBeenCalled();
    expect(document.activeElement?.id).toBe('ref-trigger-7');
    page.nativeElement.remove();
    const wrong = await open('abc');
    expect(wrong.componentInstance.projects.some(p => p.isActive)).toBeFalse();
    wrong.nativeElement.remove();
  });
});
