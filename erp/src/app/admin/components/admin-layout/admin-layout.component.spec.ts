/**
 * @file admin-layout.component.spec.ts
 * @path src/app/admin/components/admin-layout/admin-layout.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of AdminLayoutComponent – the admin shell: core tab and application
 *   switcher (core / web / shop / project portal, the name of the current module) incl. sync from
 *   the URL, the sidebar built from the navigation data, sidebar open/resize state in localStorage, mobile scroll lock,
 *   admin language switch, logout, which menu groups the permissions show, collapsible menu
 *   sections, the own profile photo in the header, the scroll reset of the content area, the
 *   "Help" link to the knowledge base and the unread badges (AdminNotificationsService).
 * @dependencies
 * - src/testing/admin-test-helpers.ts (auth, permission, i18n stubs), ScrollLockService (spy)
 */

import { ComponentFixture, TestBed, fakeAsync, tick, discardPeriodicTasks } from '@angular/core/testing';
import { Router } from '@angular/router';
import { throwError } from 'rxjs';

import { AdminLayoutComponent, NAV_COLLAPSED_STORAGE_KEY } from './admin-layout.component';
import { PublicDataService } from '../../../shared/services/public-data.service';
import { ScrollLockService } from '../../../core/services/scroll-lock.service';
import { UiThemeService } from '../../../core/services/ui-theme.service';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';
import { AdminModulesService } from '../../admin-modules.service';
import { navOf } from '../../admin-navigation.config';
import { requiresApps } from '../../../../testing/requires-apps';
import { switchCorePage, useAllCorePages } from '../../../../testing/core-pages';
import { AdminNotificationsService } from '../../../core/services/admin-notifications.service';

