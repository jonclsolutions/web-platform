/**
 * @file booking-text-editor.component.ts
 * @path src/app/apps/booking/admin/texts/booking-text-editor/booking-text-editor.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Visual text editor of the reservations: the texts of the `booking` module edited
 *   right on the public reservation pages - the same shared editor as the texts of the website
 *   (VisualTextEditorViewComponent of the core). The same translation state, cache and
 *   permission as the list of the texts (BookingTextsComponent). Besides the fixed pages the
 *   page list offers every public event (its form) - loaded from the public list of the events.
 * @note Leaving with unsaved edits asks first (unsavedTextsGuard of the route).
 * @dependencies BaseTranslationEditorComponent (its DataHandler), VisualTextEditorViewComponent
 *   (`booking/public/events` - the public events, quietly: none in maintenance / on an error)
 */

import { ChangeDetectionStrategy, Component, ViewChild } from '@angular/core';
import { BaseTranslationEditorComponent } from '../../../../../admin/components/translation-editor/base-translation-editor.component';
import {
  VisualEditorDetailPage, VisualEditorPage, VisualTextEditorViewComponent,
} from '../../../../../admin/components/translation-editor/visual-text-editor/visual-text-editor-view.component';
import { LeaveConfirmable } from '../../../../../admin/components/translation-editor/unsaved-texts.guard';
import { TEXT_EDITOR_BANNERS_PARAM, TEXT_EDITOR_BANNERS_VALUE } from '../../../../../public/text-editor/text-editor-protocol';
import { PublicBookingEventSummary } from '../../../public/booking-public.models';

/** Most events offered in the page list (the others are reached from the list in the preview). */
export const BOOKING_EDITOR_MAX_EVENTS = 20;

/** Fixed pages of the reservations before the events (names = the page titles editor). */
export const BOOKING_EDITOR_PAGES: VisualEditorPage[] = [
  { path: '/booking', labelKey: 'pt_page_booking_list' },
];

/** Fixed pages of the reservations after the events. */
export const BOOKING_EDITOR_OTHER_PAGES: VisualEditorPage[] = [
  { path: '/booking/privacy-policy', labelKey: 'pt_page_booking_privacy_policy' },
  { path: '/booking/maintenance', labelKey: 'pt_page_booking_maintenance' },
  // an unknown address of the reservations (more parts than an event - the 404 of the layout)
  { path: '/booking/-/404', labelKey: 'pt_page_booking_not_found' },
  // not a page of its own: the list with the offer of the language shown (no cookie bar here)
  { path: `/booking?${TEXT_EDITOR_BANNERS_PARAM}=${TEXT_EDITOR_BANNERS_VALUE}`, labelKey: 'editor_page_language_offer' },
];

/** Texts shown on every page of the reservations: the header, the footer, the language offer. */
export const BOOKING_EDITOR_SHARED_KEYS = ['header.', 'footer.', 'language_suggestion.'];

/** Pages reached by a click in the preview (an event not in the list, a secret link). */
export const BOOKING_EDITOR_DETAIL_PAGES: VisualEditorDetailPage[] = [
  { pattern: /^\/booking\/link\/[^/]+$/, labelKey: 'pt_page_booking_event' },
  { pattern: /^\/booking\/cancel\/[^/]+$/, labelKey: 'pt_page_booking_cancel' },
  { pattern: /^\/booking\/[^/]+$/, labelKey: 'pt_page_booking_event' },
];

/**
 * @description Visual text editor of the `booking` module.
 * @usage Route `/admin/booking/texts/editor` (button "Otevřít editor" of the texts page).
 */
@Component({
  selector: 'app-booking-text-editor',
  standalone: true,
  imports: [VisualTextEditorViewComponent],
  template: `<app-visual-text-editor-view [e]="this" [pages]="pages" [detailPages]="detailPages" [sharedKeyPrefixes]="sharedKeyPrefixes" backRoute="/admin/booking/texts" />`,
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class BookingTextEditorComponent extends BaseTranslationEditorComponent implements LeaveConfirmable {
  protected override translationSection: string = 'booking-texts';

  protected override readonly MODULE = 'booking';
  protected override readonly LANGUAGES_CACHE_KEY = 'booking-texts:languages';
  protected override readonly TRANSLATIONS_CACHE_PREFIX = 'booking-texts:translations:';
  protected override readonly UPDATE_PERMISSION = 'booking-settings-update';
  /** The texts page with the tabs (page titles) - a missing part opens there. */
  protected override readonly TEXTS_PAGE_URL = '/admin/booking/texts';

  /** Pages offered in the editor: the list, the public events (once loaded), the other pages. */
  pages: VisualEditorPage[] = [...BOOKING_EDITOR_PAGES, ...BOOKING_EDITOR_OTHER_PAGES];
  readonly detailPages = BOOKING_EDITOR_DETAIL_PAGES;
  readonly sharedKeyPrefixes = BOOKING_EDITOR_SHARED_KEYS;

  @ViewChild(VisualTextEditorViewComponent) private view?: VisualTextEditorViewComponent;

  /** @description Loads the texts and offers the public events (their forms) in the page list. */
  override ngOnInit(): void {
    super.ngOnInit();
    this.dataHandler.getQuietly<PublicBookingEventSummary[]>('booking/public/events?lang=cz').subscribe({
      next: events => {
        const eventPages = (Array.isArray(events) ? events : []).slice(0, BOOKING_EDITOR_MAX_EVENTS)
          .map(event => ({ path: `/booking/${encodeURIComponent(event.ref)}`, labelKey: 'pt_page_booking_event', subject: event.name }));
        this.pages = [...BOOKING_EDITOR_PAGES, ...eventPages, ...BOOKING_EDITOR_OTHER_PAGES];
        this.cd.markForCheck();
      },
      // reservations in maintenance or off: the fixed pages only
      error: () => undefined,
    });
  }

  /**
   * @description Leaving the editor with unsaved edits asks first (unsavedTextsGuard - Back,
   *   close, links to the parts).
   * @returns true = leave, false = stay.
   */
  confirmLeave(): boolean | Promise<boolean> {
    return this.view ? this.view.confirmLeave() : true;
  }
}
