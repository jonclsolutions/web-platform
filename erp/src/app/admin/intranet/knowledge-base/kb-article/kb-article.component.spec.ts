/**
 * @file kb-article.component.spec.ts
 * @path src/app/admin/intranet/knowledge-base/kb-article/kb-article.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of KbArticleComponent: the page of the route parameter loaded in the
 *   current language (again after a navigation or a language switch), every block type
 *   rendered, breadcrumb, the not-found state (missing / not allowed page) without a flash while
 *   loading; a loaded page starts at the top of the manual or at the chapter of the URL fragment.
 * @dependencies
 * - createAdminTestContext (i18n stub); ActivatedRoute paramMap subject + snapshot fragment;
 *   KnowledgeBaseService stub; a `.kb-main-content` scroll container around the component.
 */

import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { ActivatedRoute, ParamMap, convertToParamMap, provideRouter } from '@angular/router';
import { BehaviorSubject, Subject, of } from 'rxjs';

import { KbArticleComponent } from './kb-article.component';
import { ADMIN_HELP_PAGES } from '../kb-links/admin-help-pages';
import { KnowledgeBaseService } from '../knowledge-base.service';
import { KBPage } from '../../../../shared/interfaces/kb-content';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('KbArticleComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<KbArticleComponent>;
  let article: KbArticleComponent;
  let params$: BehaviorSubject<ParamMap>;
  let service: jasmine.SpyObj<KnowledgeBaseService>;
  /** Snapshot of the route - the fragment is changed by the tests. */
  let snapshot: { fragment: string | null };
  /** Fragment of the route (a link to a chapter of the open page changes only it). */
  let fragment$: BehaviorSubject<string | null>;
  /** Page answered instead of page(lang) (null = the default page). */
  let pageOverride: KBPage | null;

  /** A page using every block type. */
  const page = (lang: string): KBPage => ({
    id: 'guide', group: 'core', order: 1, navLabel: `Guide ${lang}`, header: `Header ${lang}`,
    sections: [
      { key: 'intro', blocks: [{ type: 'lead', content: 'Lead' }, { type: 'text', content: 'Text' }] },
      { heading: 'Chapter', blocks: [
        { type: 'alert', variant: 'info', content: 'Alert' },
        { type: 'note', highlight: true, content: 'Note' },
        { type: 'image', path: 'x.png', alt: 'Alt', caption: 'Caption' },
        { type: 'link', label: 'Inside', url: '/admin' },
        { type: 'link', label: 'Outside', url: 'https://example.com', external: true },
        { type: 'list', items: ['One', 'Two'] },
        { type: 'list', ordered: true, items: ['First'] },
        { type: 'grid', cards: [{ title: 'Card', text: 'Card text' }] },
        { type: 'flow', steps: [{ label: 'Step', text: 'Step text', active: true }] },
      ] },
    ],
  });

  beforeEach(() => {
    ctx = createAdminTestContext();
    service = jasmine.createSpyObj<KnowledgeBaseService>('KnowledgeBaseService', ['menu', 'page']);
    service.page.and.callFake((id: string, lang: string) => of(id === 'guide' ? (pageOverride ?? page(lang)) : null));
    // the pages of the user's menu (links of the texts lead only there)
    service.menu.and.returnValue(of([{ id: 'guide', group: 'core', order: 1, label: 'Guide' }, { id: 'other', group: 'core', order: 2, label: 'Other' }]));
    params$ = new BehaviorSubject(convertToParamMap({ pageId: 'guide' }));
    snapshot = { fragment: null };
    fragment$ = new BehaviorSubject<string | null>(null);
    pageOverride = null;
    TestBed.configureTestingModule({
      imports: [KbArticleComponent],
      providers: [...ctx.providers, provideRouter([]), { provide: KnowledgeBaseService, useValue: service },
        { provide: ActivatedRoute, useValue: { paramMap: params$, snapshot, fragment: fragment$ } },
        { provide: ADMIN_HELP_PAGES, useValue: [{ help: 'guide', module: 'core', path: 'languages', url: '/admin/core/languages', permission: 'core-languages-view' }] }],
    });
    fixture = TestBed.createComponent(KbArticleComponent);
    article = fixture.componentInstance;
    fixture.detectChanges();
  });

  afterEach(() => fixture.destroy());

  /**
   * @description The page renders every block type in the current language; a language switch
   *   loads the page again; the breadcrumb is root / group / page.
   * @input pageId 'guide' in cz; setLanguage('en').
   * @output page('guide', 'cz'); all texts rendered, external link target _blank, image under
   *   /assets/kb/; then page('guide', 'en') and 'Header en'; breadcrumb parts.
   */
  it('renders the page of the route in the current language', () => {
    expect(service.page).toHaveBeenCalledWith('guide', 'cz');
    const el: HTMLElement = fixture.nativeElement;
    for (const text of ['Header cz', 'Lead', 'Text', 'Chapter', 'Alert', 'Note', 'Caption', 'Inside', 'Outside', 'One', 'First', 'Card text', 'Step text']) {
      expect(el.textContent).withContext(text).toContain(text);
    }
    expect(el.querySelector('a[target="_blank"]')!.getAttribute('href')).toBe('https://example.com');
    expect(el.querySelector('img')!.getAttribute('src')).toBe('/assets/kb/x.png');
    expect(el.querySelector('.flow-item.active')).not.toBeNull();

    ctx.i18n.setLanguage('en');
    fixture.detectChanges();
    expect(service.page).toHaveBeenCalledWith('guide', 'en');
    expect(el.querySelector('h1')!.textContent).toBe('Header en');
    expect(article.breadcrumb).toBe('knowledge-base.breadcrumb_root / knowledge-base.nav_group_core / Guide en');
  });

  /**
   * @description A missing or not allowed page shows "not found" (no breadcrumb); nothing is
   *   shown while the page is still loading; destroy ends the subscriptions.
   * @input pageId 'missing'; no pageId; a pending request; destroy + new route.
   * @output page null + not-found text; loading true without the text; no call after destroy.
   */
  it('shows the not-found state only after loading', () => {
    params$.next(convertToParamMap({ pageId: 'missing' }));
    fixture.detectChanges();
    expect(article.page).toBeNull();
    expect(article.breadcrumb).toBe('');
    expect(fixture.nativeElement.textContent).toContain('knowledge-base.page_not_found');

    params$.next(convertToParamMap({}));
    expect(service.page).toHaveBeenCalledWith('', 'cz');

    const pending = new Subject<KBPage | null>();
    service.page.and.returnValue(pending);
    params$.next(convertToParamMap({ pageId: 'slow' }));
    fixture.detectChanges();
    expect(article.loading).toBeTrue();
    expect(fixture.nativeElement.textContent).not.toContain('knowledge-base.page_not_found');

    fixture.destroy();
    service.page.calls.reset();
    params$.next(convertToParamMap({ pageId: 'guide' }));
    expect(service.page).not.toHaveBeenCalled();
  });

  /**
   * @description Every section has the id of its index (jump target of the menu); a loaded page
   *   scrolls the manual to the top (the component is reused between pages), with a URL fragment
   *   to that chapter instead; an unknown fragment falls back to the top.
   * @input Component inside a .kb-main-content container; new page without a fragment; with
   *   fragment kb-s-1; with fragment kb-s-9.
   * @output section ids kb-s-0, kb-s-1; container scrollTo({top: 0, behavior: 'instant'});
   *   kb-s-1 scrollIntoView({block: 'start'}); scrollTo top again.
   */
  it('opens a page at its top or at the chapter of the fragment', fakeAsync(() => {
    const el: HTMLElement = fixture.nativeElement;
    expect(Array.from(el.querySelectorAll('section.kb-section')).map(s => s.id)).toEqual(['kb-s-0', 'kb-s-1']);

    const container = document.createElement('div');
    container.className = 'kb-main-content';
    document.body.appendChild(container);
    container.appendChild(el);
    const scrollTo = spyOn(container, 'scrollTo') as jasmine.Spy;

    params$.next(convertToParamMap({ pageId: 'guide' }));
    fixture.detectChanges();
    tick();
    expect(scrollTo).toHaveBeenCalledWith({ top: 0, behavior: 'instant' });

    snapshot.fragment = 'kb-s-1';
    const chapter = el.querySelector('#kb-s-1') as HTMLElement;
    const intoView = spyOn(chapter, 'scrollIntoView');
    scrollTo.calls.reset();
    params$.next(convertToParamMap({ pageId: 'guide' }));
    fixture.detectChanges();
    tick();
    expect(intoView).toHaveBeenCalledWith({ block: 'start' });
    expect(scrollTo).not.toHaveBeenCalled();

    snapshot.fragment = 'kb-s-9';
    params$.next(convertToParamMap({ pageId: 'guide' }));
    fixture.detectChanges();
    tick();
    expect(scrollTo).toHaveBeenCalledWith({ top: 0, behavior: 'instant' });
    container.remove();
  }));

  /**
   * @description Links of the texts: a chapter of the page by its key, another page of the menu
   *   (with its chapter), a page of the administration (with its query), outside; a hidden page /
   *   unknown key stays text. The button of the admin page of the topic.
   * @input text '[Úvod](#intro) [Jinde](kb:other#x) [Skryto](kb:hidden) [Klíč](#none)
   *   [Jazyky](/admin/core/languages?languages=open) [Web](https://example.com)'
   * @output links Úvod (/…/guide#kb-s-0), Jinde (/…/other#kb-k-x), Jazyky
   *   (/admin/core/languages?languages=open), Web (target _blank); 'Skryto' and 'Klíč' plain
   *   text; the admin button links /admin/core/languages
   */
  it('renders the links of the texts and the admin page of the topic', () => {
    pageOverride = { id: 'guide', group: 'core', order: 1, navLabel: 'Guide', header: 'Header', sections: [
      { key: 'intro', blocks: [{ type: 'text', content: '[Úvod](#intro) [Jinde](kb:other#x) [Skryto](kb:hidden) [Klíč](#none) [Jazyky](/admin/core/languages?languages=open) [Web](https://example.com)' }] },
    ] };
    params$.next(convertToParamMap({ pageId: 'guide' }));
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const links = Array.from(el.querySelectorAll('a.kb-inline-link')) as HTMLAnchorElement[];
    expect(links.map(a => [a.textContent, a.getAttribute('href')])).toEqual([
      ['Úvod', '/admin/intranet/knowledge-base/guide#kb-s-0'],
      ['Jinde', '/admin/intranet/knowledge-base/other#kb-k-x'],
      ['Jazyky', '/admin/core/languages?languages=open'],
      ['Web', 'https://example.com'],
    ]);
    expect(links[3].target).toBe('_blank');
    expect(el.querySelector('section p')!.textContent).toContain('Skryto');
    expect(el.querySelector('section p')!.textContent).toContain('Klíč');
    expect((el.querySelector('a.kb-admin-link') as HTMLAnchorElement).getAttribute('href')).toBe('/admin/core/languages');
  });

  /**
   * @description A fragment `kb-k-<key>` opens the chapter with that key; a change of the fragment
   *   alone (a link to a chapter of the open page) jumps to it.
   * @input fragment kb-k-intro on load; then fragment$ 'kb-s-1'
   * @output kb-s-0 scrollIntoView; then kb-s-1 scrollIntoView
   */
  it('opens a chapter by its key and follows a changed fragment', fakeAsync(() => {
    const el: HTMLElement = fixture.nativeElement;
    document.body.appendChild(el);
    const first = spyOn(el.querySelector('#kb-s-0') as HTMLElement, 'scrollIntoView');
    snapshot.fragment = 'kb-k-intro';
    params$.next(convertToParamMap({ pageId: 'guide' }));
    fixture.detectChanges();
    tick();
    expect(first).toHaveBeenCalledWith({ block: 'start' });

    const second = spyOn(el.querySelector('#kb-s-1') as HTMLElement, 'scrollIntoView');
    snapshot.fragment = 'kb-s-1';
    fragment$.next('kb-s-1');
    tick();
    expect(second).toHaveBeenCalledWith({ block: 'start' });
    el.remove();
  }));
});
