/**
 * @file about-us.component.ts
 * @path src/app/apps/web/public/about-us/about-us.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description "About us" page of the public web: who we are (with the picture of the media slot
 *   `about.story`), figures, what we do (rows with the media slots `about.service_1-3`), who we work for (4 groups of clients), milestones and the CTA. The page has no own
 *   data: the texts come from the translation section `about_us` (editable in the admin), the
 *   lists below only fix the order of their keys.
 * @dependencies BasePublicComponent, RouterModule, MediaSlotDirective, RevealDirective,
 *   RevealTextDirective, ScrollEffectDirective, CountUpDirective (public web motion),
 *   AudienceBentoComponent, AboutWhyComponent, GrowthPathComponent, ServiceCircuitComponent (the circuit of "What we do")
 */

import { Component, ChangeDetectionStrategy } from '@angular/core';
import { RouterModule } from '../web-providers';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { MediaSlotDirective } from '../../../../public/media/media-slot.directive';
import { RevealDirective } from '../motion/reveal.directive';
import { RevealTextDirective } from '../motion/reveal-text.directive';
import { ScrollEffectDirective } from '../motion/scroll-effect.directive';
import { CountUpDirective } from '../motion/count-up.directive';
import { AboutWhyComponent } from './about-why/about-why.component';
import { AudienceBentoComponent } from './audience-bento/audience-bento.component';
import { ServiceCircuitComponent } from './service-circuit/service-circuit.component';
import { GrowthPathComponent } from './growth-path/growth-path.component';

/** @description A service row: translation key and its media slot. */
interface ServiceRow {
  key: 'c1' | 'c2' | 'c3';
  slot: 'about.service_1' | 'about.service_2' | 'about.service_3';
  /** Default picture of the slot (an illustration in the style of the Services steps, 4:3). */
  image: string;
}

@Component({
  selector: 'app-about-us',
  standalone: true,
  imports: [RouterModule, MediaSlotDirective, RevealDirective, RevealTextDirective, ScrollEffectDirective, CountUpDirective, AudienceBentoComponent, AboutWhyComponent, GrowthPathComponent, ServiceCircuitComponent],
  templateUrl: './about-us.component.html',
  styleUrls: ['../shared-styles/theme.css', '../shared-styles/cta.css', '../../../../shared/styles/base.css', '../shared-styles/content-page.css', './about-us.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class AboutUsComponent extends BasePublicComponent {

  // Configuration of the base class
  protected readonly translationKey = 'about_us';
  protected override readonly loadSiteSettings = true;

  /** Default picture of the media slot `about.story` (a silhouette of a team until there is a real photo, 4:3). */
  readonly storyImage = 'assets/images/about/about-story.svg';

  /** Keys of the figures (`about_us.stats.s1` …). */
  readonly statKeys = ['s1', 's2', 's3'] as const;
  /** Thin decorative waves along the bottom of the figures (SVG paths in a 1440 × 120 box, computed once). */
  readonly statWaves = AboutUsComponent.waves(12);

  /** Service rows (`about_us.services.c1` …) with their media slots; the 1st and 3rd row have the picture on the left. */
  readonly services: readonly ServiceRow[] = [
    { key: 'c1', slot: 'about.service_1', image: 'assets/images/about/about-service-1.svg' },
    { key: 'c2', slot: 'about.service_2', image: 'assets/images/about/about-service-2.svg' },
    { key: 'c3', slot: 'about.service_3', image: 'assets/images/about/about-service-3.svg' },
  ];

  // The client groups (AudienceBentoComponent) and the milestones (GrowthPathComponent) know
  // their own keys (`about_us.approach.a1` …, `about_us.milestones.m1` …).

  // The other fields (t, socialLinks, settings) and methods (getIconUrl) come from BasePublicComponent.


  /**
   * @description Paths of the decorative waves under the figures: parallel, gently shifted sine
   *   curves, fainter towards the outer ones.
   * @param count Number of lines.
   * @returns One `d` attribute and stroke opacity per line.
   */
  static waves(count: number): { d: string; opacity: number }[] {
    const lines: { d: string; opacity: number }[] = [];
    for (let i = 0; i < count; i++) {
      let d = '';
      for (let x = -20; x <= 1460; x += 20) {
        const t = x / 1440;
        const y = 40 + i * 6 + Math.sin(t * Math.PI * 2.2 + 1.2 + i * 0.09) * 26 * (0.6 + 0.4 * Math.sin(t * Math.PI)) + Math.sin(t * 9 + i * 0.3) * 4;
        d += `${x === -20 ? 'M' : 'L'}${x} ${y.toFixed(1)} `;
      }
      lines.push({ d: d.trim(), opacity: +(0.06 + 0.22 * Math.sin(Math.PI * i / (count - 1))).toFixed(3) });
    }
    return lines;
  }
}
