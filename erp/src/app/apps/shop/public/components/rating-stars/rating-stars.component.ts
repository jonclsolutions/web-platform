/**
 * @file rating-stars.component.ts
 * @path src/app/apps/shop/public/components/rating-stars/rating-stars.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Stars of a rating as line icons, filled up to the value (also a part of a star).
 */

import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';

/** Outline of a star in a 24 × 24 box. */
export const STAR = 'M12 2.5l2.9 6.1 6.6.9-4.8 4.6 1.2 6.6L12 17.5l-5.9 3.2 1.2-6.6L2.5 9.5l6.6-.9z';

/**
 * @description Five stars; `label` tells the value to a screen reader.
 * @usage <app-rating-stars [value]="4.6" label="4,6 z 5" />
 */
@Component({
  selector: 'app-rating-stars',
  standalone: true,
  template: `
    <span class="stars" role="img" [attr.aria-label]="label()">
      @for (fill of fills(); track $index) {
        <span class="star" aria-hidden="true">
          <svg viewBox="0 0 24 24"><path [attr.d]="star" /></svg>
          <span class="full" [style.width.%]="fill"><svg viewBox="0 0 24 24"><path [attr.d]="star" /></svg></span>
        </span>
      }
    </span>`,
  styles: `
    .stars { display: inline-flex; gap: 2px; vertical-align: middle; color: #a16207; }
    .star { position: relative; display: inline-block; width: 1.1em; height: 1.1em; }
    svg { display: block; width: 1.1em; height: 1.1em; fill: none; stroke: currentColor; stroke-width: 1.6; stroke-linejoin: round; }
    .full { position: absolute; inset: 0 auto 0 0; overflow: hidden; }
    .full svg { fill: currentColor; }
  `,
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class RatingStarsComponent {
  readonly value = input.required<number>();
  readonly label = input('');
  readonly star = STAR;
  /** How much of every star is filled, in percent. */
  readonly fills = computed(() => [0, 1, 2, 3, 4].map(place => Math.round(Math.min(Math.max(this.value() - place, 0), 1) * 100)));
}
