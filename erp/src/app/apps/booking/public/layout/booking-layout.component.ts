/**
 * @file booking-layout.component.ts
 * @path src/app/apps/booking/public/layout/booking-layout.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Layout of the public reservation pages (/<language>/booking/…): fixed header with
 *   the logo of the company (link to the list of the events) and its contacts, the page, and the
 *   footer in the look of the public website - the large logo, the operator of the pages (company,
 *   tagline, social networks, IČO / DIČ - the trader's identity, EU consumer law), the links of the
 *   reservations, the contacts with the address, and the bottom bar with the language switcher,
 *   the copyright and the privacy policy of the reservations; the one-time offer of the visitor's
 *   own language. The texts are the translation
 *   module `booking` (Texty rezervací), the company data the cached site settings.
 * @note No cookie bar and no analytics: the reservation pages measure nothing (only what they
 *   need to work - GDPR data minimisation).
 * @dependencies BasePublicComponent (texts of the area, site settings), SeoService (head tags,
 *   hreflang, noindex of the private pages), FooterLanguageSwitcherComponent,
 *   LanguageSuggestionComponent.
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { RouterLink, RouterOutlet } from '@angular/router';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { SeoService } from '../../../../shared/services/seo.service';
import { FooterLanguageSwitcherComponent } from '../../../../shared/components/footer-language-switcher/footer-language-switcher.component';
import { LanguageSuggestionComponent } from '../../../../shared/components/language-suggestion/language-suggestion.component';
import { fillText } from '../booking-public.models';
import { companyText } from '../../../../shared/utils/company-text';

@Component({
  selector: 'app-booking-layout',
  standalone: true,
  imports: [RouterOutlet, RouterLink, FooterLanguageSwitcherComponent, LanguageSuggestionComponent],
  templateUrl: './booking-layout.component.html',
  styleUrls: ['../booking-theme.css', './booking-layout.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class BookingLayoutComponent extends BasePublicComponent {
  protected readonly translationKey = 'header';
  protected override readonly loadSiteSettings = true;
  private readonly seo = inject(SeoService);

  /** Texts of the footer. */
  footer: Record<string, string> | null = null;
  /** Year of the copyright line. */
  readonly year = new Date().getFullYear();
  /** Large logo of the footer (the same as the public website). */
  readonly logoBig = 'assets/images/logos/logo_big.svg';

  /** @description Head tags of the public pages (description, canonical, hreflang, noindex). */
  protected override onInit(): void {
    this.seo.init();
  }

  /** @description Keeps the texts of the footer. */
  protected override onTranslationsLoaded(translations: any): void {
    this.footer = translations.footer ?? null;
  }

  /** @description Copyright line with the year ('' without the text). */
  get copyright(): string {
    return fillText(this.footer?.['copyright_text'], { year: this.year });
  }

  /** @description Tagline of the company in the language of the page ('' when none). */
  get tagline(): string {
    return companyText(this.settings?.brand_tagline_i18n, this.localizationService.getCurrentLanguage(), '');
  }
}
