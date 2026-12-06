/**
 * @file web-layout.component.ts
 * @path src/app/apps/web/public/web-layout/web-layout.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Layout container for all public-facing web pages, providing a consistent structure with shared header and footer components.
 * @dependencies
 * - PublicHeaderComponent: Displays top-level navigation.
 * - PublicFooterComponent: Displays site-wide legal and contact information.
 * - CookieConsentComponent: Global cookie consent bar.
 * - AnalyticsService: Google Analytics 4 + Consent Mode v2 - started here, because this layout
 *   wraps the whole public web regardless of the current subpage.
 * - SeoService: meta description, canonical, og:* and JSON-LD from the site settings.
 * - LanguageSuggestionComponent: one-time offer of the visitor's own language (dark look).
 * - PageEmbedsComponent: the parts of other applications placed at the end of the page (core
 *   EmbedRegistry - WebApp::embedPages(); e.g. the reservation form), by the key of the page.
 */

import { Component, OnInit, inject } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { NavigationEnd, Router, RouterOutlet } from '@angular/router';
import { filter, map } from 'rxjs';
import { PageEmbedsComponent } from '../../../../public/page-embeds/page-embeds.component';
import { stripLanguagePrefix } from '../../../../shared/utils/language-url';
import { PublicHeaderComponent } from '../components/public-header/public-header.component';
import { PublicFooterComponent } from '../components/public-footer/public-footer.component';
import { AnalyticsService } from '../../../../shared/services/analytics.service';
import { SeoService } from '../../../../shared/services/seo.service';
import { CookieConsentComponent } from '../../../../public/legal/cookie-consent/cookie-consent.component';
import { LanguageSuggestionComponent } from '../../../../shared/components/language-suggestion/language-suggestion.component';
/**
 * @description Main layout wrapper for the web application's public pages.
 * @usage Used in app.routes.ts to define the structure for all children routes under the root path.
 * @note Implements logic to manage global scrolling state based on navigation menu visibility.
 */
@Component({
  selector: 'app-web-layout',
  standalone: true,
  imports: [
    RouterOutlet,
    PublicHeaderComponent,
    PublicFooterComponent,
    CookieConsentComponent,
    LanguageSuggestionComponent,
    PageEmbedsComponent,
  ],
  templateUrl: './web-layout.component.html',
  styles: [`
    /* The embedded parts in the column of the pages (the width of the header / footer) */
    /* above the decorations of the page that reach below it (they would catch the clicks) */
    .wl-embeds { position: relative; z-index: 1; max-width: 1248px; margin: 0 auto; padding: 0 24px 72px; box-sizing: border-box; }
    .wl-embeds:empty { display: none; }
    @media (max-width: 540px) { .wl-embeds { padding: 0 16px 48px; } }
  `],
})
export class WebLayoutComponent implements OnInit {

  private analyticsService = inject(AnalyticsService);
  private seoService = inject(SeoService);
  private router = inject(Router);

  /** Key of the shown page for its embedded parts (`home`, `services`…; null for a detail page). */
  readonly pageKey = toSignal(
    this.router.events.pipe(filter(event => event instanceof NavigationEnd), map(() => webPageKey(this.router.url))),
    { initialValue: webPageKey(this.router.url) },
  );

  ngOnInit(): void {
    this.analyticsService.init();
    this.seoService.init();
  }
}

/**
 * @description Key of a page of the website for its embedded parts: the first part of the path
 *   without the language (`/cs/services` → `services`, `/cs` → `home`); a deeper page (a job
 *   detail) has none.
 * @param url Address of the page.
 * @returns The key, or null.
 */
export function webPageKey(url: string): string | null {
  const path = stripLanguagePrefix(url).split(/[?#]/)[0];
  const parts = path.split('/').filter(Boolean);
  if (parts.length > 1) return null;
  return parts[0] ?? 'home';
}
