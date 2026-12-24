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
import { ServicesMapComponent, ServiceItem } from './services-map/services-map.component';
import { ServicesMoreComponent } from './services-more/services-more.component';
import { WebIconName } from '../components/web-icon/web-icon.component';
import { MISSING_TEXT } from '../../../../shared/utils/missing-text';

/** Keys of the development steps (texts `services.steps.<key>_title` / `_text`), in order. */
export const STEP_KEYS = ['analysis', 'design', 'development', 'integration', 'testing', 'launch', 'handover', 'support'] as const;

/** Number of cooperation steps (texts `services.colab.item_<n>.header` / `.text`). */
export const COOPERATION_COUNT = 5;

/** Icon of each project type in the service tree (scope table package ids). */
const OFFER_ICONS: Record<string, WebIconName> = {
  'web-presentation': 'globe', 'web-app': 'layout', desktop: 'monitor', mobile: 'smartphone',
};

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
  imports: [CommonModule, RouterModule, RevealDirective, RevealTextDirective, ScrollEffectDirective, MediaSlotDirective, ScrollStepsComponent, ServicesMapComponent, ServicesMoreComponent],
  templateUrl: './services.component.html',
  styleUrls: ['../shared-styles/theme.css', '../shared-styles/animations.css', '../shared-styles/cta.css', '../shared-styles/faq-list.css', '../shared-styles/content-page.css', './services.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ServicesComponent extends BasePublicComponent {

  protected readonly translationKey = 'services';


  activeTooltipKey: string | null = null;

smoke: string = 'assets/images/backgrounds/smoke-cropped.svg';

services_main: string = "assets/images/services/services-main.svg";

  /** Default admin screenshot of the hero (media slot services.hero can replace it). */
  readonly hero_shot = 'assets/images/services/services-hero-shop-1600.webp';

  /** The 8 steps of "How software development works" (texts t.steps.*), built with the texts. */
  steps: ScrollStep[] = [];
  /** The cooperation steps (texts t.colab.item_1-5), above the development steps. */
  cooperationSteps: ScrollStep[] = [];
  /** The services of the tree under the devices (built with the texts). */
  offerItems: ServiceItem[] = [];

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
  this.offerItems = this.buildOffer();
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

  /**
   * @description The services of the tree: the 4 project types of the scope table (name,
   *   description; "includes" = its rows that the type has - "label (value)" where it depends) and
   *   the system audit (texts of the consultation card, its button); the tags of each from
   *   t.offer.tags[key] (what it is / platforms, taken from its description). The longer text and
   *   the own list of a type (and of the audit) are t.offer.details[id] (`text`, `includes`) - the
   *   short ones of the table / the consultation card are used where a language does not have them.
   * @returns The services in the order of the chips ([] while the texts are missing).
   */
  private buildOffer(): ServiceItem[] {
    const features = this.pricingFeatures;
    const tags = (key: string): string[] => {
      const list = this.t?.offer?.tags?.[key];
      return Array.isArray(list) ? list.filter((tag: unknown): tag is string => typeof tag === 'string' && !!tag) : [];
    };
    const filled = (text: unknown): text is string =>
      typeof text === 'string' && !!text.trim() && text !== MISSING_TEXT;
    const details = (id: string): { text: string; includes: string[] } => {
      const own = this.t?.offer?.details?.[id];
      return {
        text: filled(own?.text) ? own.text : '',
        includes: Array.isArray(own?.includes) ? own.includes.filter(filled) : [],
      };
    };
    const includes = (id: string) => features.flatMap(row => {
      const value = row.values?.[id];
      if (value === true) return [row.label];
      return typeof value === 'string' && value ? [`${row.label} (${value})`] : [];
    });
    const items: ServiceItem[] = this.pricingPackages
      .filter(pkg => OFFER_ICONS[pkg.id])
      .map(pkg => ({
        key: pkg.id,
        icon: OFFER_ICONS[pkg.id],
        name: pkg.name,
        description: details(pkg.id).text || (pkg.description ?? ''),
        includes: details(pkg.id).includes.length ? details(pkg.id).includes : includes(pkg.id),
        tags: tags(pkg.id),
      }));
    const audit = this.t?.consultation;
    if (audit?.audit_header) {
      items.push({
        key: 'audit', icon: 'search', name: audit.audit_header,
        description: details('audit').text || (audit.audit_text ?? ''),
        includes: details('audit').includes, tags: tags('audit'), cta: { label: audit.audit_button ?? '', type: 'audit' },
      });
    }
    return items;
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

  /**
   * @description "How we work" in the hero: scrolls to the cooperation steps (smooth, or at once
   *   when the visitor asks for less motion) without a router navigation.
   * @param event The click (its default jump is prevented).
   */
  scrollToCooperation(event: Event): void {
    event.preventDefault();
    const target = typeof document === 'undefined' ? null : document.getElementById('svc-cooperation');
    if (!target) return;
    const reduced = typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches;
    target.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'start' });
  }
}