describe('AdminLayoutComponent', () => {
  useAllCorePages();
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<AdminLayoutComponent>;
  let component: AdminLayoutComponent;
  let router: Router;
  let scrollLock: jasmine.SpyObj<ScrollLockService>;
  const KEYS = ['admin_sidebar_width', 'admin_menu_open', 'admin_current_module', NAV_COLLAPSED_STORAGE_KEY];

  beforeEach(async () => {
    KEYS.forEach(k => localStorage.removeItem(k));
    ctx = createAdminTestContext({ granted: [] });
    scrollLock = jasmine.createSpyObj<ScrollLockService>('ScrollLockService', ['lock', 'unlock']);
    await TestBed.configureTestingModule({
      imports: [AdminLayoutComponent],
      providers: [...ctx.providers, { provide: ScrollLockService, useValue: scrollLock }]
    }).compileComponents();
    router = TestBed.inject(Router);
    spyOn(router, 'navigate').and.returnValue(Promise.resolve(true));
    fixture = TestBed.createComponent(AdminLayoutComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => KEYS.forEach(k => localStorage.removeItem(k)));

  /**
   * @description On init the layout reads the login state, role and e-mail of the session.
   * @input  logged in as 'admin@example.test' with role 'admin'; ngOnInit()
   * @output isLoggedIn true, userRole 'admin', userEmail 'admin@example.test'
   */
  it('shows the logged-in user', () => {
    component.ngOnInit();
    expect(component.isLoggedIn).toBeTrue();
    expect(component.userRole).toBe('admin');
    expect(component.userEmail).toBe('admin@example.test');
  });

  /**
   * @description The colour mode of the account applies while the administration is shown and
   *   never outside it (the public web after leaving the admin).
   * @input admin mode dark; ngOnInit(); ngOnDestroy().
   * @output <html data-theme="dark">; no attribute after destroy.
   */
  it('shows the colour mode of the account only inside the administration', () => {
    const theme = TestBed.inject(UiThemeService);
    theme.setTheme('admin', 'dark');
    component.ngOnInit();
    expect(document.documentElement.getAttribute('data-theme')).toBe('dark');
    component.ngOnDestroy();
    expect(document.documentElement.hasAttribute('data-theme')).toBeFalse();
    theme.setTheme('admin', 'light');
  });

  /**
   * @description The account button shows the name (the e-mail without one), never the role;
   *   the account panel shows the name, the e-mail and the role. The clock has no seconds and
   *   emits once a minute.
   * @input  no name; then name 'Jan Novák'; open the account panel; clock over 2 min
   * @output button 'admin@example.test', no role badge; button 'Jan Novák'; panel name + e-mail +
   *   role 'admin'; clock format shared.datetime_format; 3 clock values (start + 2 minutes)
   */
  it('shows the name instead of the e-mail and no role in the header', fakeAsync(() => {
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const button = () => el.querySelector('button.header-user') as HTMLButtonElement;
    expect(button().textContent).toContain('admin@example.test');
    expect(button().textContent).not.toContain('admin ');
    expect(el.querySelector('.header-role-badge')).toBeNull();

    ctx.auth.userName$.next('Jan Novák');
    fixture.detectChanges();
    expect(button().querySelector('.header-user-name')!.textContent!.trim()).toBe('Jan Novák');
    expect(button().textContent).not.toContain('admin@example.test');

    button().click();
    fixture.detectChanges();
    expect(el.querySelector('.account-panel .ap-user-name')!.textContent!.trim()).toBe('Jan Novák');
    expect(el.querySelector('.account-panel .ap-user-email')!.textContent!.trim()).toBe('admin@example.test');
    expect(el.querySelector('.account-panel .ap-role-badge')!.textContent!.trim()).toBe('admin');

    const ticks: Date[] = [];
    const sub = component.currentDate$.subscribe(d => ticks.push(d));
    tick(120_000);
    sub.unsubscribe();
    expect(ticks.length).toBeGreaterThanOrEqual(2);
    expect(ticks.length).toBeLessThanOrEqual(3);
    discardPeriodicTasks();
  }));

  /**
   * @description The clock tells the zone of its times: the browser; with the zone of the
   *   installation when it differs (e-mails, nightly tasks - issue #86, audit U7); a browser without
   *   a zone and settings without one.
   * @input  browser Europe/Prague; settings without a zone, with Europe/Prague, with Atlantic/Canary;
   *   a browser without a zone.
   * @output 'zone Europe/Prague' ×3; 'zone Europe/Prague / Atlantic/Canary'; 'zone -'; '' without the texts.
   */
  it('tells the zone of the times on the clock', () => {
    ctx.i18n.getMergedSection.and.callFake(() => ({ clock_zone: 'zone {zone}', clock_zone_installation: 'zone {zone} / {installation}' }));
    const format = spyOn(Intl, 'DateTimeFormat').and.returnValue({ resolvedOptions: () => ({ timeZone: 'Europe/Prague' }) } as any);
    const publicData = TestBed.inject(PublicDataService);
    const titles: string[] = [];
    const sub = component.clockTitle$.subscribe(t => titles.push(t));
    publicData.setCachedSettings({ settings: null });
    publicData.setCachedSettings({ settings: null, timezone: 'Europe/Prague' });
    publicData.setCachedSettings({ settings: null, timezone: 'Atlantic/Canary' });
    format.and.returnValue({ resolvedOptions: () => ({ timeZone: '' }) } as any);
    publicData.setCachedSettings({ settings: null, timezone: 'Atlantic/Canary' });
    ctx.i18n.getMergedSection.and.returnValue({});
    publicData.setCachedSettings({ settings: null });
    sub.unsubscribe();
    expect(titles).toEqual(['zone Europe/Prague', 'zone Europe/Prague', 'zone Europe/Prague', 'zone Europe/Prague / Atlantic/Canary', 'zone -', '']);
  });

  /**
   * @description Sidebar width, open state and module are restored from localStorage (desktop).
   * @input  localStorage width '320', menu 'false', module 'shop'; ngOnInit() on a wide window
   * @output sidebarWidth 320; isMenuOpen false; currentModule 'shop'
   */
  it('restores the sidebar state from localStorage', () => {
    requiresApps('shop');
    localStorage.setItem('admin_sidebar_width', '320');
    localStorage.setItem('admin_menu_open', 'false');
    localStorage.setItem('admin_current_module', 'shop');
    component.ngOnInit();
    expect(component.sidebarWidth).toBe(320);
    if (window.innerWidth > 768) expect(component.isMenuOpen).toBeFalse();
    expect(component.currentModule).toBe('shop');
  });

  /**
   * @description A saved width outside the limits (saved before them or edited by hand) is
   *   clamped; a broken value keeps the default.
   * @input  saved '150'; '9999'; 'abc'
   * @output 180; 500; 200 (default)
   */
  it('clamps a saved sidebar width into the limits', () => {
    for (const [saved, expected] of [['150', 180], ['9999', 500], ['abc', 200]] as const) {
      component.sidebarWidth = 200;
      localStorage.setItem('admin_sidebar_width', saved);
      component.ngOnInit();
      expect(component.sidebarWidth).withContext(saved).toBe(expected);
    }
  });

  /**
   * @description A small module (at most 8 pages the user may open) is one flat list - no section
   *   titles, a remembered collapsed section does not hide anything; a large one keeps them.
   * @input  core with no permissions (few pages), its first section collapsed; then all permissions
   * @output .admin-nav--flat, no .nav-group-label, no collapsed items; then sections with titles
   */
  it('shows a small module as one flat list', () => {
    component.currentModule = 'core';
    (component as any).collapsedGroups = new Set([navOf('core')[0].key]);
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    expect(component.isFlatNav).toBeTrue();
    expect(el.querySelector('.admin-nav--flat')).not.toBeNull();
    expect(el.querySelectorAll('.nav-group-label').length).toBe(0);
    expect(el.querySelector('.nav-group-items--collapsed')).toBeNull();

    ctx.permissions.granted = 'all';
    fixture.detectChanges();
    expect(component.isFlatNav).toBeFalse();
    expect(el.querySelectorAll('.nav-group-label').length).toBeGreaterThan(1);
  });

  /**
   * @description A module tab opens the first page of the module the user may open (welcome page
   *   first); the active tab is NOT changed by the click - only by the URL the router really
   *   reaches (bugfix 2026-10-27: a refused navigation left the wrong tab active).
   * @input  granted core-view-welcome-page: switchModule('core'); granted only shop-orders-view:
   *         switchModule('shop'); no web page: switchModule('web').
   * @output navigate(['/admin/core/welcome-page']); navigate(['/admin/shop/orders']); no navigation
   *         for web; currentModule stays 'core' (default) and nothing stored until NavigationEnd.
   */
  it('switchModule() opens the first page the user may open', () => {
    requiresApps('web', 'shop');
    ctx.permissions.granted = new Set(['core-view-welcome-page']);
    component.switchModule('core');
    expect(router.navigate).toHaveBeenCalledWith(['/admin/core/welcome-page']);

    ctx.permissions.granted = new Set(['shop-orders-view']);
    component.switchModule('shop');
    expect(router.navigate).toHaveBeenCalledWith(['/admin/shop/orders']);

    (router.navigate as jasmine.Spy).calls.reset();
    component.switchModule('web');
    expect(router.navigate).not.toHaveBeenCalled();
    expect(component.currentModule).toBe('core');
    expect(localStorage.getItem('admin_current_module')).toBeNull();
  });

  /**
   * @description A module tab is shown only with its tab permission AND at least one page of the
   *   module (bugfix 2026-10-27: `view-web` alone showed Web with every web permission removed);
   *   a role-only page (edit roles) counts for the sysadmin only; the sysadmin sees every tab.
   * @input  view-web alone; view-web + web-edit-website-view; web-edit-website-view without view-web;
   *         view-core + nothing else; view-core role admin vs sysadmin for edit-roles only;
   *         view-eshop + shop-coupons-view; sysadmin without any permission.
   * @output false; true; false; core true (view-core opens the core dashboard); shop true;
   *         sysadmin: every tab true; the rendered header shows exactly the available tabs.
   */
  it('shows a module tab only when the module has a page for the user', () => {
    requiresApps('web', 'shop', 'project-portal');
    ctx.permissions.granted = new Set(['view-web']);
    expect(component.isModuleAvailable('web')).toBeFalse();
    ctx.permissions.granted = new Set(['view-web', 'web-edit-website-view']);
    expect(component.isModuleAvailable('web')).toBeTrue();
    ctx.permissions.granted = new Set(['web-edit-website-view']);
    expect(component.isModuleAvailable('web')).toBeFalse();

    ctx.permissions.granted = new Set(['view-core']);
    expect(component.isModuleAvailable('core')).toBeTrue();
    ctx.permissions.granted = new Set(['view-eshop', 'shop-coupons-view']);
    expect(component.isModuleAvailable('shop')).toBeTrue();
    expect(component.isModuleAvailable('core')).toBeFalse();

    ctx.permissions.granted = new Set(['view-core', 'view-web']);
    ctx.auth.session.role = 'admin';
    expect(component.isModuleAvailable('web')).toBeFalse();

    ctx.permissions.granted = new Set([]);
    ctx.auth.session.role = 'sysadmin';
    expect(['web', 'core', 'shop', 'project-portal'].map(m => component.isModuleAvailable(m))).toEqual([true, true, true, true]);
    expect(component.isModuleAvailable('nope')).toBeFalse();
    component.switchModule('core');
    expect(router.navigate).toHaveBeenCalledWith(['/admin/core/welcome-page']);
  });

  /**
   * @description The header has ONE module switcher: its button names the module the user is in,
   *   its menu lists the core, a separator, only the applications the user may open and the link
   *   to the page of all applications.
   * @input  granted view-web, view-core, view-eshop, core-view-welcome-page, shop-orders-view; render;
   *         open the switcher; pick the e-shop.
   * @output one button 'module_core' (no separate core tab); menu: core (active) + separator + the
   *         e-shop only (no web - no web page) + link /admin/core/apps; the pick navigates to
   *         /admin/shop/orders and closes the menu.
   */
  it('renders one module switcher with the core and the applications', () => {
    requiresApps('web', 'shop');
    ctx.permissions.granted = new Set(['view-web', 'view-core', 'view-eshop', 'core-view-welcome-page', 'shop-orders-view']);
    component.currentModule = 'core';
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const buttons = Array.from(el.querySelectorAll('.module-switcher button')).map(b => b.textContent!.trim());
    expect(buttons).toEqual(['admin-layout.module_core']);
    expect(component.availableApps.map(app => app.id)).toEqual(['shop']);

    (el.querySelector('.apps-switcher-btn') as HTMLButtonElement).click();
    fixture.detectChanges();
    const items = Array.from(el.querySelectorAll('.apps-menu-item')) as HTMLButtonElement[];
    expect(items.map(i => i.textContent!.trim())).toEqual(['admin-layout.module_core', 'admin-layout.module_shop']);
    expect(items[0].classList).toContain('active');
    expect(el.querySelector('.apps-menu-separator')).not.toBeNull();
    const shop = items[1];
    expect(el.querySelector('.apps-menu-all')?.getAttribute('href')).toBe('/admin/core/apps');
    shop.click();
    expect(router.navigate).toHaveBeenCalledWith(['/admin/shop/orders']);
    expect(component.isAppsMenuOpen).toBeFalse();
  });

  /**
   * @description The header always names the module the user is in: the switcher shows its name
   *   and icon (in the core "Core"); the mobile label the same.
   * @input  sysadmin; currentModule 'project-portal', then 'core'.
   * @output currentApp project-portal, name 'admin-layout.module_project-portal' on the switcher and
   *   the mobile label, icon of the application; core: 'admin-layout.module_core', icon 'layout'.
   */
  it('names the current module in the header', () => {
    requiresApps('project-portal');
    ctx.auth.session.role = 'sysadmin';
    component.currentModule = 'project-portal';
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    expect(component.currentApp?.id).toBe('project-portal');
    expect(el.querySelector('.apps-switcher-btn')!.textContent!.trim()).toBe('admin-layout.module_project-portal');
    expect(el.querySelector('.apps-switcher-name')!.textContent!.trim()).toBe('admin-layout.module_project-portal');
    expect(component.currentModuleIcon).toBe(component.currentApp!.icon);

    component.currentModule = 'core';
    fixture.detectChanges();
    expect(component.currentModuleName).toBe('admin-layout.module_core');
    expect(el.querySelector('.apps-switcher-btn')!.textContent!.trim()).toBe('admin-layout.module_core');
    expect(component.currentModuleIcon).toBe('layout');
  });

  /**
   * @description Opening an /admin/<module>/… URL directly selects that module.
   * @input  router.url '/admin/shop/orders?page=2'
   * @output currentModule 'shop'; stored in localStorage
   */
  it('syncs the module from the URL', () => {
    requiresApps('shop');
    spyOnProperty(router, 'url', 'get').and.returnValue('/admin/shop/orders?page=2');
    component.ngOnInit();
    expect(component.currentModule).toBe('shop');
    expect(localStorage.getItem('admin_current_module')).toBe('shop');
  });

  /**
   * @description URLs outside /admin/<module> do not change the module.
   * @input  router.url '/auth/login'; then '/admin/forbidden' (no module); then '/admin/project-portal/logs'
   * @output currentModule stays 'core' (default) twice; then 'project-portal'
   */
  it('ignores URLs without a module', () => {
    requiresApps('project-portal');
    const url = spyOnProperty(router, 'url', 'get').and.returnValue('/auth/login');
    component.ngOnInit();
    expect(component.currentModule).toBe('core');
    url.and.returnValue('/admin/forbidden');
    component.ngOnInit();
    expect(component.currentModule).toBe('core');
    url.and.returnValue('/admin/project-portal/logs');
    component.ngOnInit();
    expect(component.currentModule).toBe('project-portal');
  });

  /**
   * @description Sidebar resizing works only inside 180–500 px (the longest word of a page name
   *   fits whole) and is saved on mouse up.
   * @input  desktop window (1280 px); startResizing; mousemove x=100, x=170, x=300, x=900; mouseup
   * @output sidebarWidth 300 (100, 170 and 900 ignored); localStorage width '300'
   */
  it('resizes the sidebar within limits', () => {
    spyOnProperty(window, 'innerWidth', 'get').and.returnValue(1280); // a desktop window, whatever the size of the test browser
    component.startResizing({ preventDefault: () => {} } as any);
    component.onMouseMove({ clientX: 100 } as any);
    component.onMouseMove({ clientX: 170 } as any);
    component.onMouseMove({ clientX: 300 } as any);
    component.onMouseMove({ clientX: 900 } as any);
    component.onMouseUp();
    expect(component.sidebarWidth).toBe(300);
    expect(localStorage.getItem('admin_sidebar_width')).toBe('300');
    expect(component.isResizing).toBeFalse();
  });

  /**
   * @description On desktop the menu toggle is remembered, the page scroll is never locked.
   * @input  desktop window (1280 px); toggleMenu()
   * @output isMenuOpen flipped; localStorage menu saved; scrollLock.lock() not called
   */
  it('toggleMenu() remembers the state on desktop', () => {
    spyOnProperty(window, 'innerWidth', 'get').and.returnValue(1280); // a desktop window, whatever the size of the test browser
    component.ngOnInit();
    const before = component.isMenuOpen;
    component.toggleMenu();
    expect(component.isMenuOpen).toBe(!before);
    expect(localStorage.getItem('admin_menu_open')).toBe(String(!before));
    expect(scrollLock.lock).not.toHaveBeenCalled();
  });

  /**
   * @description On mobile an open menu or account panel locks the page scroll; closing unlocks.
   * @input  mobile viewport; toggleAccountPanel(); closeAccountPanel()
   * @output scrollLock.lock() once, then unlock() once
   */
  it('locks scrolling for the mobile menu', () => {
    (component as any).isMobileViewport = true;
    component.isMenuOpen = false;
    component.toggleAccountPanel();
    expect(scrollLock.lock).toHaveBeenCalledTimes(1);
    component.closeAccountPanel();
    expect(scrollLock.unlock).toHaveBeenCalledTimes(1);
  });

  /**
   * @description A still-held scroll lock is released when the layout is destroyed.
   * @input  account panel open (locked); ngOnDestroy()
   * @output scrollLock.unlock() called
   */
  it('releases the scroll lock on destroy', () => {
    (component as any).isMobileViewport = true;
    component.isMenuOpen = false;
    component.toggleAccountPanel();
    component.ngOnDestroy();
    expect(scrollLock.unlock).toHaveBeenCalled();
  });

  /**
   * @description While the admin is shown, the confirmation dialog buttons follow the admin
   *   language; leaving the admin clears them (finding #20).
   * @input  layout created (translations emitted); language change; ngOnDestroy()
   * @output setDefaultLabels({ confirm: 'shared.confirm', cancel: 'shared.cancel' }) on create and on
   *   every language change; setDefaultLabels(null) on destroy
   */
  it('sets the admin labels of the confirmation dialog', () => {
    expect(ctx.confirm.setDefaultLabels).toHaveBeenCalledWith({ confirm: 'shared.confirm', cancel: 'shared.cancel' });
    const calls = ctx.confirm.setDefaultLabels.calls.count();
    ctx.i18n.translations$.next({});
    expect(ctx.confirm.setDefaultLabels.calls.count()).toBe(calls + 1);
    component.ngOnDestroy();
    expect(ctx.confirm.setDefaultLabels).toHaveBeenCalledWith(null);
  });

  /**
   * @description The header has no language switcher and no calendar button; the account panel
   *   switches the admin language (the panel stays open, the current language highlighted) and
   *   Escape closes it.
   * @input  render; open the account panel; click the English item; Escape.
   * @output no .header-lang-switcher / calendar link in the header; i18n.setLanguage('en'); panel
   *   open with English active (aria-pressed); dateLocale 'en-US'; after Escape closed.
   */
  it('switches the admin language in the account panel', () => {
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelector('.header-lang-switcher')).toBeNull();
    expect(el.querySelector('.admin-header a[href="/admin/core/calendar"]')).toBeNull();
    component.toggleAccountPanel();
    fixture.detectChanges();
    const items = Array.from(el.querySelectorAll('.account-panel .ap-lang-item')) as HTMLButtonElement[];
    const english = items.find(b => b.textContent!.includes('English'))!;
    english.click();
    fixture.detectChanges();
    expect(ctx.i18n.setLanguage).toHaveBeenCalledWith('en');
    expect(component.isAccountPanelOpen).toBeTrue();
    expect(component.currentLanguageCode).toBe('en');
    expect(english.getAttribute('aria-pressed')).toBe('true');
    expect(component.dateLocale).toBe('en-US');
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    expect(component.isAccountPanelOpen).toBeFalse();
  });

  /**
   * @description Logout clears permissions and goes to the login page; on error it still goes there.
   * @input  logout() succeeding, then logout() failing
   * @output clearPermissions() once; navigate(['/auth/login']) twice
   */
  it('logout() clears permissions and redirects', () => {
    component.logout();
    ctx.auth.logout.and.returnValue(throwError(() => new Error('x')));
    component.logout();
    expect(ctx.permissions.clearPermissions).toHaveBeenCalledTimes(1);
    expect(router.navigate).toHaveBeenCalledTimes(2);
    expect(router.navigate).toHaveBeenCalledWith(['/auth/login']);
  });

  /**
   * @description Menu groups follow the permissions ("a|b" = any of them); the sidebar renders the
   *   pages of the current module with their links.
   * @input  granted ['web-edit-website-view', 'shop-orders-view', 'core-legal-config-view',
   *         'project-portal-projects-view']; render the project portal.
   * @output web content, shop transactions, core legal groups visible; web business, shop catalog
   *   hidden; sidebar links /admin/project-portal/projects (no log page) + My account and the
   *   manual at the bottom.
   */
  it('shows menu groups by permission', () => {
    requiresApps('web', 'shop', 'project-portal');
    ctx.permissions.granted = new Set(['web-edit-website-view', 'shop-orders-view', 'core-legal-config-view', 'project-portal-projects-view']);
    const visible = (module: string, key: string) => component.isGroupVisible(navOf(module).find(g => g.key === key)!);
    expect(visible('web', 'web-content')).toBeTrue();
    expect(visible('shop', 'shop-transactions')).toBeTrue();
    expect(visible('core', 'core-legal')).toBeTrue();
    expect(visible('web', 'web-business')).toBeFalse();
    expect(visible('shop', 'shop-catalog')).toBeFalse();

    component.currentModule = 'project-portal';
    fixture.detectChanges();
    const links = Array.from((fixture.nativeElement as HTMLElement).querySelectorAll('.admin-nav a[href^="/admin/"]')).map(a => a.getAttribute('href'));
    expect(links).toEqual(['/admin/project-portal/projects', '/admin/core/personal-info', '/admin/intranet/knowledge-base']);
  });

  /**
   * @description My account (password, 2FA, language) is open to every signed-in user (VT-13):
   *   the own account in the header opens the account panel with the link, the bottom of the
   *   sidebar has the link in every module (no permission, not in the Users section), and the
   *   calendar stays the first core page for a user without permissions.
   * @input  logged in as admin without any permission; module shop then core; click the own
   *   account in the header; click My account in the panel.
   * @output the header button shows the e-mail (aria-expanded true after the click); panel links
   *   My account + calendar; bottom sidebar link to /admin/core/personal-info in the shop and the
   *   core, none inside a section; firstPage('core') = calendar; the panel closes on the link.
   */
  it('opens My account for every user', () => {
    requiresApps('shop');
    ctx.permissions.granted = new Set([]);
    component.ngOnInit();
    component.currentModule = 'shop';
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const bottom = () => el.querySelector('.nav-group--bottom a.account-nav-item');
    expect(bottom()?.getAttribute('href')).toBe('/admin/core/personal-info');
    expect(bottom()?.textContent).toContain('admin-layout.nav_my_account');
    component.currentModule = 'core';
    fixture.detectChanges();
    expect(bottom()?.getAttribute('href')).toBe('/admin/core/personal-info');
    expect(el.querySelectorAll('.admin-nav a[href="/admin/core/personal-info"]').length).toBe(1);
    // Without permissions the first core page is the calendar (no permission either).
    expect(TestBed.inject(AdminModulesService).firstPage('core')!.path).toBe('calendar');

    const account = el.querySelector('button.header-user') as HTMLButtonElement;
    expect(account.textContent).toContain('admin@example.test');
    account.click();
    fixture.detectChanges();
    expect(account.getAttribute('aria-expanded')).toBe('true');
    const links = Array.from(el.querySelectorAll('.account-panel .ap-links a')) as HTMLAnchorElement[];
    expect(links.map(a => a.getAttribute('href'))).toEqual(['/admin/core/personal-info', '/admin/core/calendar']);
    links[0].click();
    expect(component.isAccountPanelOpen).toBeFalse();
  });

  /**
   * @description After logout the role is cleared.
   * @input  isLoggedIn$ emits false
   * @output isLoggedIn false; userRole null
   */
  it('clears the role when logged out', () => {
    component.ngOnInit();
    ctx.auth.isLoggedIn$.next(false);
    expect(component.isLoggedIn).toBeFalse();
    expect(component.userRole).toBeNull();
  });

  /**
   * @description The layout renders without errors (shell, router outlet).
   * @input  detectChanges()
   * @output router-outlet present
   */
  it('renders the shell', fakeAsync(() => {
    fixture.detectChanges();
    tick(1000);
    expect(fixture.nativeElement.querySelector('router-outlet')).not.toBeNull();
    fixture.destroy();
  }));
  /**
   * @description Viewport changes: starting on mobile closes the menu; growing restores the
   *   saved state, shrinking closes menu + actions; the same size does nothing.
   * @input width 500 + init; resize to 1200 (saved 'false'); resize 1200 again; resize to 500.
   * @output closed + mobile; isMenuOpen false (saved); unchanged; closed, actions closed, scroll unlocked.
   */
  it('adapts the menu to viewport changes', () => {
    const width = spyOnProperty(window, 'innerWidth', 'get').and.returnValue(500);
    localStorage.setItem('admin_menu_open', 'true');
    component.ngOnInit();
    expect([component.isMenuOpen, (component as any).isMobileViewport]).toEqual([false, true]);

    component.toggleAccountPanel();
    expect(component.isAccountPanelOpen).toBeTrue();
    expect(scrollLock.lock).toHaveBeenCalledTimes(1);
    component.closeAccountPanel();
    expect(scrollLock.unlock).toHaveBeenCalledTimes(1);

    localStorage.setItem('admin_menu_open', 'false');
    width.and.returnValue(1200);
    component.onWindowResize();
    expect([(component as any).isMobileViewport, component.isMenuOpen]).toEqual([false, false]);
    localStorage.removeItem('admin_menu_open');
    component.onWindowResize();
    expect(component.isMenuOpen).toBeFalse();

    width.and.returnValue(500);
    component.toggleAccountPanel();
    component.onWindowResize();
    expect([(component as any).isMobileViewport, component.isMenuOpen, component.isAccountPanelOpen]).toEqual([true, false, false]);
    width.and.returnValue(1200);
    component.onWindowResize();
    expect(component.isMenuOpen).toBeTrue();
  });

  /**
   * @description Mobile: a menu link closes the menu, resizing by drag is disabled; desktop:
   *   links keep the menu open.
   * @input width 500: menu open + onLinkClick; startResizing. width 1200: onLinkClick.
   * @output menu closed, no resizing (preventDefault not called); desktop menu stays open.
   */
  it('handles links and resizing on mobile', () => {
    const width = spyOnProperty(window, 'innerWidth', 'get').and.returnValue(500);
    component.ngOnInit();
    component.toggleMenu();
    expect(component.isMenuOpen).toBeTrue();
    component.onLinkClick();
    expect(component.isMenuOpen).toBeFalse();
    const event = jasmine.createSpyObj<MouseEvent>('MouseEvent', ['preventDefault']);
    component.startResizing(event);
    expect(event.preventDefault).not.toHaveBeenCalled();
    component.onMouseMove({ clientX: 300 } as MouseEvent);
    component.onMouseUp();
    expect(localStorage.getItem('admin_sidebar_width')).toBeNull();

    width.and.returnValue(1200);
    component.isMenuOpen = true;
    component.onLinkClick();
    expect(component.isMenuOpen).toBeTrue();
  });

  /**
   * @description Navigation events switch the module; the current language; failed logout still
   *   goes to the login page.
   * @input NavigationEnd to /admin/shop/orders; logout() error.
   * @output module 'shop' stored; language cz, dateLocale cs-CZ; navigate login, permissions kept.
   */
  it('follows navigation, the language and a failed logout', async () => {
    requiresApps('shop');
    component.ngOnInit();
    router.resetConfig([{ path: '**', component: AdminLayoutComponent }]);
    await router.navigateByUrl('/admin/shop/orders');
    expect(component.currentModule).toBe('shop');
    expect(localStorage.getItem('admin_current_module')).toBe('shop');

    expect(component.currentLanguageCode).toBe('cz');
    expect(component.dateLocale).toBe('cs-CZ');

    ctx.auth.logout.and.returnValue(throwError(() => new Error('x')));
    component.logout();
    expect(router.navigate).toHaveBeenCalledWith(['/auth/login']);
    expect(ctx.permissions.clearPermissions).not.toHaveBeenCalled();
  });

  /**
   * @description Every menu group appears exactly with the permissions of its pages; the core
   *   overview group always (calendar and applications need no permission; My account is at the
   *   bottom, not in a group); the role-only edit roles page only for the sysadmin.
   * @input Each permission of a page granted alone (admin role); no permission; sysadmin.
   * @output The groups holding a page with that permission (+ the always-visible ones) shown, all
   *   others hidden; edit roles only for the sysadmin.
   */
  it('shows every menu group only with its permission', () => {
    requiresApps('web', 'shop', 'project-portal');
    const modules = ['core', 'web', 'shop', 'project-portal'];
    const groups = modules.flatMap(module => navOf(module));
    const always = groups.filter(g => g.items.some(i => i.permission === null && !i.sysadminOnly)).map(g => g.key);
    expect(always).toEqual(['core-overview']);
    const permissions = [...new Set(groups.flatMap(g => g.items.flatMap(i => i.permission?.split('|') ?? [])))];
    for (const permission of permissions) {
      ctx.permissions.granted = new Set([permission]);
      const expected = groups.filter(g => always.includes(g.key) || g.items.some(i => i.permission?.split('|').includes(permission))).map(g => g.key);
      expect(groups.filter(g => component.isGroupVisible(g)).map(g => g.key)).withContext(permission).toEqual(expected);
    }
    const editRoles = navOf('core').flatMap(g => g.items).find(i => i.path === 'edit-roles')!;
    ctx.permissions.granted = new Set();
    expect(component.canOpen(editRoles)).toBeFalse();
    ctx.auth.session.role = 'sysadmin';
    expect(component.canOpen(editRoles)).toBeTrue();
  });

  /**
   * @description Menu sections: expanded by default; the chevron collapses / expands a section and
   *   the choice is stored; a new layout reads it; opening a page of a collapsed section expands
   *   it; the narrow (closed) desktop menu shows every item.
   * @input  desktop window (1280 px); sysadmin in core; click the "System" title; new instance;
   *         onGroupActive('core-system', true); collapse again + isMenuOpen false.
   * @output aria-expanded true -> false, items hidden, storage ["core-system"]; restored collapsed;
   *         expanded again + storage []; closed menu: items not hidden.
   */
  it('collapses and remembers menu sections', () => {
    spyOnProperty(window, 'innerWidth', 'get').and.returnValue(1280); // a desktop window (a narrow one closes the menu)
    ctx.auth.session.role = 'sysadmin';
    ctx.permissions.granted = new Set(['view-core']);
    component.ngOnInit();
    component.currentModule = 'core';
    component.isMenuOpen = true;
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const title = () => el.querySelector('button[aria-controls="nav-group-core-system"]') as HTMLButtonElement;
    const items = () => el.querySelector('#nav-group-core-system') as HTMLElement;

    expect(title().getAttribute('aria-expanded')).toBe('true');
    expect(items().classList).not.toContain('nav-group-items--collapsed');
    title().click();
    fixture.detectChanges();
    expect(title().getAttribute('aria-expanded')).toBe('false');
    expect(items().classList).toContain('nav-group-items--collapsed');
    expect(JSON.parse(localStorage.getItem(NAV_COLLAPSED_STORAGE_KEY)!)).toEqual(['core-system']);

    const second = TestBed.createComponent(AdminLayoutComponent).componentInstance;
    second.ngOnInit();
    expect(second.isGroupExpanded('core-system')).toBeFalse();
    expect(second.isGroupExpanded('core-users')).toBeTrue();

    component.onGroupActive('core-system', true);
    fixture.detectChanges();
    expect(component.isGroupExpanded('core-system')).toBeTrue();
    expect(JSON.parse(localStorage.getItem(NAV_COLLAPSED_STORAGE_KEY)!)).toEqual([]);
    component.onGroupActive('core-users', false);
    expect(component.isGroupExpanded('core-users')).toBeTrue();

    component.toggleGroup('core-system');
    component.isMenuOpen = false;
    fixture.detectChanges();
    expect(items().classList).not.toContain('nav-group-items--collapsed');
    fixture.destroy();
  });

  /**
   * @description A broken or unavailable storage never breaks the menu: everything is expanded and
   *   collapsing still works for the open page.
   * @input  stored '{"x":1}', then 'not json'; then getItem / setItem throwing; toggleGroup() twice.
   * @output empty set each time; collapse and expand work without an error.
   */
  it('survives a broken storage of the menu sections', () => {
    requiresApps('web');
    localStorage.setItem(NAV_COLLAPSED_STORAGE_KEY, '{"x":1}');
    component.ngOnInit();
    expect(component.collapsedGroups.size).toBe(0);
    localStorage.setItem(NAV_COLLAPSED_STORAGE_KEY, 'not json');
    component.ngOnInit();
    expect(component.collapsedGroups.size).toBe(0);

    spyOn(localStorage, 'getItem').and.throwError('blocked');
    spyOn(localStorage, 'setItem').and.throwError('blocked');
    expect((component as any).readCollapsedGroups().size).toBe(0);
    expect(() => component.toggleGroup('web-content')).not.toThrow();
    expect(component.isGroupExpanded('web-content')).toBeFalse();
    component.toggleGroup('web-content');
    expect(component.isGroupExpanded('web-content')).toBeTrue();
  });

  /**
   * @description The header shows the own profile photo, the default image without one or when
   *   logged out.
   * @input  no photo; avatarUrl$ emits a URL; logged out.
   * @output default svg; img with the URL in the header and the account panel; default svg.
   */
  it('shows the own profile photo in the header', () => {
    component.ngOnInit();
    component.isAccountPanelOpen = true;
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelector('.header-user-avatar svg.user-avatar--default')).not.toBeNull();

    ctx.auth.avatarUrl$.next('data:image/gif;base64,R0lGODlhAQABAAAAACw=');
    fixture.detectChanges();
    expect(component.avatarUrl).toContain('data:image/gif');
    expect((el.querySelector('.header-user-avatar img') as HTMLImageElement).src).toContain('data:image/gif');
    expect(el.querySelector('.ap-user-icon img')).not.toBeNull();

    ctx.auth.isLoggedIn$.next(false);
    fixture.detectChanges();
    expect(el.querySelector('.header-user-avatar img')).toBeNull();
    fixture.destroy();
  });

  /**
   * @description A navigation to another page scrolls the content area back to the top; a change
   *   of only the query (filter, page number) keeps the position.
   * @input  scrollContentToTop('/admin/a'), ('/admin/a?page=2'), ('/admin/b#x').
   * @output scrollTo called for /admin/a and /admin/b only.
   */
  it('scrolls the content to the top on a new page', () => {
    fixture.detectChanges();
    const main = fixture.nativeElement.querySelector('main.admin-content') as HTMLElement;
    const scrollTo = spyOn(main, 'scrollTo') as jasmine.Spy;
    (component as any).scrollContentToTop('/admin/a');
    (component as any).scrollContentToTop('/admin/a?page=2');
    (component as any).scrollContentToTop('/admin/b#x');
    expect(scrollTo).toHaveBeenCalledTimes(2);
    expect(scrollTo).toHaveBeenCalledWith({ top: 0, left: 0 });
    fixture.destroy();
  });
  /**
   * @description The bottom of the sidebar holds My account, the manual ("Nápověda") and sign-out -
   *   the manual is not in the header and not in the account panel (the sidebar is on mobile
   *   too); the help of one page is the "?" in its own header (PageHelpComponent).
   * @input Rendered layout; account panel open.
   * @output bottom items: account, help (text 'admin-layout.wiki_label', href
   *   /admin/intranet/knowledge-base), logout; no help link in the header or the account panel.
   */
  it('opens the manual from the bottom of the sidebar', () => {
    component.isAccountPanelOpen = true;
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const bottom = Array.from(el.querySelectorAll('.nav-group--bottom a')) as HTMLAnchorElement[];
    const kind = (a: HTMLAnchorElement) => a.classList.contains('account-nav-item') ? 'account'
      : a.classList.contains('help-nav-item') ? 'help' : a.classList.contains('logout-nav-item') ? 'logout' : '?';
    expect(bottom.map(kind)).toEqual(['account', 'help', 'logout']);
    expect(bottom[1].textContent?.trim()).toBe('admin-layout.wiki_label');
    expect(bottom[1].getAttribute('href')).toBe('/admin/intranet/knowledge-base');
    const kb = '/admin/intranet/knowledge-base';
    expect(Array.from(el.querySelectorAll('.admin-header a, .account-panel a')).some(a => a.getAttribute('href') === kb)).toBeFalse();
    fixture.destroy();
  });

  /**
   * @description Keyboard of the module switcher: arrow down opens the menu and focuses the
   *   current module, arrows move round, End goes to the last item (the link to all
   *   applications), Escape closes and returns the focus to the button.
   * @input sysadmin with web; module 'web'; ArrowDown on the button; ArrowDown, End, Escape in the menu.
   * @output menu open, focus on the web item; next item (round); the 'all applications' link;
   *   menu closed, focus on the button.
   */
  it('lets the keyboard use the module switcher', fakeAsync(() => {
    requiresApps('web');
    ctx.auth.session.role = 'sysadmin';
    component.currentModule = 'web';
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    document.body.appendChild(el);
    const button = el.querySelector('.apps-switcher-btn') as HTMLButtonElement;
    button.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
    fixture.detectChanges();
    tick();
    expect(component.isAppsMenuOpen).toBeTrue();
    const items = Array.from(el.querySelectorAll<HTMLElement>('.apps-menu [role="menuitem"]'));
    const webIndex = items.findIndex(i => i.classList.contains('active'));
    expect(document.activeElement).toBe(items[webIndex]);

    const menu = el.querySelector('.apps-menu') as HTMLElement;
    menu.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
    expect(document.activeElement).toBe(items[(webIndex + 1) % items.length]);
    menu.dispatchEvent(new KeyboardEvent('keydown', { key: 'End', bubbles: true }));
    expect(document.activeElement).toBe(items[items.length - 1]);
    expect(items[items.length - 1].classList).toContain('apps-menu-all');
    menu.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    fixture.detectChanges();
    expect(component.isAppsMenuOpen).toBeFalse();
    expect(document.activeElement).toBe(button);
    el.remove();
    fixture.destroy();
  }));

  /**
   * @description Unread badges: the layout starts the notifications for a signed-in user and stops
   *   them on logout; a page of the sidebar shows its number (link of the page), the core tab and
   *   the application switcher their totals ("99+" above 99), a collapsed section the sum of its
   *   pages; a click on the page marks it seen; the menu button shows a dot while the menu is
   *   closed; the label (tooltip + screen reader) names the kind and its count.
   * @input  web inquiries 3, core security events 120; module web; collapse the section of the
   *   inquiries (as a large module with sections); close the menu; logout.
   * @output start(); item badge '3' with aria label; switcher button '99+' (all modules); its menu:
   *   core '99+', web '3'; section badge '3';
   *   markSeenLink('/admin/web/user-request'); dot on the menu button; stop().
   */
  it('shows unread badges in the menu and the module switcher', () => {
    requiresApps('web');
    ctx.permissions.granted = new Set(['view-web', 'web-user-requests-view', 'view-core', 'core-security-view']);
    const notifications = TestBed.inject(AdminNotificationsService);
    spyOn(notifications, 'start');
    spyOn(notifications, 'stop');
    spyOn(notifications, 'markSeenLink');
    fixture.detectChanges();
    expect(notifications.start).toHaveBeenCalled();

    notifications.kinds.set([
      { kind: 'web_inquiries', module: 'web', link: '/admin/web/user-request', count: 3 },
      { kind: 'core_security_events', module: 'core', link: '/admin/core/security-events', count: 120 },
    ]);
    component.currentModule = 'web';
    component.isMenuOpen = true;
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const link = el.querySelector('.admin-nav a[href="/admin/web/user-request"]') as HTMLAnchorElement;
    const badge = link.querySelector('app-nav-badge') as HTMLElement;
    expect(badge.querySelector('.nb-count')!.textContent!.trim()).toBe('3');
    expect(badge.querySelector('.nb-dot')).toBeNull();
    expect(badge.getAttribute('aria-label')).toBe('notifications.kind_generic: 3');
    expect(badge.getAttribute('title')).toBe('notifications.kind_generic: 3');
    expect(el.querySelectorAll('.admin-nav .nb-count').length).toBe(1);
    expect(el.querySelector('.apps-switcher-btn .nb-count')!.textContent!.trim()).toBe('99+');
    component.toggleAppsMenu();
    fixture.detectChanges();
    expect(Array.from(el.querySelectorAll('.apps-menu-item .nb-count')).map(b => b.textContent!.trim())).toEqual(['99+', '3']);
    component.closeAppsMenu();
    fixture.detectChanges();
    expect(el.querySelector('.menu-toggle-btn .unread-dot')).toBeNull();

    link.click();
    expect(notifications.markSeenLink).toHaveBeenCalledWith('/admin/web/user-request');

    // Section titles exist only in a large module (a small one is a flat list) - simulate one.
    spyOnProperty(component, 'isFlatNav').and.returnValue(false);
    const group = navOf('web').find(g => g.items.some(i => i.path === 'user-request'))!;
    component.toggleGroup(group.key);
    fixture.detectChanges();
    expect(el.querySelector(`button[aria-controls="nav-group-${group.key}"] .nb-count`)!.textContent!.trim()).toBe('3');

    component.isMenuOpen = false;
    fixture.detectChanges();
    expect(el.querySelector('.menu-toggle-btn .unread-dot')).not.toBeNull();

    component.logout();
    expect(notifications.stop).toHaveBeenCalled();
    fixture.destroy();
  });

  /**
   * @description Attention badges: texts missing in a language are an orange DOT (no number) at
   *   the text editor page, the module in the switcher menu and the switcher button; the dot of
   *   the closed menu is orange too. With unread records the red number shows and the orange dot
   *   stays next to it (the attention never gets lost); the menu dot turns red.
   * @input web texts missing 4 (attention); module web; close the menu; then inquiries 1.
   * @output page: dot, no number, label 'notifications.kind_generic: 4'; switcher dot; orange
   *   menu dot; with the inquiry the switcher shows red '1' + the dot, the menu dot red.
   */
  it('shows things needing attention in orange', () => {
    requiresApps('web');
    ctx.permissions.granted = new Set(['view-web', 'web-edit-website-view', 'web-user-requests-view', 'view-core', 'core-view-welcome-page']);
    const notifications = TestBed.inject(AdminNotificationsService);
    spyOn(notifications, 'start');
    fixture.detectChanges();

    notifications.kinds.set([
      { kind: 'web_texts_missing', module: 'web', link: '/admin/web/edit-website', count: 4, attention: true },
      { kind: 'web_inquiries', module: 'web', link: '/admin/web/user-request', count: 0 },
    ]);
    component.currentModule = 'web';
    component.isMenuOpen = true;
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const badge = el.querySelector('.admin-nav a[href="/admin/web/edit-website"] app-nav-badge') as HTMLElement;
    expect(badge.querySelector('.nb-count')).toBeNull();
    expect(badge.querySelector('.nb-dot')).not.toBeNull();
    expect(badge.getAttribute('aria-label')).toBe('notifications.kind_generic: 4');
    const switcher = el.querySelector('.apps-switcher-btn app-nav-badge') as HTMLElement;
    expect(switcher.querySelector('.nb-dot')).not.toBeNull();
    expect(switcher.querySelector('.nb-count')).toBeNull();
    component.toggleAppsMenu();
    fixture.detectChanges();
    const webItem = Array.from(el.querySelectorAll('.apps-menu-item')).find(i => i.classList.contains('active'))!;
    expect(webItem.querySelector('.nb-dot')).not.toBeNull();
    component.closeAppsMenu();

    component.isMenuOpen = false;
    fixture.detectChanges();
    expect(el.querySelector('.menu-toggle-btn .unread-dot')!.classList).toContain('unread-dot--attention');

    notifications.kinds.update(kinds => kinds.map(k => (k.kind === 'web_inquiries' ? { ...k, count: 1 } : k)));
    fixture.detectChanges();
    const both = el.querySelector('.apps-switcher-btn app-nav-badge') as HTMLElement;
    expect(both.querySelector('.nb-count')!.textContent!.trim()).toBe('1');
    expect(both.querySelector('.nb-dot')).not.toBeNull();
    expect(el.querySelector('.menu-toggle-btn .unread-dot')!.classList).not.toContain('unread-dot--attention');
    fixture.destroy();
  });

  /**
   * @description Mobile header: the right button is the own avatar (not a second ☰) and opens the
   *   account panel - account, My account, calendar, language, sign-out; no clock and no
   *   module switching in it (the switcher is in the middle of the header).
   * @input signed-in sysadmin; open the account panel; click its sign-out.
   * @output avatar in .account-toggle, aria-expanded true; links My account + calendar; languages
   *   listed; no module switcher in the panel; sign-out closes the panel and logs out.
   */
  it('opens the account panel from the avatar on mobile', () => {
    ctx.auth.session.role = 'sysadmin';
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const toggle = el.querySelector('.account-toggle') as HTMLButtonElement;
    expect(toggle.querySelector('app-user-avatar')).not.toBeNull();
    expect(toggle.querySelector('svg line')).toBeNull();
    toggle.click();
    fixture.detectChanges();
    expect(toggle.getAttribute('aria-expanded')).toBe('true');
    const links = Array.from(el.querySelectorAll('.account-panel .ap-links a')).map(a => a.getAttribute('href'));
    expect(links).toEqual(['/admin/core/personal-info', '/admin/core/calendar']);
    expect(el.querySelectorAll('.account-panel .ap-lang-item').length).toBeGreaterThan(1);
    expect(el.querySelector('.account-panel .apps-menu-item')).toBeNull();
    spyOn(component, 'logout');
    (el.querySelector('.ap-logout') as HTMLButtonElement).click();
    expect(component.logout).toHaveBeenCalled();
    expect(component.isAccountPanelOpen).toBeFalse();
    fixture.destroy();
  });

  /**
   * @description Optional core pages switched off in the repository: the account panel has no calendar
   *   and no languages (a single one is no choice), the switcher no page of all applications, the
   *   sidebar none of the pages.
   * @input calendar, apps and languages off; sysadmin with the only language cz; account panel; switcher.
   * @output panel links only My account, no .ap-lang; no .apps-menu-all; no link of the three pages.
   */
  it('has no links of the switched-off core pages', () => {
    fixture.destroy();
    for (const page of ['calendar', 'apps', 'languages'] as const) switchCorePage(page, false);
    ctx.i18n.availableLanguages = ctx.i18n.availableLanguages.slice(0, 1);
    ctx.auth.session.role = 'sysadmin';
    fixture = TestBed.createComponent(AdminLayoutComponent);
    component = fixture.componentInstance;
    component.currentModule = 'core';
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    (el.querySelector('.account-toggle') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(Array.from(el.querySelectorAll('.account-panel .ap-links a')).map(a => a.getAttribute('href'))).toEqual(['/admin/core/personal-info']);
    expect(el.querySelector('.ap-lang, .ap-lang-label')).toBeNull();
    (el.querySelector('.account-panel-backdrop') as HTMLElement).click();
    (el.querySelector('.apps-switcher-btn') as HTMLButtonElement | null)?.click();
    fixture.detectChanges();
    expect(el.querySelector('.apps-menu-all')).toBeNull();
    const links = Array.from(el.querySelectorAll('a')).map(a => a.getAttribute('href') ?? '');
    expect(links.filter(href => /core\/(calendar|apps|languages)$/.test(href))).toEqual([]);
    expect(links).toContain('/admin/core/logs');
    fixture.destroy();
  });

  /**
   * @description "Nahlásit chybu" of the account panel: only when the support is connected; it opens the
   *   support with the current page and closes the panel.
   * @input The panel without and with the connection; a click.
   * @output No item; the item; support.open(url); the panel closed.
   */
  it('offers to report a problem when the support is connected', () => {
    fixture.detectChanges();
    component.toggleAccountPanel();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.ap-link-btn')).toBeNull();
    component.support.available.set(true);
    fixture.detectChanges();
    const open = spyOn(component.support, 'open');
    (fixture.nativeElement.querySelector('.ap-link-btn') as HTMLButtonElement).click();
    expect(open).toHaveBeenCalledOnceWith(router.url);
    expect(component.isAccountPanelOpen).toBeFalse();
  });
});
