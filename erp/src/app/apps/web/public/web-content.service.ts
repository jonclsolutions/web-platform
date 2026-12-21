/**
 * @file web-content.service.ts
 * @path src/app/apps/web/public/web-content.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Content of the public website managed in the admin (web/edit-website, tabs FAQ,
 * Jobs, References and Knowledge base): the FAQ (`public/web/faq`), the open positions
 * (`public/web/jobs`), the references (`public/web/references`) and the knowledge base
 * (`public/web/knowledge-base`). Every text comes
 * in all languages (`{ cz: '...', en: '...' }`, a language without text has no key); the pages
 * pick the current language with `localizedText()` / `optionalText()`. Each list is loaded once
 * per page load and shared by all components.
 * @note A text missing in the current language shows MISSING_TEXT ('Cannot load text', the same
 * placeholder as the localization services) - the admin warns about every missing translation.
 * @note In the visual text editor of the admin every text of the content is marked with its part
 * of the admin (PublicTextEditorService.markContent - blue outline, a click points to that part).
 * @dependencies
 * - PublicDataService: the GET requests (envelope unwrapped).
 * - PublicTextEditorService: marks of the content in the editor.
 */

import { Injectable, inject } from '@angular/core';
import { Observable, of } from 'rxjs';
import { catchError, map, shareReplay } from 'rxjs/operators';
import { PublicDataService } from '../../../shared/services/public-data.service';
import { PublicTextEditorService } from '../../../public/text-editor/public-text-editor.service';
import { TextEditorContentSection } from '../../../public/text-editor/text-editor-protocol';
import { MISSING_TEXT } from '../../../shared/utils/missing-text';

/** Text per language code. */
export type I18nText = Record<string, string>;

/** Placeholder of a text missing in the current language. */
// the text in place of a missing one - shared by every public page (and the visual text editor)
export { MISSING_TEXT };

/** One FAQ category (tab) with its questions. */
export interface PublicFaqCategory {
  id: number;
  name: I18nText;
  items: { id: number; question: I18nText; answer: I18nText }[];
}

/** One open position with the blocks of its detail. */
export interface PublicJob {
  slug: string;
  title: I18nText;
  summary: I18nText;
  type: I18nText;
  location: I18nText;
  sections: { heading: I18nText; body: I18nText }[];
}

/** One reference (delivered project); year and client are the same in every language. */
export interface PublicReference {
  id: number;
  /** URL of the case study (/references/{slug}). */
  slug: string;
  /** Category per language (free text, optional). */
  category: I18nText;
  duration: string | null;
  client: string | null;
  /** Highlighted - shown in "Examples of our work" on the Services page (at most 3). */
  featured?: boolean;
  /** Image on the public storage (`references/….webp`), null = none. */
  image: string | null;
  name: I18nText;
  size: I18nText;
  role: I18nText;
  description: I18nText;
  /** The challenge and the solution of the case study (optional). */
  challenge?: I18nText;
  solution?: I18nText;
  result: I18nText;
  features: I18nText[];
  stack: { label: I18nText; value: I18nText }[];
}

/**
 * One row of the knowledge base: the introduction (`intro`: main heading + first text, first row)
 * or a shown block with its sub-blocks and an optional image at its end.
 */
export interface PublicKbSection {
  id: number;
  intro: boolean;
  heading: I18nText;
  text: I18nText;
  /** Image on the public storage (`knowledge-base/….webp`), null = none. */
  image: string | null;
  items: { title: I18nText; text: I18nText }[];
}

/**
 * @description Text of the current language.
 * @param text Text per language.
 * @param lang Current language code.
 * @returns The text; MISSING_TEXT when the language has none.
 */
export function localizedText(text: I18nText | null | undefined, lang: string): string {
  const value = text?.[lang];
  return typeof value === 'string' && value.trim() !== '' ? value : MISSING_TEXT;
}

/**
 * @description Text of an optional field (heading of a block, type / location of a position).
 * @param text Text per language.
 * @param lang Current language code.
 * @returns null when the field is empty in every language (not shown at all); otherwise as
 *   localizedText().
 */
export function optionalText(text: I18nText | null | undefined, lang: string): string | null {
  const filled = Object.values(text ?? {}).some(value => typeof value === 'string' && value.trim() !== '');
  return filled ? localizedText(text, lang) : null;
}

@Injectable({ providedIn: 'root' })
export class WebContentService {
  private readonly publicData = inject(PublicDataService);
  private readonly textEditor = inject(PublicTextEditorService);

  /** Shared requests (one per page load; a failed one is tried again next time). */
  private faq$: Observable<PublicFaqCategory[]> | null = null;
  private jobs$: Observable<PublicJob[]> | null = null;
  private references$: Observable<PublicReference[]> | null = null;
  private knowledgeBase$: Observable<PublicKbSection[]> | null = null;

  /**
   * @description FAQ categories with their questions in the order of the website.
   * @returns {Observable<PublicFaqCategory[]>} [] when it cannot be loaded.
   */
  faq(): Observable<PublicFaqCategory[]> {
    if (!this.faq$) {
      this.faq$ = this.load<PublicFaqCategory[]>('public/web/faq', 'faq', () => (this.faq$ = null));
    }
    return this.faq$;
  }

  /**
   * @description Active open positions in the order of the website.
   * @returns {Observable<PublicJob[]>} [] when they cannot be loaded.
   */
  jobs(): Observable<PublicJob[]> {
    if (!this.jobs$) {
      this.jobs$ = this.load<PublicJob[]>('public/web/jobs', 'jobs', () => (this.jobs$ = null));
    }
    return this.jobs$;
  }

  /**
   * @description Shown references in the order of the website.
   * @returns {Observable<PublicReference[]>} [] when they cannot be loaded.
   */
  references(): Observable<PublicReference[]> {
    if (!this.references$) {
      this.references$ = this.load<PublicReference[]>('public/web/references', 'references', () => (this.references$ = null));
    }
    return this.references$;
  }

  /**
   * @description The introduction and the shown blocks of the knowledge base in the order of the website.
   * @returns {Observable<PublicKbSection[]>} [] when it cannot be loaded.
   */
  knowledgeBase(): Observable<PublicKbSection[]> {
    if (!this.knowledgeBase$) {
      this.knowledgeBase$ = this.load<PublicKbSection[]>('public/web/knowledge-base', 'knowledge_base', () => (this.knowledgeBase$ = null));
    }
    return this.knowledgeBase$;
  }

  /**
   * @description Loads a list once and shares it; an error gives [] and forgets the request.
   * @param endpoint Public endpoint.
   * @param section Its part of the admin (marks of the visual text editor).
   * @param forget Drops the shared request (after an error).
   */
  private load<T extends unknown[]>(endpoint: string, section: TextEditorContentSection, forget: () => void): Observable<T> {
    return this.publicData.get<T>(endpoint).pipe(
      map(list => this.textEditor.markContent(list, section, MISSING_TEXT)),
      catchError(() => {
        forget();
        return of([] as unknown as T);
      }),
      shareReplay({ bufferSize: 1, refCount: false })
    );
  }
}
