/**
 * @file favorite-button.component.ts
 * @path src/app/apps/shop/public/components/favorite-button/favorite-button.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Heart that adds goods to the favourites; it is not there when the e-shop does not use them.
 * @dependencies FavoritesService, CurrencyService (settings of the e-shop), texts `favorites`
 */

import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';

import { BasePublicComponent } from '../../../../../public/base-public.component';
import { CurrencyService } from '../services/currency.service';
import { FavoritesService } from '../services/favorites.service';

/**
 * @description Button with two states.
 * @usage <app-favorite-button [product]="5" name="Mug" /> - `showText` adds the text next to the heart.
 */
@Component({
  selector: 'app-favorite-button',
  standalone: true,
  template: `
    @if (used()) {
      <button type="button" [class.on]="chosen()" [class.with-text]="showText()" [attr.aria-pressed]="chosen()" [attr.aria-label]="showText() ? null : t?.button + ': ' + name()" (click)="favorites.toggle(product())">
        <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M12 20.5C5.5 15.5 3 12.3 3 8.9A4.9 4.9 0 0 1 7.9 4c1.7 0 3.2.8 4.1 2.2A4.9 4.9 0 0 1 16.1 4 4.9 4.9 0 0 1 21 8.9c0 3.4-2.5 6.6-9 11.6z" /></svg>
        @if (showText()) { <span>{{ chosen() ? t?.added : t?.button }}</span> }
      </button>
    }`,
  styles: `
    button { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-width: 44px; min-height: 44px; padding: 0; border: 0; background: rgba(255, 255, 255, 0.9); color: #171717; font: inherit; font-size: 0.9rem; font-weight: 600; cursor: pointer; }
    button.with-text { padding: 0 4px; background: none; }
    svg { fill: none; stroke: currentColor; stroke-width: 1.7; stroke-linejoin: round; }
    .on svg { fill: #b91c1c; stroke: #b91c1c; }
    button:focus-visible { outline: 2px solid #171717; outline-offset: 2px; }
  `,
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class FavoriteButtonComponent extends BasePublicComponent {
  protected readonly translationKey = 'favorites';

  readonly product = input.required<number>();
  readonly name = input('');
  readonly showText = input(false);
  readonly favorites = inject(FavoritesService);
  /** The e-shop uses the favourites. */
  readonly used = inject(CurrencyService).favorites;
  readonly chosen = computed(() => this.favorites.has(this.product()));
}
