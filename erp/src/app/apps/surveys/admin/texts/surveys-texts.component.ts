/**
 * @file surveys-texts.component.ts
 * @path src/app/apps/surveys/admin/texts/surveys-texts.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Texts of the surveys (/admin/surveys/texts): the texts of the public survey pages
 *   (translation module `surveys` - headings, buttons of the form, messages, errors) in every
 *   language, the languages of the surveys (window "Jazyky" - which central languages they offer,
 *   a language is switched on only complete) and the browser titles of the public pages - the same
 *   page as the texts of the website, the e-shop and the reservations; the switch of the copyright
 *   line of the public footer (surveys/settings/footer). The texts of every survey itself are
 *   edited in its editor.
 * @note Unsaved edits of any tab: leaving the page asks first (unsavedTextsGuard of the route).
 * @dependencies BaseTranslationEditorComponent, TranslationEditorViewComponent,
 *   FooterCopyrightOptionComponent, unsavedTextsGuard (LeaveConfirmable).
 */

import { ChangeDetectionStrategy, Component, ViewChild, inject } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { BaseTranslationEditorComponent } from '../../../../admin/components/translation-editor/base-translation-editor.component';
import { TranslationEditorViewComponent } from '../../../../admin/components/translation-editor/translation-editor-view.component';
import { LeaveConfirmable } from '../../../../admin/components/translation-editor/unsaved-texts.guard';
import { FooterCopyrightOptionComponent } from '../../../../admin/components/footer-copyright-option/footer-copyright-option.component';

@Component({
  selector: 'app-surveys-texts',
  standalone: true,
  imports: [TranslationEditorViewComponent, FooterCopyrightOptionComponent],
  // the layout of the texts of the website; the switch of the copyright line of the public footer
  // above the texts (a switched off line is no missing text)
  template: `
    <app-translation-editor-view [e]="this" [compactActions]="true">
      <app-footer-copyright-option textsOptions endpoint="surveys/settings/footer" [canUpdate]="canUpdate"
                                   (shownChange)="setTextHidden('footer.copyright_text', !$event)" />
    </app-translation-editor-view>
  `,
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SurveysTextsComponent extends BaseTranslationEditorComponent implements LeaveConfirmable {
  protected override translationSection: string = 'surveys-texts';

  protected override readonly MODULE = 'surveys';
  protected override readonly LANGUAGES_CACHE_KEY = 'surveys-texts:languages';
  protected override readonly TRANSLATIONS_CACHE_PREFIX = 'surveys-texts:translations:';
  protected override readonly UPDATE_PERMISSION = 'surveys-settings-update';

  private readonly route = inject(ActivatedRoute);
  @ViewChild(TranslationEditorViewComponent) private view?: TranslationEditorViewComponent;

  /**
   * @description Leaving the page with unsaved edits of any tab asks first.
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
