/**
 * @file admin-search.component.spec.ts
 * @path src/app/admin/components/admin-search/admin-search.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of AdminSearchComponent (top bar): opening with Ctrl+K / '/', the found
 *   pages and chapters of the manual (with "Otevřít stránku"), the keyboard (arrows, Enter,
 *   Escape with the focus given back), "Zobrazit vše v nápovědě" and closing on a navigation.
 * @dependencies createAdminTestContext (permissions 'all', i18n stub), KnowledgeBaseService stub,
 *   ADMIN_HELP_PAGES, provideRouter.
 */

import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { of } from 'rxjs';

import { AdminSearchComponent } from './admin-search.component';
import { KnowledgeBaseService } from '../../intranet/knowledge-base/knowledge-base.service';
import { ADMIN_HELP_PAGES } from '../../intranet/knowledge-base/kb-links/admin-help-pages';
import { KBSearchResult } from '../../../shared/interfaces/kb-content';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';
import { useAllCorePages } from '../../../../testing/core-pages';

describe('AdminSearchComponent', () => {
  useAllCorePages();
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<AdminSearchComponent>;
  let search: AdminSearchComponent;
  let kb: jasmine.SpyObj<KnowledgeBaseService>;

  const help: KBSearchResult[] = [
    { page: 'languages', page_label: 'Jazyky', anchor: 2, heading: '02. Přidání jazyka', snippet: 'Přidat jazyk', highlights: [[7, 5]] },
    { page: 'introductions', page_label: 'Úvod', anchor: null, heading: '', snippet: 'Jazyk administrace', highlights: [] },
  ];

  beforeEach(() => {
    ctx = createAdminTestContext();
    kb = jasmine.createSpyObj<KnowledgeBaseService>('KnowledgeBaseService', ['search', 'menu', 'page']);
    kb.search.and.returnValue(of(help));
    TestBed.configureTestingModule({
      imports: [AdminSearchComponent],
      providers: [...ctx.providers, provideRouter([]), { provide: KnowledgeBaseService, useValue: kb },
        { provide: ADMIN_HELP_PAGES, useValue: [{ help: 'languages', module: 'core', path: 'languages', url: '/admin/core/languages', permission: 'core-languages-view' }] }],
    });
    fixture = TestBed.createComponent(AdminSearchComponent);
    search = fixture.componentInstance;
    document.body.appendChild(fixture.nativeElement);
    fixture.detectChanges();
  });

  afterEach(() => {
    fixture.destroy();
    fixture.nativeElement.remove();
  });

  const input = () => fixture.nativeElement.querySelector('.as-input') as HTMLInputElement;
  const type = (value: string) => { input().value = value; input().dispatchEvent(new Event('input')); fixture.detectChanges(); };
  const key = (k: string) => { input().dispatchEvent(new KeyboardEvent('keydown', { key: k })); fixture.detectChanges(); };

  /**
   * @description Ctrl+K opens (and closes) the window with the field focused; '/' opens it outside
   *   a field, not while typing in one.
   * @input Ctrl+K; Ctrl+K; '/' on the body; '/' in an input
   * @output open + focus; closed; open; still closed
   */
  it('opens with Ctrl+K and /', fakeAsync(() => {
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'k', ctrlKey: true }));
    fixture.detectChanges();
    tick();
    expect(search.isOpen).toBeTrue();
    expect(document.activeElement).toBe(input());
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'K', ctrlKey: true }));
    tick();
    expect(search.isOpen).toBeFalse();

    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: '/', bubbles: true }));
    tick();
    expect(search.isOpen).toBeTrue();
    search.close();
    tick();
    const field = document.createElement('input');
    document.body.appendChild(field);
    field.dispatchEvent(new KeyboardEvent('keydown', { key: '/', bubbles: true }));
    tick();
    expect(search.isOpen).toBeFalse();
    field.remove();
  }));

  /**
   * @description Typing finds the pages at once (with their module) and the manual after a pause;
   *   a chapter of a page the user may open offers "Otevřít stránku".
   * @input open; type 'jazyky'; 300 ms
   * @output first page /admin/core/languages; search('jazyky', 'cz'); 2 chapters, the first with a
   *   link to /admin/core/languages, the second without
   */
  it('finds pages and chapters of the manual', fakeAsync(() => {
    search.open();
    fixture.detectChanges();
    tick();
    type('jazyky');
    expect(search.pages[0].url).toBe('/admin/core/languages');
    expect(fixture.nativeElement.querySelector('.as-item').getAttribute('href')).toBe('/admin/core/languages');
    tick(300);
    fixture.detectChanges();
    expect(kb.search).toHaveBeenCalledWith('jazyky', 'cz');
    const rows = fixture.nativeElement.querySelectorAll('.as-help');
    expect(rows.length).toBe(2);
    expect(rows[0].querySelector('.as-help-main').getAttribute('href')).toBe('/admin/intranet/knowledge-base/languages#kb-s-2');
    expect(rows[0].querySelector('.as-help-page').getAttribute('href')).toBe('/admin/core/languages');
    expect(rows[1].querySelector('.as-help-page')).toBeNull();
  }));

  /**
   * @description Keyboard: arrows go through the pages and then the chapters, Enter opens the
   *   chosen row, Escape closes and gives the focus back to the button.
   * @input type 'jazyky'; ArrowUp (to the last row); Enter; open again from the button; Escape
   * @output navigate to the last chapter (introductions, no fragment), closed; focus on the button
   */
  it('is driven by the keyboard', fakeAsync(() => {
    const router = TestBed.inject(Router);
    const navigate = spyOn(router, 'navigate').and.resolveTo(true);
    search.open();
    fixture.detectChanges();
    tick();
    type('jazyky');
    tick(300);
    fixture.detectChanges();
    key('ArrowUp');
    expect(search.active).toBe(search.items.length - 1);
    key('Enter');
    expect(navigate).toHaveBeenCalledWith(['/admin/intranet/knowledge-base/introductions'], { fragment: undefined });
    expect(search.isOpen).toBeFalse();

    const button = fixture.nativeElement.querySelector('.as-trigger') as HTMLButtonElement;
    button.focus();
    button.click();
    fixture.detectChanges();
    tick();
    key('Escape');
    tick();
    expect(search.isOpen).toBeFalse();
    expect(document.activeElement).toBe(button);
  }));

  /**
   * @description "Zobrazit vše v nápovědě" opens the manual with the query; a navigation closes the
   *   window.
   * @input type 'heslo'; showAllHelp(); open again; navigateByUrl('/x')
   * @output navigate([/admin/intranet/knowledge-base], {queryParams: {q: 'heslo'}}); closed after the navigation
   */
  it('opens the manual with the query and closes on a navigation', fakeAsync(() => {
    const router = TestBed.inject(Router);
    const navigate = spyOn(router, 'navigate').and.resolveTo(true);
    search.open();
    fixture.detectChanges();
    tick();
    type('heslo');
    search.showAllHelp();
    expect(navigate).toHaveBeenCalledWith(['/admin/intranet/knowledge-base'], { queryParams: { q: 'heslo' } });
    navigate.and.callThrough();

    search.open();
    tick();
    router.resetConfig([{ path: 'x', children: [] }]);
    void router.navigateByUrl('/x');
    tick();
    expect(search.isOpen).toBeFalse();
  }));

  /**
   * @description OnPush: the texts that load after the first render (or a new language) are shown
   *   at once, without any other event.
   * @input getValue answers 'Hledat' only after translations$ emits
   * @output the button text changes from the key to 'Hledat'
   */
  it('shows the texts that load later', () => {
    const text = () => (fixture.nativeElement.querySelector('.as-trigger-text') as HTMLElement).textContent?.trim();
    expect(text()).toBe('admin-search.open_button');
    ctx.i18n.getValue.and.callFake((path: string) => (path === 'admin-search.open_button' ? 'Hledat' : path));
    ctx.i18n.translations$.next({ loaded: true });
    fixture.detectChanges();
    expect(text()).toBe('Hledat');
  });
});

