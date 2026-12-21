/**
 * @file references.component.ts
 * @path src/app/apps/web/public/references/references.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description References page of the public web: accordion of the delivered projects. The
 *   projects come from the database (admin: web/edit-website, tab References) in all languages;
 *   the static texts of the page (headings, labels) from the `projects` translations.
 * @note A text missing in the current language shows 'Cannot load text'; an optional field
 *   (category, scope, role, result) empty in every language is not shown. Texts are plain text - their line
 *   breaks are kept (CSS `white-space: pre-line`), never HTML. A project with an image shows its
 *   key features in one column with the image next to them (under them on a narrow screen).
 *   Detail since 2026-12: the result right after the description; category and scope are no
 *   longer shown (they repeat the name and the description); role + technologies as chips.
 *   `?project=<id>` (cards of the Services page) opens that project and scrolls to it once.
 * @dependencies
 * - BasePublicComponent (translations, current language), WebContentService (the projects),
 *   PublicDataService (URL of the image).
 * - RevealDirective, RevealTextDirective (public web motion).
 */

import { Component, ChangeDetectionStrategy, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { combineLatest } from 'rxjs';
import { takeUntil } from 'rxjs/operators';
import { RouterModule, ActivatedRoute } from '../web-providers';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { WebContentService, localizedText, optionalText } from '../web-content.service';
import { RevealDirective } from '../motion/reveal.directive';
import { RevealTextDirective } from '../motion/reveal-text.directive';

/** One project of the page in the current language. */
export interface ReferenceView {
  /** Id of the project (ids of the accordion elements). */
  id: number;
  name: string;
  duration: string | null;
  client: string | null;
  /** Optional fields: null = empty in every language (not shown). */
  category: string | null;
  size: string | null;
  role: string | null;
  result: string | null;
  description: string;
  features: string[];
  stack: { label: string; value: string }[];
  /** Technologies as chips: the values of the stack split at commas, each once (labels not shown). */
  stackChips: string[];
  /** URL of the image, null = none. */
  image: string | null;
  /** Expanded in the accordion. */
  isActive: boolean;
}

@Component({
  selector: 'app-references',
  standalone: true,
  imports: [CommonModule, RouterModule, RevealDirective, RevealTextDirective],
  templateUrl: './references.component.html',
  styleUrls: ['../shared-styles/theme.css', '../shared-styles/cta.css', '../../../../shared/styles/base.css', '../shared-styles/content-page.css', './references.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class ReferencesComponent extends BasePublicComponent {

  protected readonly translationKey = 'projects';
  projects: ReferenceView[] = [];

  private readonly webContent = inject(WebContentService);
  /** Project to open from the address (`?project=<id>`, a card on the Services page); null = none,
   *  used once, the first time the projects are loaded. */
  private openFromUrl: number | null = ReferencesComponent.projectId(inject(ActivatedRoute, { optional: true })?.snapshot?.queryParamMap?.get('project'));

  /** @description Loads the projects and follows the current language (expanded ones stay expanded). */
  protected override onInit(): void {
    combineLatest([this.webContent.references(), this.currentLanguage$])
      .pipe(takeUntil(this.destroy$))
      .subscribe(([references, lang]) => {
        const open = new Set(this.projects.filter(p => p.isActive).map(p => p.id));
        this.projects = (Array.isArray(references) ? references : []).map(reference => ({
          id: reference.id,
          name: localizedText(reference.name, lang),
          category: optionalText(reference.category, lang),
          duration: reference.duration || null,
          client: reference.client || null,
          size: optionalText(reference.size, lang),
          role: optionalText(reference.role, lang),
          result: optionalText(reference.result, lang),
          description: localizedText(reference.description, lang),
          features: (reference.features ?? []).map(feature => localizedText(feature, lang)),
          stack: (reference.stack ?? []).map(layer => ({ label: localizedText(layer.label, lang), value: localizedText(layer.value, lang) })),
          stackChips: ReferencesComponent.chips((reference.stack ?? []).map(layer => optionalText(layer.value, lang))),
          image: reference.image ? this.publicDataService.getStorageUrl(reference.image) : null,
          isActive: open.has(reference.id) || reference.id === this.openFromUrl,
        }));
        this.cdr.markForCheck();
        this.revealFromUrl();
      });
  }

  /**
   * @description Technologies of a project as chips.
   * @param values Values of the stack layers (null = empty in every language).
   * @returns Each technology once, in order ("Angular, TypeScript" → Angular, TypeScript).
   */
  static chips(values: (string | null)[]): string[] {
    const out: string[] = [];
    for (const value of values) {
      for (const part of (value ?? '').split(',')) {
        const chip = part.trim();
        if (chip && !out.includes(chip)) out.push(chip);
      }
    }
    return out;
  }

  /**
   * @description Id of the project of the address.
   * @param value The `project` query parameter.
   * @returns A positive whole number, otherwise null (anything else is ignored).
   */
  static projectId(value: string | null | undefined): number | null {
    return value && /^[1-9]\d{0,9}$/.test(value) ? Number(value) : null;
  }

  /**
   * @description After the first load with `?project=<id>`: scrolls to the opened project (after
   *   its render) and moves the focus to its button, so a keyboard user continues there; then
   *   forgets the id (a language switch does not scroll again). An unknown id does nothing.
   */
  private revealFromUrl(): void {
    const id = this.openFromUrl;
    if (id === null || !this.projects.some(project => project.id === id)) return;
    this.openFromUrl = null;
    setTimeout(() => {
      const trigger = typeof document === 'undefined' ? null : document.getElementById('ref-trigger-' + id);
      if (!trigger) return;
      const reduced = typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches;
      trigger.closest('.ref-item')?.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'start' });
      trigger.focus({ preventScroll: true });
    });
  }

  toggleProject(project: ReferenceView): void {
    project.isActive = !project.isActive;
    this.cdr.markForCheck();
  }
}
