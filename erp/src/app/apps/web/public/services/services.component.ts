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
 *   RevealTextDirective, ScrollEffectDirective (public web motion), MediaSlotDirective, ScrollStepsComponent,
 *   ServicesShelfComponent (what we build), ServicesBranchesComponent (further development)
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
import { ServiceFact, ServiceOffer, ServicesShelfComponent } from './services-shelf/services-shelf.component';
import { ServicesBranchesComponent } from './services-branches/services-branches.component';
import { ServiceModelName } from './models/service-models';
import { ServicesMoreComponent } from './services-more/services-more.component';
import { MISSING_TEXT } from '../../../../shared/utils/missing-text';

/** Keys of the development steps (texts `services.steps.<key>_title` / `_text`), in order. */
export const STEP_KEYS = ['analysis', 'design', 'development', 'integration', 'testing', 'launch', 'handover', 'support'] as const;

/** Number of cooperation steps (texts `services.colab.item_<n>.header` / `.text`). */
export const COOPERATION_COUNT = 5;

/** A service of the page: its key in the texts, its 3D model and the topic of its button. */
interface OfferModel { key: string; model: ServiceModelName; contact?: string }

/** Services on the shelf, in order (texts `services.offer.main.<key>`). */
const SHELF_MODELS: readonly OfferModel[] = [
  { key: 'web-presentation', model: 'web' },
  { key: 'web-app', model: 'app' },
  { key: 'eshop', model: 'shop' },
  { key: 'monitoring', model: 'server', contact: 'support' },
];

/** Cards of the further development, in order (texts `services.offer.next.<key>`). */
const NEXT_MODELS: readonly OfferModel[] = [
  { key: 'desktop', model: 'desktop' },
  { key: 'mobile', model: 'mobile' },
  { key: 'audit', model: 'audit', contact: 'audit' },
];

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
  imports: [CommonModule, RouterModule, RevealDirective, RevealTextDirective, ScrollEffectDirective, MediaSlotDirective, ScrollStepsComponent, ServicesShelfComponent, ServicesBranchesComponent, ServicesMoreComponent],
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
  /** The services of the shelf under the devices (built with the texts). */
  offerItems: ServiceOffer[] = [];
  /** The cards of the further development under the shelf. */
  nextItems: ServiceOffer[] = [];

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
  this.offerItems = this.buildOffer(SHELF_MODELS, this.t?.offer?.main);
  this.nextItems = this.buildOffer(NEXT_MODELS, this.t?.offer?.next, 4);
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
   * @description Builds the services from the translations. On the shelf (SHELF_MODELS): texts from
   *   t.offer.main[key]. The cards of the further development (NEXT_MODELS): t.offer.next[key]; the
   *   name of an application is the one of the scope table, of the audit the one of its card
   *   (`consultation`). Own texts: name, title, text, includes, facts (label, value, note), button.
   * @note A text a language does not have is taken from the scope table (`pricing`) or from the
   *   card of the audit; a service that has no name or no text at all is left out.
   * @param models The services of the block, in order.
   * @param own Own texts of the block by key.
   * @param rows Highest number of rows taken from the scope table.
   * @returns The services ([] while the texts are missing).
   */
  private buildOffer(models: readonly OfferModel[], own: Record<string, any> | undefined, rows = Infinity): ServiceOffer[] {
    const filled = (text: unknown): text is string =>
      typeof text === 'string' && !!text.trim() && text !== MISSING_TEXT;
    const first = (...texts: unknown[]): string => texts.find(filled) ?? '';
    const scopeRows = (id: string) => this.pricingFeatures.flatMap(row => {
      const value = row.values?.[id];
      if (value === true) return [row.label];
      return typeof value === 'string' && value ? [`${row.label} (${value})`] : [];
    }).slice(0, rows);
    const audit = this.t?.consultation;
    return models.map(({ key, model, contact }): ServiceOffer => {
      const texts = own?.[key];
      const shared = key === 'audit'
        ? { name: audit?.audit_header, description: audit?.audit_text }
        : this.pricingPackages.find(item => item.id === key);
      const name = first(texts?.name, shared?.name);
      const includes: string[] = Array.isArray(texts?.includes) ? texts.includes.filter(filled) : [];
      const facts: Partial<ServiceFact>[] = Array.isArray(texts?.facts) ? texts.facts : [];
      const button = first(texts?.button, key === 'audit' ? audit?.audit_button : '');
      return {
        key, model, name, title: first(texts?.title, name), text: first(texts?.text, shared?.description),
        includes: includes.length ? includes : scopeRows(key),
        facts: facts.filter(fact => filled(fact?.label) && filled(fact?.value))
          .map(fact => ({ label: fact.label!, value: fact.value!, ...(filled(fact.note) ? { note: fact.note } : {}) })),
        ...(button ? { cta: { label: button, ...(contact ? { type: contact } : {}) } } : {}),
      };
    }).filter(item => item.name && item.text);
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
