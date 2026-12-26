/**
 * @file core-pages.spec.ts
 * @path src/app/core/config/core-pages.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the optional core pages: a switched-off page has no menu item, no
 *   address (the 404 page of the admin) and no link of the manual; everything else stays.
 * @dependencies core-pages.ts, corePageGuard, admin-navigation.config, adminRoutes(), helpPagesOf.
 */

import { Component } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Route, Router, provideRouter } from '@angular/router';

import { CORE_PAGES, CORE_PAGE_KEY, CorePage, hasCorePage } from './core-pages';
import { corePageGuard } from '../auth/guards/core-page.guard';
import { CORE_MODULE, CORE_NAV, navOf, pagesOf } from '../../admin/admin-navigation.config';
import { adminRoutes } from '../../admin/admin-routing.module';
import { helpPagesOf } from '../../admin/intranet/knowledge-base/kb-links/admin-help-pages';
import { switchCorePage, useAllCorePages } from '../../../testing/core-pages';

/** Dummy routed page. */
@Component({ standalone: true, template: '' })
class PageComponent {}

/** Dummy 404 page. */
@Component({ standalone: true, template: '' })
class MissingComponent {}

describe('optional core pages', () => {
  useAllCorePages();
  const PAGES = Object.keys(CORE_PAGES) as CorePage[];

  /**
   * @description The sidebar of the core (and with it the search and the links) has a page only when
   *   it is on; the navigation data themselves do not change.
   * @input Everything on; each page off in turn.
   * @output All pages; the same pages without exactly the one that is off; a page without a switch
   *   is always on.
   */
  it('leaves a switched-off page out of the menu', () => {
    const all = pagesOf(CORE_MODULE).map(page => page.path);
    expect(all).toEqual(CORE_NAV.flatMap(group => group.items).map(page => page.path));
    expect(all).toEqual(jasmine.arrayContaining(PAGES));
    for (const page of PAGES) {
      switchCorePage(page, false);
      expect(pagesOf(CORE_MODULE).map(item => item.path)).withContext(page).toEqual(all.filter(path => path !== page));
      switchCorePage(page, true);
    }
    expect(navOf(CORE_MODULE).length).toBe(CORE_NAV.length);
    expect(hasCorePage('logs')).toBeTrue();
  });

  /**
   * @description Each optional page has the guard and its key in the route table of the admin, and
   *   the manual offers its address only when the page is on.
   * @input The routes of the core; the help pages with each page off.
   * @output canMatch [corePageGuard] + data.corePage; no help page of the switched-off page.
   */
  it('guards the routes and the links of the manual', () => {
    const routes = adminRoutes([]);
    const core = routes.find(route => route.path === '')!.children!.find(route => route.path === CORE_MODULE)!.children!;
    for (const page of PAGES) {
      const route = core.find((entry: Route) => entry.path === page)!;
      expect(route.canMatch).withContext(page).toEqual([corePageGuard]);
      expect(route.data?.[CORE_PAGE_KEY]).withContext(page).toBe(page);
      const offered = () => helpPagesOf(routes).some(entry => entry.url === `/admin/core/${page}`);
      expect(offered()).withContext(page).toBeTrue();
      switchCorePage(page, false);
      expect(offered()).withContext(page).toBeFalse();
    }
  });

  /**
   * @description The address of a switched-off page ends on the 404 page like an unknown one.
   * @input Routes core/calendar (guarded) and '**'; navigation with the page on, then off.
   * @output The page; the 404 page.
   */
  it('answers the address of a switched-off page with the 404 page', async () => {
    TestBed.configureTestingModule({ providers: [provideRouter([
      { path: 'core', children: [{ path: 'calendar', component: PageComponent, canMatch: [corePageGuard], data: { [CORE_PAGE_KEY]: 'calendar' } }] },
      { path: '**', component: MissingComponent },
    ])] });
    const router = TestBed.inject(Router);
    const shown = () => {
      let route = router.routerState.snapshot.root;
      while (route.firstChild) route = route.firstChild;
      return route.component;
    };
    await router.navigateByUrl('/core/calendar');
    expect(shown()).toBe(PageComponent);
    switchCorePage('calendar', false);
    await router.navigateByUrl('/core/calendar?again=1');
    expect(shown()).toBe(MissingComponent);
  });
});
