/**
 * @file ui-theme.service.ts
 * @path src/app/core/services/ui-theme.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Colour mode (light / dark) of the administration and of the client project portal.
 *   Each account chooses it for itself - an admin account in My account → Preferences
 *   (`users.ui_theme`, sent with every session answer), a client account in the portal My account
 *   (`account.ui_theme`) - so it follows the account to every browser. The mode is the attribute
 *   `data-theme="dark"` on <html>: `tokens.css` gives the colour tokens their dark values under it,
 *   the layout never changes. The attribute is set ONLY while the admin layout or the portal layout
 *   is shown (attach / detach) - the public web, the e-shop and the sign-in pages are never dark.
 * @note The last known mode of each part is kept in this browser (localStorage, a display
 *   preference - no consent needed) so a reload starts in it before the session answer arrives;
 *   the account's stored value then wins.
 * @usage
 *   - AuthService.startSession(): `setTheme('admin', user.ui_theme)`;
 *   - AdminLayoutComponent / PortalLayoutComponent: `attach(part)` on init, `detach(part)` on destroy;
 *   - My account (admin / portal): `setTheme(part, mode)` + save it to the API;
 *   - a PDF / image export that must look light: `const restore = suspend(); … restore();`.
 * @dependencies DOCUMENT (the <html> element), localStorage.
 */

import { DOCUMENT } from '@angular/common';
import { Injectable, Signal, WritableSignal, inject, signal } from '@angular/core';

/** Colour mode of an account. */
export type UiTheme = 'light' | 'dark';

/** Part of the app that follows the colour mode of its account. */
export type UiThemePart = 'admin' | 'portal';

/** Both modes, light first (the default). */
export const UI_THEMES: readonly UiTheme[] = ['light', 'dark'];

/** Attribute of <html> the dark values of tokens.css hang on. */
export const UI_THEME_ATTRIBUTE = 'data-theme';

/** localStorage key of the last known mode of a part. */
const storageKey = (part: UiThemePart): string => `ui-theme:${part}`;

/**
 * @description A value from the API or the storage as a mode - anything unknown is light.
 * @param value Stored value.
 */
export function uiThemeOf(value: unknown): UiTheme {
  return value === 'dark' ? 'dark' : 'light';
}

@Injectable({ providedIn: 'root' })
export class UiThemeService {
  private readonly doc = inject(DOCUMENT);

  /** Mode of each part (the last known one until the account's value arrives). */
  private readonly modes: Record<UiThemePart, WritableSignal<UiTheme>> = {
    admin: signal(this.read('admin')),
    portal: signal(this.read('portal')),
  };

  /** Part whose layout is shown (null = a public page - never dark). */
  private shown: UiThemePart | null = null;

  /** Open suspensions (an export draws in the light mode). */
  private suspended = 0;

  /**
   * @description Mode of a part (for the switch of My account).
   * @param part admin | portal.
   */
  theme(part: UiThemePart): Signal<UiTheme> {
    return this.modes[part].asReadonly();
  }

  /**
   * @description Sets the mode of a part (from the session answer or the switch) and remembers it
   *   in this browser; shown at once when the part is on the screen.
   * @param part admin | portal.
   * @param value light | dark (anything else = light).
   */
  setTheme(part: UiThemePart, value: unknown): void {
    const mode = uiThemeOf(value);
    this.modes[part].set(mode);
    this.write(part, mode);
    this.apply();
  }

  /**
   * @description The layout of a part is shown - its mode applies to the whole page.
   * @param part admin | portal.
   */
  attach(part: UiThemePart): void {
    this.shown = part;
    this.apply();
  }

  /**
   * @description The layout of a part is gone (a public page, the sign-in) - back to light.
   * @param part admin | portal (ignored when another part is shown meanwhile).
   */
  detach(part: UiThemePart): void {
    if (this.shown !== part) return;
    this.shown = null;
    this.apply();
  }

  /**
   * @description Light mode for a moment (a PDF export draws the page as it is printed).
   * @returns Function that ends this suspension.
   */
  suspend(): () => void {
    this.suspended++;
    this.apply();
    let done = false;
    return () => {
      if (done) return;
      done = true;
      this.suspended--;
      this.apply();
    };
  }

  /** @description Whether the page is drawn dark right now. */
  get isDark(): boolean {
    return this.doc.documentElement.getAttribute(UI_THEME_ATTRIBUTE) === 'dark';
  }

  /** @description Puts the mode of the shown part on <html> (or removes it). */
  private apply(): void {
    const html = this.doc.documentElement;
    const dark = this.shown !== null && this.suspended === 0 && this.modes[this.shown]() === 'dark';
    if (dark) {
      html.setAttribute(UI_THEME_ATTRIBUTE, 'dark');
    } else {
      html.removeAttribute(UI_THEME_ATTRIBUTE);
    }
  }

  /** @description Last known mode of a part in this browser (light without storage). */
  private read(part: UiThemePart): UiTheme {
    try {
      return uiThemeOf(localStorage.getItem(storageKey(part)));
    } catch {
      return 'light';
    }
  }

  /** @description Remembers the mode of a part in this browser (a full storage is ignored). */
  private write(part: UiThemePart, mode: UiTheme): void {
    try {
      localStorage.setItem(storageKey(part), mode);
    } catch {
      // storage unavailable (private mode, quota) - the account's value still comes with the session
    }
  }
}
