/**
 * @file services.component.ts
 * @path src/app/apps/web/public/services/services.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Services page of the public web. "How we work together" (5 steps) and below it
 *   "How software development works" (8 steps) are scroll paths - a line that draws itself through
 *   the step illustrations while the page scrolls (design 2026-12, V1, ScrollStepsComponent).
 * @dependencies BasePublicComponent, CommonModule, RouterModule, RevealDirective,
 *   RevealTextDirective, ScrollEffectDirective (public web motion), MediaSlotDirective, ScrollStepsComponent
 */

import { Component, ChangeDetectionStrategy } from '@angular/core';
import { CommonModule } from '@angular/common';
import { RouterModule } from '@angular/router';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { RevealDirective } from '../motion/reveal.directive';
import { RevealTextDirective } from '../motion/reveal-text.directive';
import { ScrollEffectDirective } from '../motion/scroll-effect.directive';
import { MediaSlotDirective } from '../../../../public/media/media-slot.directive';
import { ScrollStep, ScrollStepsComponent } from './scroll-steps/scroll-steps.component';

/** Keys of the development steps (texts `services.steps.<key>_title` / `_text`), in order. */
export const STEP_KEYS = ['analysis', 'design', 'development', 'integration', 'testing', 'launch', 'handover', 'support'] as const;

/** Number of cooperation steps (texts `services.colab.item_<n>.header` / `.text`). */
export const COOPERATION_COUNT = 5;

export interface PricingPackage {
  id: string;
  name: string;
  description?: string;
  highlight?: boolean;
}

export interface PricingFeatureRow {
  key: string;
  label: string;
  tooltip?: string;
  values: Record<string, string | boolean | null>;
}

export interface PricingMatrix {
  eyebrow?: string;
  header?: string;
  subheader?: string;
  note?: string;
  packages: PricingPackage[];
  features: PricingFeatureRow[];
}

@Component({
  selector: 'app-main-content',
  standalone: true,
  imports: [CommonModule, RouterModule, RevealDirective, RevealTextDirective, ScrollEffectDirective, MediaSlotDirective, ScrollStepsComponent],
  templateUrl: './services.component.html',
  styleUrls: ['../shared-styles/theme.css', '../shared-styles/animations.css', '../shared-styles/cta.css', '../shared-styles/faq-list.css', '../shared-styles/content-page.css', './services.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ServicesComponent extends BasePublicComponent {

  protected readonly translationKey = 'services';


  activeTooltipKey: string | null = null;

smoke: string = 'assets/images/backgrounds/smoke-cropped.svg';

services_main: string = "assets/images/services/services-main.svg";

  /** The 8 steps of "How software development works" (texts t.steps.*), built with the texts. */
  steps: ScrollStep[] = [];
  /** The cooperation steps (texts t.colab.item_1-5), above the development steps. */
  cooperationSteps: ScrollStep[] = [];

/**
 * @description Builds both step paths from the translations: the cooperation (`services.colab`)
 *   and the development steps (`services.steps`), each with its media slot and default illustration.
 */
protected override onTranslationsLoaded(): void {
  const texts = this.t?.steps ?? {};
  this.steps = STEP_KEYS.map((key, i) => ({
    key,
    number: String(i + 1).padStart(2, '0'),
    slot: `services.step_${i + 1}`,
    image: `assets/images/services/steps/step-${i + 1}.svg`,
    title: texts[`${key}_title`] ?? '',
    text: texts[`${key}_text`] ?? '',
  }));
  this.cooperationSteps = Array.from({ length: COOPERATION_COUNT }, (_v, i) => {
    const item = this.t?.colab?.[`item_${i + 1}`];
    return {
      key: `cooperation_${i + 1}`,
      number: String(i + 1).padStart(2, '0'),
      slot: `services.cooperation_${i + 1}`,
      image: `assets/images/services/cooperation/step-${i + 1}.svg`,
      title: item?.header ?? '',
      text: item?.text ?? '',
    };
  });
}

  get pricingPackages(): PricingPackage[] {
    return this.t?.pricing?.packages ?? [];
  }

  get pricingFeatures(): PricingFeatureRow[] {
    return this.t?.pricing?.features ?? [];
  }

  featureCellType(value: string | boolean | null | undefined): 'yes' | 'no' | 'text' {
    if (value === true) return 'yes';
    if (value === false || value === null || value === undefined) return 'no';
    return 'text';
  }

  toggleTooltip(key: string): void {
    this.activeTooltipKey = this.activeTooltipKey === key ? null : key;
    this.cdr.markForCheck();
  }
}
