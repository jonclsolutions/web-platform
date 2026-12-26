/**
 * @file favorites.component.ts
 * @path src/app/apps/shop/public/favorites/favorites.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page with the favourite goods of this browser as cards of the catalogue. Goods that are not offered any more are counted.
 * @dependencies FavoritesService, ShopPublicService (products?ids), ProductBuilderComponent
 */

import { ChangeDetectionStrategy, Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';

import { BasePublicComponent } from '../../../../public/base-public.component';
import { ProductBuilderComponent } from '../components/builders/product-builder/product-builder.component';
import { CurrencyService } from '../components/services/currency.service';
import { FavoritesService } from '../components/services/favorites.service';
import { ShopPublicService } from '../components/services/public-data.service';

/**
 * @description Page `/shop/favorites`.
 * @usage Lazy route of the storefront.
 */
@Component({
  selector: 'app-shop-favorites',
  standalone: true,
  imports: [RouterLink, ProductBuilderComponent],
  templateUrl: './favorites.component.html',
  styleUrls: ['../shared-styles/theme.css', './favorites.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class FavoritesComponent extends BasePublicComponent {
  protected readonly translationKey = 'favorites';

  private readonly favorites = inject(FavoritesService);
  private readonly shop = inject(ShopPublicService);
  private readonly currencies = inject(CurrencyService);
  private readonly language = toSignal(this.currentLanguage$);

  readonly state = signal<'loading' | 'shown' | 'failed'>('loading');
  /** Goods the shop offers now, null = not loaded yet. */
  private readonly loaded = signal<any[] | null>(null);
  /** In the order of the favourites; goods taken off by their heart disappear at once. */
  readonly goods = computed(() => this.favorites.ids().flatMap(id => this.loaded()?.find(product => product.id === id) ?? []));
  /** Favourites that are not offered any more. */
  readonly gone = computed(() => (this.loaded() ? this.favorites.count() - this.goods().length : 0));

  constructor() {
    super();
    // Another currency or language: other prices and names.
    effect(() => {
      this.currencies.chosen();
      this.language();
      untracked(() => this.load());
    });
  }

  /** @description Loads the goods of the list. */
  load(): void {
    const ids = this.favorites.ids();
    if (!ids.length) {
      this.loaded.set([]);
      this.state.set('shown');
      return;
    }
    this.state.set('loading');
    this.shop.getProducts({ ids: ids.join(','), per_page: ids.length }).subscribe({
      next: page => { this.loaded.set(page.data ?? []); this.state.set('shown'); },
      error: () => this.state.set('failed')
    });
  }

  /** @description Forgets the goods that are not offered any more. */
  forgetGone(): void {
    const offered = this.goods().map(product => product.id);
    this.favorites.ids().filter(id => !offered.includes(id)).forEach(id => this.favorites.toggle(id));
  }
}
