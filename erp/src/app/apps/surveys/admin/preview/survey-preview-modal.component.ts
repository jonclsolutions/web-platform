/**
 * @file survey-preview-modal.component.ts
 * @path src/app/apps/surveys/admin/preview/survey-preview-modal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The window "Náhled" of the survey editor (the eye): the real public page
 *   /<language>/survey/preview in a frame - exactly how the respondents see the survey, in the
 *   chosen language, also with the unsaved changes of the editor. The page of the frame says it is
 *   ready, the window sends it the survey (postMessage, only to the own origin); the frame takes
 *   the height its page reports. Nothing is sent in the preview.
 * @dependencies AdminModalComponent, RowButtonBuilderComponent (the languages), surveys.models.ts
 *   (toPreviewSurvey), embed-height.ts, the public SurveyPreviewComponent (messages).
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, ElementRef, EventEmitter, HostListener, Input, OnChanges, Output, ViewChild, inject } from '@angular/core';
import { DomSanitizer, SafeResourceUrl } from '@angular/platform-browser';
import { AdminModalComponent } from '../../../../admin/components/admin-modal/admin-modal.component';
import { RowButtonBuilderComponent } from '../../../../admin/components/builders/row-button-builder/row-button-builder.component';
import { RowButton, RowButtonItems, RowButtonLanguage, languageRowButtons } from '../../../../admin/components/builders/row-button-builder/row-button';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { embedHeightOf } from '../../../../shared/utils/embed-height';
import { urlCodeOfLanguage } from '../../../../shared/utils/language-url';
import { SURVEY_PREVIEW_MESSAGE, SURVEY_PREVIEW_READY } from '../../public/preview/survey-preview.component';
import { SurveyDraft, toPreviewSurvey } from '../surveys.models';

/** Height of the frame before its page reports one (px). */
export const PREVIEW_MIN_HEIGHT = 560;

@Component({
  selector: 'app-survey-preview-modal',
  standalone: true,
  imports: [AdminModalComponent, RowButtonBuilderComponent],
  template: `
    <app-admin-modal [heading]="t('preview_title')" [subheading]="t('preview_subtitle')" size="lg" [flush]="true" (dismissed)="closed.emit()">
      @if (languages.length > 1) {
        <div modal-header-actions>
          <app-row-button-builder size="sm" [items]="langItems" [active]="lang" [ariaLabel]="t('lang_label')" (selected)="switchLang($event)" />
        </div>
      }
      <div class="svp-frame-wrap">
        <iframe #frame class="svp-frame" [src]="src" [style.height.px]="height" [title]="t('preview_title')" (load)="onLoad()"></iframe>
      </div>
    </app-admin-modal>
  `,
  styles: [`
    .svp-frame-wrap { background: #0b0b0c; border-radius: 0 0 16px 16px; overflow: hidden; }
    .svp-frame { display: block; width: 100%; min-height: 360px; border: 0; background: #0b0b0c; }
  `],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SurveyPreviewModalComponent implements OnChanges {
  private readonly sanitizer = inject(DomSanitizer);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly langButtons = new RowButtonItems();

  /** The editor (its current state). */
  @Input({ required: true }) draft!: SurveyDraft;
  /** Address of the survey. */
  @Input() slug = '';
  /** Languages of the surveys. */
  @Input() languages: RowButtonLanguage[] = [];
  /** Language shown first. */
  @Input() lang = 'cz';
  @Output() readonly closed = new EventEmitter<void>();

  @ViewChild('frame') frame?: ElementRef<HTMLIFrameElement>;

  src: SafeResourceUrl | null = null;
  height = PREVIEW_MIN_HEIGHT;

  /**
   * @description Text of the editor section.
   * @param key Key in `surveys-editor`.
   */
  t(key: string): string {
    return this.i18n.getValue(`surveys-editor.${key}`);
  }

  ngOnChanges(): void {
    this.src ??= this.urlOf(this.lang);
  }

  /** @description The language tabs. */
  get langItems(): RowButton[] {
    return this.langButtons.update(languageRowButtons(this.languages, { inactiveTitle: this.i18n.getValue('shared.inactive_language_title') }));
  }

  /**
   * @description Another language: the page of the frame in that language.
   * @param code Language code.
   */
  switchLang(code: string): void {
    if (code === this.lang) return;
    this.lang = code;
    this.height = PREVIEW_MIN_HEIGHT;
    this.src = this.urlOf(code);
    this.cd.markForCheck();
  }

  /** @description The page of the frame loaded - the survey is sent (also if its ready came first). */
  onLoad(): void {
    this.post();
  }

  /**
   * @description Messages of the frame: ready → the survey; the height of its page.
   * @param event The message.
   */
  @HostListener('window:message', ['$event'])
  onMessage(event: MessageEvent): void {
    if (event.origin !== window.location.origin || event.source !== this.frame?.nativeElement.contentWindow) return;
    if ((event.data as { type?: unknown })?.type === SURVEY_PREVIEW_READY) {
      this.post();
      return;
    }
    const height = embedHeightOf(event.data);
    if (height !== null) {
      this.height = Math.max(height + 8, 360);
      this.cd.markForCheck();
    }
  }

  /** @description Sends the survey of the editor to the page of the frame. */
  private post(): void {
    const target = this.frame?.nativeElement.contentWindow;
    if (!target) return;
    target.postMessage({ type: SURVEY_PREVIEW_MESSAGE, survey: toPreviewSurvey(this.draft, this.lang, this.slug) }, window.location.origin);
  }

  /**
   * @description Address of the preview page in a language (the language prefix of the public URLs).
   * @param code Language code.
   */
  private urlOf(code: string): SafeResourceUrl {
    // a fixed own path - nothing of the user in it
    return this.sanitizer.bypassSecurityTrustResourceUrl(`/${urlCodeOfLanguage(code)}/survey/preview`);
  }
}
