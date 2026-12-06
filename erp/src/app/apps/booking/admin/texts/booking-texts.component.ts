/**
 * @file booking-texts.component.ts
 * @path src/app/apps/booking/admin/texts/booking-texts.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Texts of the reservations (/admin/booking/texts): the texts of the public
 *   reservation pages (translation module `booking` - headings, buttons, the form, messages) in
 *   every language, the languages of the reservations (window "Jazyky" - which central languages
 *   they offer, a language is switched on only complete) and the browser titles of the public
 *   pages - the same page as the texts of the website and of the e-shop (readable names of the
 *   keys, "Chybí" / "Jako CZ" filters, JSON for translators); "Otevřít editor" opens the visual
 *   text editor - the texts right on the public pages (/admin/booking/texts/editor); the switch of
 *   the copyright line of the public footer (booking/settings/footer).
 * @note Unsaved edits of any tab: leaving the page asks first (unsavedTextsGuard of the route).
 * @note `?tab=page_titles` opens a tab, `?languages=open` the window Jazyky (links of the
 *   notifications and of the window).
 * @dependencies
 * - BaseTranslationEditorComponent: languages, texts, page titles, saving.
 * - TranslationEditorViewComponent: the page.
 * - unsavedTextsGuard (LeaveConfirmable): the question before leaving with unsaved edits.
 */

import { ChangeDetectionStrategy, Component, ViewChild, inject } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { BaseTranslationEditorComponent } from '../../../../admin/components/translation-editor/base-translation-editor.component';
import { TranslationEditorViewComponent } from '../../../../admin/components/translation-editor/translation-editor-view.component';
import { LeaveConfirmable } from '../../../../admin/components/translation-editor/unsaved-texts.guard';
import { FooterCopyrightOptionComponent } from '../../../../admin/components/footer-copyright-option/footer-copyright-option.component';

/**
 * @description Translation editor of the `booking` module.
 * @usage Route `/admin/booking/texts`.
 */
@Component({
  selector: 'app-booking-texts',
  standalone: true,
  imports: [TranslationEditorViewComponent, FooterCopyrightOptionComponent],
  // `compactActions`: the layout of the texts of the website (the "Jazyky" button, the statistics
  // line, the "Chybí" / "Jako CZ" pills, the save bar on a phone); `editorRoute`: the button
  // "Otevřít editor" - the visual text editor of the public pages (BookingTextEditorComponent)
  // the switch of the copyright line of the public footer above the texts, like the website and
  // the e-shop (audit C12) - a switched off line is no missing text
  template: `
    <app-translation-editor-view [e]="this" [compactActions]="true" editorRoute="/admin/booking/texts/editor">
      <app-footer-copyright-option textsOptions endpoint="booking/settings/footer" [canUpdate]="canUpdate"
                                   (shownChange)="setTextHidden('footer.copyright_text', !$event)" />
    </app-translation-editor-view>
  `,
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class BookingTextsComponent extends BaseTranslationEditorComponent implements LeaveConfirmable {
  protected override translationSection: string = 'booking-texts';

  protected override readonly MODULE = 'booking';
  protected override readonly LANGUAGES_CACHE_KEY = 'booking-texts:languages';
  protected override readonly TRANSLATIONS_CACHE_PREFIX = 'booking-texts:translations:';
  protected override readonly UPDATE_PERMISSION = 'booking-settings-update';

  private readonly route = inject(ActivatedRoute);
  @ViewChild(TranslationEditorViewComponent) private view?: TranslationEditorViewComponent;

  /**
   * @description Leaving the page with unsaved edits of any tab asks first (unsavedTextsGuard -
   *   the menu, Back, a link).
   * @returns true = leave, false = stay.
   */
  confirmLeave(): boolean | Promise<boolean> {
    return this.view ? this.view.confirmLeave() : true;
  }

  /** @description Loads the page and opens the tab named in the address (`?tab=`, `&lang=`). */
  override ngOnInit(): void {
    super.ngOnInit();
    this.openTabOfUrl(this.route.snapshot.queryParamMap);
  }
}
