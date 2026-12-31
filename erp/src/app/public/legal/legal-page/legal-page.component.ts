/**
 * @file legal-page.component.ts
 * @path src/app/public/legal/legal-page/legal-page.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page of a legal document (privacy policy, terms, cookies policy) in any public
 *   application: the document of the route (legal-page.config.ts) in the current language, its
 *   sections (numbered for the versions that ask for it), the note when the version is in another
 *   language (fallback_lang), "being prepared" while nothing is published (the service answers
 *   null for a 404), the "change
 *   cookie settings" / "more information" paragraphs of the document and the translated
 *   "effective from" footer; the terms offer their PDF. Dark look by default, light in a light public area.
 * @note Loading goes through LegalDocsService, which caches by slug + language (prefetched by
 *   AppBootstrapService, so the page usually renders without a network wait).
 * @dependencies BasePublicComponent (texts of the area), LegalDocsService, CookieConsentService,
 *   LegalDocumentSectionsComponent.
 */

import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { AsyncPipe } from '@angular/common';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { takeUntil } from 'rxjs/operators';
import { BasePublicComponent } from '../../base-public.component';
import { routePublicArea } from '../../public-area';
import { LegalDocsService } from '../../../shared/services/legal-docs.service';
import { CookieConsentService } from '../../../shared/services/cookie-consent.service';
import { LangMeta } from '../../../shared/services/localization.service';
import { LegalDocumentSectionsComponent } from '../legal-document-sections/legal-document-sections.component';
import { environment } from '../../../../environments/environment';
import { LEGAL_DOCUMENT_DATA, LEGAL_PAGES, LegalDocumentSlug } from './legal-page.config';

@Component({
  selector: 'app-legal-page',
  standalone: true,
  imports: [AsyncPipe, RouterLink, LegalDocumentSectionsComponent],
  templateUrl: './legal-page.component.html',
  styleUrl: './legal-page.component.css',
  changeDetection: ChangeDetectionStrategy.OnPush,
  // Light look in a light public area (legal-page.component.css).
  host: { '[class.legal--light]': 'lightTheme' },
})
export class LegalPageComponent extends BasePublicComponent {
  /** Document of the route (privacy policy when the route has none). */
  readonly slug: LegalDocumentSlug = inject(ActivatedRoute).snapshot.data[LEGAL_DOCUMENT_DATA] ?? 'gdpr';
  /** What the page shows for its document. */
  readonly page = LEGAL_PAGES[this.slug];
  protected readonly translationKey = this.page.translationKey;

  /** Light look of the area of the layout that shows the page. */
  protected readonly lightTheme = routePublicArea()?.theme === 'light';

  /** The loaded document (null until it arrives). */
  data: any = null;
  /** Address of the PDF of the shown document (terms only). */
  pdfUrl: string | null = null;
  /** Nothing is published for the document (404) - the page says it is being prepared. */
  unpublished = false;

  /** Protected: the template builds the translated footer with it (effectiveFooter()). */
  protected readonly legalDocsService = inject(LegalDocsService);
  private readonly cookieConsentService = inject(CookieConsentService);
  /** The site uses cookies that need a consent - only then there is something to set. */
  readonly optionalCookies$ = this.cookieConsentService.optionalInUse$;

  protected override onInit(): void {
    this.currentLanguage$
      .pipe(takeUntil(this.destroy$))
      .subscribe(lang => this.loadDocument(lang));
  }

  /**
   * @description Loads the document in the language; a failure keeps the shown document.
   * @param lang Language code.
   */
  private loadDocument(lang: string): void {
    this.legalDocsService.getDocument(this.slug, lang)
      .pipe(takeUntil(this.destroy$))
      .subscribe({
        next: res => {
          // null = LegalDocsService could not get it (404: nothing published in any language)
          this.data = res;
          this.unpublished = !res;
          this.pdfUrl = res && this.page.pdf ? `${environment.base_api_url}/public/legal/${this.slug}/pdf?lang=${encodeURIComponent(lang)}` : null;
          this.cdr.markForCheck();
        },
        error: err => console.error(`Error loading legal document ${this.slug}:`, err),
      });
  }

  /**
   * @description Note of a document shown in another language: the text of the area with the
   *   name of that language (its code when the module does not list it).
   */
  get fallbackText(): string {
    const code: string = this.data?.fallback_lang ?? '';
    const name = (this.localizationService.getLanguages() ?? []).find((l: LangMeta) => l.code === code)?.label;
    return String(this.t?.fallback_text ?? '').replace('{lang}', name || code.toUpperCase());
  }

  /** @description Reopens the cookie bar in the settings state (the consent can change any time). */
  openCookieSettings(): void {
    this.cookieConsentService.openSettings();
  }
}
