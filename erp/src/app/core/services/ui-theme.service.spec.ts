/**
 * @file ui-theme.service.spec.ts
 * @path src/app/core/services/ui-theme.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of UiThemeService - the colour mode of the administration / the client
 *   portal: `data-theme="dark"` on <html> only while the layout of the part is shown, the last mode
 *   kept in this browser, unknown values light, the light suspension for an export, and the dark
 *   values of the colour tokens (tokens.css is loaded by the test build).
 * @dependencies DOCUMENT, localStorage, src/styles.css (tokens.css) of the test build.
 */

import { TestBed } from '@angular/core/testing';
import { UI_THEME_ATTRIBUTE, UiThemeService, uiThemeOf } from './ui-theme.service';

describe('UiThemeService', () => {
  const html = document.documentElement;
  let service: UiThemeService;

  beforeEach(() => {
    localStorage.removeItem('ui-theme:admin');
    localStorage.removeItem('ui-theme:portal');
    html.removeAttribute(UI_THEME_ATTRIBUTE);
    TestBed.configureTestingModule({});
    service = TestBed.inject(UiThemeService);
  });

  afterEach(() => {
    html.removeAttribute(UI_THEME_ATTRIBUTE);
    localStorage.removeItem('ui-theme:admin');
    localStorage.removeItem('ui-theme:portal');
  });

  /**
   * @description Dark only while the part is shown: set before / after attach, detach of the part,
   *   detach of another part ignored, the mode of the other part does not count.
   * @input setTheme(admin, dark); attach(admin); detach(portal); setTheme(portal, dark) + light admin; detach(admin).
   * @output no attribute → dark → still dark → none (admin light) → none.
   */
  it('puts the dark mode on <html> only while its part is shown', () => {
    service.setTheme('admin', 'dark');
    expect(html.hasAttribute(UI_THEME_ATTRIBUTE)).toBeFalse();
    service.attach('admin');
    expect(html.getAttribute(UI_THEME_ATTRIBUTE)).toBe('dark');
    expect(service.isDark).toBeTrue();
    service.detach('portal');
    expect(html.getAttribute(UI_THEME_ATTRIBUTE)).toBe('dark');
    service.setTheme('portal', 'dark');
    service.setTheme('admin', 'light');
    expect(html.hasAttribute(UI_THEME_ATTRIBUTE)).toBeFalse();
    service.setTheme('admin', 'dark');
    service.detach('admin');
    expect(html.hasAttribute(UI_THEME_ATTRIBUTE)).toBeFalse();
  });

  /**
   * @description The mode of each part is kept in this browser and read by a new service; anything
   *   unknown is light.
   * @input setTheme(admin, dark), (portal, 'neon'); new service.
   * @output storage dark / light; theme(admin) dark, theme(portal) light; uiThemeOf(null) light.
   */
  it('remembers the last mode of each part in this browser', () => {
    service.setTheme('admin', 'dark');
    service.setTheme('portal', 'neon');
    expect(localStorage.getItem('ui-theme:admin')).toBe('dark');
    expect(localStorage.getItem('ui-theme:portal')).toBe('light');

    const fresh = TestBed.runInInjectionContext(() => new UiThemeService());
    expect(fresh.theme('admin')()).toBe('dark');
    expect(fresh.theme('portal')()).toBe('light');
    expect(uiThemeOf(null)).toBe('light');
    expect(uiThemeOf('dark')).toBe('dark');
  });

  /**
   * @description An export draws light: suspend() removes the dark mode until every suspension
   *   ends; calling the restore twice counts once.
   * @input dark admin shown; two suspensions; restore the first twice; restore the second.
   * @output none, none, dark.
   */
  it('suspends the dark mode for an export', () => {
    service.setTheme('admin', 'dark');
    service.attach('admin');
    const first = service.suspend();
    const second = service.suspend();
    expect(html.hasAttribute(UI_THEME_ATTRIBUTE)).toBeFalse();
    first();
    first();
    expect(html.hasAttribute(UI_THEME_ATTRIBUTE)).toBeFalse();
    second();
    expect(html.getAttribute(UI_THEME_ATTRIBUTE)).toBe('dark');
  });

  /**
   * @description tokens.css: the dark mode gives the colour tokens their dark values (a surface
   *   dark, the text light) and asks the browser for dark controls; without it the light values.
   * @input <html> without / with data-theme="dark".
   * @output --color-white #ffffff / #1c1c1f; --color-zinc-900 #18181b / #e4e4e7 (no pure white); color-scheme dark.
   */
  it('gives the colour tokens their dark values', () => {
    const token = (name: string) => getComputedStyle(html).getPropertyValue(name).trim().toLowerCase();
    expect([token('--color-white'), token('--color-zinc-900')]).toEqual(['#ffffff', '#18181b']);
    service.setTheme('admin', 'dark');
    service.attach('admin');
    expect([token('--color-white'), token('--color-zinc-900')]).toEqual(['#1c1c1f', '#e4e4e7']);
    expect(getComputedStyle(html).colorScheme).toBe('dark');
  });
});
