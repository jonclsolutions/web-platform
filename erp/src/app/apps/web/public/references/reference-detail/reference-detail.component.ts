/**
 * @file reference-detail.component.ts
 * @path src/app/apps/web/public/references/reference-detail/reference-detail.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Case study of one reference (/references/{slug}, design 2026-12, variant B): back
 *   to the list; category, year, the name and the client; the description as the lead; the big
 *   picture; then the story - the challenge, the solution, the result and the key features - with a
 *   card of the facts next to it (client, year, our role, technologies) and the call to action of the page (services / contact). An unknown slug shows a
 *   "not found" note with the link to the list.
 * @note The name of the project goes in front of the title of the browser tab (PageTitleStrategy
 *   setSubject) while the page is shown. Texts are plain text (line breaks kept), never HTML.
 * @dependencies BasePublicComponent (texts `projects`, language), WebContentService (the
 *   projects), PublicDataService (URL of the image), ActivatedRoute (the slug), TitleStrategy,
 *   RevealDirective, RevealTextDirective, ScrollEffectDirective.
 */
import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { TitleStrategy } from '@angular/router';
import { combineLatest } from 'rxjs';
import { map, takeUntil } from 'rxjs/operators';
import { RouterModule, ActivatedRoute } from '../../web-providers';
import { BasePublicComponent } from '../../../../../public/base-public.component';
import { PageTitleStrategy } from '../../../../../shared/services/page-title.strategy.service';
import { WebContentService } from '../../web-content.service';
import { RevealDirective } from '../../motion/reveal.directive';
import { RevealTextDirective } from '../../motion/reveal-text.directive';
import { ScrollEffectDirective } from '../../motion/scroll-effect.directive';
import { ReferenceView, toReferenceView } from '../reference-view';

@Component({
  selector: 'app-reference-detail',
  standalone: true,
  imports: [CommonModule, RouterModule, RevealDirective, RevealTextDirective, ScrollEffectDirective],
  templateUrl: './reference-detail.component.html',
  styleUrls: ['../../shared-styles/theme.css', '../../shared-styles/cta.css', '../../../../../shared/styles/base.css',
    '../../shared-styles/content-page.css', '../reference-shared.css', './reference-detail.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ReferenceDetailComponent extends BasePublicComponent {

  protected readonly translationKey = 'projects';

  /** The project of the route; null = not found (only after the projects loaded). */
  project: ReferenceView | null = null;
  /** The projects are loaded (until then neither the project nor "not found"). */
  loaded = false;
  /** Number of the project in the list ("01"). */
  index = '';

  private readonly webContent = inject(WebContentService);
  private readonly route = inject(ActivatedRoute);
  private readonly titleStrategy = inject(TitleStrategy);

  /** @description Follows the slug of the route, the projects and the language of the page. */
  protected override onInit(): void {
    const slug$ = this.route.paramMap.pipe(map(params => params.get('slug') ?? ''));
    combineLatest([slug$, this.webContent.references(), this.currentLanguage$])
      .pipe(takeUntil(this.destroy$))
      .subscribe(([slug, references, lang]) => {
        const list = (Array.isArray(references) ? references : [])
          .map(reference => toReferenceView(reference, lang, path => this.publicDataService.getStorageUrl(path)));
        const at = list.findIndex(item => item.slug === slug);
        this.project = at >= 0 ? list[at] : null;
        this.index = at >= 0 ? String(at + 1).padStart(2, '0') : '';
        this.loaded = true;
        this.showSubject(this.project?.name ?? null, slug);
        this.cdr.markForCheck();
      });
  }

  override ngOnDestroy(): void {
    this.showSubject(null, '');
    super.ngOnDestroy();
  }

  /**
   * @description The name of the project in front of the title of the browser tab.
   * @param name Name in the language of the page; null = none.
   * @param slug Slug of the page.
   */
  private showSubject(name: string | null, slug: string): void {
    if (this.titleStrategy instanceof PageTitleStrategy) {
      this.titleStrategy.setSubject(name, `/references/${slug}`);
    }
  }
}
