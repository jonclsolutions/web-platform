/**
 * @file helpdesk-layout.component.ts
 * @path src/app/apps/helpdesk/public/layout/helpdesk-layout.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Layout of the public page of the Helpdesk (/<language>/helpdesk) in the look of the
 *   public website: the fixed header with the logo and the contacts, the page, the footer with the
 *   operator (IČO / DIČ), the contacts, the language and the privacy policy. The texts are the
 *   translation module `helpdesk`, the company data the cached site settings.
 * @note No cookie bar and no analytics - the page measures nothing.
 * @dependencies BasePublicComponent, SeoService, FooterLanguageSwitcherComponent,
 *   LanguageSuggestionComponent.
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { RouterLink, RouterOutlet } from '@angular/router';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { SeoService } from '../../../../shared/services/seo.service';
import { FooterLanguageSwitcherComponent } from '../../../../shared/components/footer-language-switcher/footer-language-switcher.component';
import { LanguageSuggestionComponent } from '../../../../shared/components/language-suggestion/language-suggestion.component';
import { companyText } from '../../../../shared/utils/company-text';

@Component({
  selector: 'app-helpdesk-layout',
  standalone: true,
  imports: [RouterOutlet, RouterLink, FooterLanguageSwitcherComponent, LanguageSuggestionComponent],
  templateUrl: './helpdesk-layout.component.html',
  styleUrls: ['../helpdesk-theme.css', './helpdesk-layout.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class HelpdeskLayoutComponent extends BasePublicComponent {
  protected readonly translationKey = 'header';
  protected override readonly loadSiteSettings = true;
  private readonly seo = inject(SeoService);

  /** Texts of the footer. */
  footer: Record<string, string> | null = null;
  /** Year of the copyright line. */
  readonly year = new Date().getFullYear();
  /** Large logo of the footer (the same as the public website). */
  readonly logoBig = 'assets/images/logos/logo_big.svg';

  /** @description Head tags of the public page. */
  protected override onInit(): void {
    this.seo.init();
  }

  /** @description Keeps the texts of the footer. */
  protected override onTranslationsLoaded(translations: any): void {
    this.footer = translations.footer ?? null;
  }

  /** @description Copyright line with the year. */
  get copyright(): string {
    return (this.footer?.['copyright_text'] ?? '').replace('{year}', String(this.year));
  }

  /** @description Tagline of the company in the language of the page ('' when none). */
  get tagline(): string {
    return companyText(this.settings?.brand_tagline_i18n, this.localizationService.getCurrentLanguage(), '');
  }
}
