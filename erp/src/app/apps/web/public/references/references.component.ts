/**
 * @file references.component.ts
 * @path src/app/apps/web/public/references/references.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description References page of the public web (design 2026-12, variant B): the delivered
 *   projects as big alternating rows - picture on one side; category and year, name, client, a
 *   short description, the result and the link to the case study on the other. The case study
 *   is its own page /references/{slug} (ReferenceDetailComponent). The projects come from the
 *   database (admin: web/edit-website, tab References) in all languages; the static texts of the
 *   page from the `projects` translations.
 * @note An old link `?project=<id>` (cards of the Services page before 2026-12) leads to the case
 *   study of that project (the address is replaced, no extra history entry).
 * @dependencies
 * - BasePublicComponent (translations, current language), WebContentService (the projects),
 *   PublicDataService (URL of the image), Router / ActivatedRoute (the old link).
 * - RevealDirective, RevealTextDirective, ScrollEffectDirective (public web motion).
 */

import { Component, ChangeDetectionStrategy, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { combineLatest } from 'rxjs';
import { takeUntil } from 'rxjs/operators';
import { Router } from '@angular/router';
import { RouterModule, ActivatedRoute } from '../web-providers';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { WebContentService } from '../web-content.service';
import { RevealDirective } from '../motion/reveal.directive';
import { RevealTextDirective } from '../motion/reveal-text.directive';
import { ScrollEffectDirective } from '../motion/scroll-effect.directive';
import { ReferenceView, referenceChips, toReferenceView } from './reference-view';

export type { ReferenceView } from './reference-view';

@Component({
  selector: 'app-references',
  standalone: true,
  imports: [CommonModule, RouterModule, RevealDirective, RevealTextDirective, ScrollEffectDirective],
  templateUrl: './references.component.html',
  styleUrls: ['../shared-styles/theme.css', '../shared-styles/cta.css', '../../../../shared/styles/base.css', '../shared-styles/content-page.css', './reference-shared.css', './references.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class ReferencesComponent extends BasePublicComponent {

  protected readonly translationKey = 'projects';
  projects: ReferenceView[] = [];

  private readonly webContent = inject(WebContentService);
  private readonly router = inject(Router);
  /** Project of an old link (`?project=<id>`), null = none; used once. */
  private oldLink: number | null = ReferencesComponent.projectId(inject(ActivatedRoute, { optional: true })?.snapshot?.queryParamMap?.get('project'));

  /** @description Loads the projects and follows the current language. */
  protected override onInit(): void {
    combineLatest([this.webContent.references(), this.currentLanguage$])
      .pipe(takeUntil(this.destroy$))
      .subscribe(([references, lang]) => {
        this.projects = (Array.isArray(references) ? references : [])
          .map(reference => toReferenceView(reference, lang, path => this.publicDataService.getStorageUrl(path)));
        this.cdr.markForCheck();
        this.followOldLink();
      });
  }

  /** @description Technologies of a project as chips (kept for the callers of the list). */
  static chips(values: (string | null)[]): string[] {
    return referenceChips(values);
  }

  /**
   * @description Id of the project of an old address.
   * @param value The `project` query parameter.
   * @returns A positive whole number, otherwise null (anything else is ignored).
   */
  static projectId(value: string | null | undefined): number | null {
    return value && /^[1-9]\d{0,9}$/.test(value) ? Number(value) : null;
  }

  /**
   * @description An old link `?project=<id>` goes to the case study of that project (replacing
   *   the address); an unknown id stays on the list.
   */
  private followOldLink(): void {
    const id = this.oldLink;
    if (id === null) return;
    const project = this.projects.find(item => item.id === id);
    if (!project?.slug) return;
    this.oldLink = null;
    this.router.navigate(['/references', project.slug], { replaceUrl: true });
  }
}
