/**
 * @file survey-embed-layout.component.ts
 * @path src/app/apps/surveys/public/embed/survey-embed-layout.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Layout of the survey pages shown inside a frame (`/<language>/survey/embed…` -
 *   EmbedRegistry, e.g. at the end of a page of the website; and the preview of the administration
 *   `/<language>/survey/preview`): no header, footer or offer of a language - only the page, on a
 *   transparent background; its height is reported to the page around it on every change
 *   (embed-height.ts). While the surveys are in maintenance it shows a short notice in place of the
 *   page (a framed page never leaves its frame). A move to another part of the form is reported
 *   too - the frame shows its top.
 * @note Not indexed (route data + robots.txt); the privacy policy opens on a new tab.
 * @dependencies BasePublicComponent (texts `surveys_maintenance` of the module surveys),
 *   SurveysPublicService (status, maintenance answered by the API), embed-height.ts.
 */

import { AfterViewInit, ChangeDetectionStrategy, Component, DestroyRef, ElementRef, ViewChild, inject } from '@angular/core';
import { RouterOutlet } from '@angular/router';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { prepareEmbeddedDocument, reportEmbedHeight } from '../../../../shared/utils/embed-height';
import { SURVEYS_STATUS_ENDPOINT, SurveysPublicService } from '../surveys-public.service';
import { PublicSurveysStatus } from '../surveys-public.models';

@Component({
  selector: 'app-survey-embed-layout',
  standalone: true,
  imports: [RouterOutlet],
  templateUrl: './survey-embed-layout.component.html',
  styleUrls: ['../survey-theme.css', './survey-embed-layout.component.css'],
  host: { class: 'sp-embedded' },
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SurveyEmbedLayoutComponent extends BasePublicComponent implements AfterViewInit {
  protected readonly translationKey = 'surveys_maintenance';
  readonly surveys = inject(SurveysPublicService);
  private readonly destroyRef = inject(DestroyRef);

  /** The content whose height is reported. */
  @ViewChild('content', { static: true }) content!: ElementRef<HTMLElement>;

  /** The message of the maintenance set in the admin (null = the texts only). */
  maintenanceMessage: string | null = null;

  /** @description The document of a framed page and the status of the surveys (maintenance notice). */
  protected override onInit(): void {
    prepareEmbeddedDocument(document);
    this.surveys.maintenance.set(false);
    this.publicDataService.getFresh<PublicSurveysStatus>(SURVEYS_STATUS_ENDPOINT).subscribe({
      next: status => {
        this.surveys.maintenance.set(status?.is_surveys_active === false);
        this.maintenanceMessage = status?.maintenance_message ?? null;
        this.cdr.markForCheck();
      },
      error: () => undefined,
    });
  }

  /** @description Reports the height now and after every change of the size of the content. */
  ngAfterViewInit(): void {
    const element = this.content.nativeElement;
    const report = () => reportEmbedHeight(window, Math.ceil(element.getBoundingClientRect().height));
    report();
    if (typeof ResizeObserver === 'function') {
      const observer = new ResizeObserver(report);
      observer.observe(element);
      this.destroyRef.onDestroy(() => observer.disconnect());
    }
  }
}
