/**
 * @file survey-layout.component.ts
 * @path src/app/apps/surveys/public/layout/survey-layout.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Layout of the public survey pages (/<language>/survey/…) in the look of the public
 *   website: fixed header with the logo of the company (link to the list of the surveys) and its
 *   contacts, the page, and the footer - the large logo, the operator of the pages (company,
 *   tagline, social networks, IČO / DIČ - the trader's identity, EU consumer law), the link of
 *   the surveys, the contacts, and the bottom bar with the language switcher, the copyright
 *   (unless switched off - `show_footer_copyright` of the status) and the privacy policy of the
 *   surveys; the one-time offer of the visitor's own language. The texts are the translation
 *   module `surveys`, the company data the cached site settings.
 * @note No cookie bar and no analytics: the survey pages measure nothing (anonymous responses,
 *   GDPR data minimisation).
 * @dependencies BasePublicComponent (texts of the area, site settings), SeoService (head tags,
 *   hreflang, noindex of the private pages), FooterLanguageSwitcherComponent,
 *   LanguageSuggestionComponent.
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { takeUntil } from 'rxjs';
import { RouterLink, RouterOutlet } from '@angular/router';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { SeoService } from '../../../../shared/services/seo.service';
import { FooterLanguageSwitcherComponent } from '../../../../shared/components/footer-language-switcher/footer-language-switcher.component';
import { LanguageSuggestionComponent } from '../../../../shared/components/language-suggestion/language-suggestion.component';
import { companyText } from '../../../../shared/utils/company-text';
import { PublicSurveysStatus, fillText } from '../surveys-public.models';
import { SURVEYS_STATUS_ENDPOINT } from '../surveys-public.service';

@Component({
  selector: 'app-survey-layout',
  standalone: true,
  imports: [RouterOutlet, RouterLink, FooterLanguageSwitcherComponent, LanguageSuggestionComponent],
  templateUrl: './survey-layout.component.html',
  styleUrls: ['../survey-theme.css', './survey-layout.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SurveyLayoutComponent extends BasePublicComponent {
  protected readonly translationKey = 'header';
  protected override readonly loadSiteSettings = true;
  private readonly seo = inject(SeoService);

  /** Texts of the footer. */
  footer: Record<string, string> | null = null;
  /** Year of the copyright line. */
  readonly year = new Date().getFullYear();
  /** The copyright line is switched on (on until the status says otherwise). */
  showCopyright = true;
  /** Large logo of the footer (the same as the public website). */
  readonly logoBig = 'assets/images/logos/logo_big.svg';

  /** @description Head tags of the public pages and the switch of the copyright line. */
  protected override onInit(): void {
    this.seo.init();
    this.publicDataService.get<PublicSurveysStatus>(SURVEYS_STATUS_ENDPOINT).pipe(takeUntil(this.destroy$)).subscribe({
      next: status => {
        this.showCopyright = status?.show_footer_copyright !== false;
        this.cdr.markForCheck();
      },
      error: () => undefined,
    });
  }

  /** @description Keeps the texts of the footer. */
  protected override onTranslationsLoaded(translations: any): void {
    this.footer = translations.footer ?? null;
  }

  /** @description Copyright line with the year ('' without the text or when switched off). */
  get copyright(): string {
    return this.showCopyright ? fillText(this.footer?.['copyright_text'], { year: this.year }) : '';
  }

  /** @description Tagline of the company in the language of the page ('' when none). */
  get tagline(): string {
    return companyText(this.settings?.brand_tagline_i18n, this.localizationService.getCurrentLanguage(), '');
  }
}
