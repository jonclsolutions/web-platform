/**
 * @file product-reviews.component.ts
 * @path src/app/apps/shop/public/product-detail/product-reviews/product-reviews.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reviews of the goods below their detail: the average, how the shop makes sure they are of its customers (the law wants it told), and the reviews by pages.
 * @dependencies ShopPublicService (products/{id}/reviews), RatingStarsComponent, texts `reviews`
 */

import { ChangeDetectionStrategy, Component, effect, inject, input, signal, untracked } from '@angular/core';

import { BasePublicComponent } from '../../../../../public/base-public.component';
import { RatingStarsComponent } from '../../components/rating-stars/rating-stars.component';
import { ShopPublicService } from '../../components/services/public-data.service';

/** A published review. */
export interface ProductReview { id: number; rating: number; author: string | null; content: string | null; created_at: string }

/**
 * @description Section of the page of the goods.
 * @usage <app-product-reviews [product]="5" [summary]="{ average: 4.5, count: 12 }" />
 */
@Component({
  selector: 'app-product-reviews',
  standalone: true,
  imports: [RatingStarsComponent],
  templateUrl: './product-reviews.component.html',
  styleUrls: ['../../shared-styles/theme.css', './product-reviews.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class ProductReviewsComponent extends BasePublicComponent {
  protected readonly translationKey = 'reviews';

  readonly product = input.required<number>();
  readonly summary = input.required<{ average: number; count: number }>();
  readonly reviews = signal<ProductReview[]>([]);
  readonly state = signal<'loading' | 'shown' | 'failed'>('loading');
  /** There are older ones. */
  readonly hasMore = signal(false);
  private page = 0;

  private readonly shop = inject(ShopPublicService);

  constructor() {
    super();
    // Another product on the same page starts from its first review.
    effect(() => {
      this.product();
      untracked(() => { this.page = 0; this.reviews.set([]); this.load(); });
    });
  }

  /** @description Loads the next page. */
  load(): void {
    const product = this.product();
    this.state.set('loading');
    this.shop.getReviews(product, this.page + 1).subscribe({
      next: ({ reviews, more }) => {
        if (product !== this.product()) return;
        this.page++;
        this.reviews.update(shown => [...shown, ...reviews]);
        this.hasMore.set(more);
        this.state.set('shown');
      },
      error: () => this.state.set('failed')
    });
  }

  /** @description Rating for people ("4,6 z 5"). */
  outOf(value: number): string {
    return (this.t?.out_of ?? '{value} / 5').replace('{value}', new Intl.NumberFormat(this.locale()).format(value));
  }

  /** @description Day of a review. */
  day(value: string): string {
    return new Date(value).toLocaleDateString(this.locale());
  }

  /** @description Locale of the language of the page. */
  private locale(): string {
    const language = this.localizationService.getCurrentLanguage();
    return language === 'cz' ? 'cs-CZ' : language === 'en' ? 'en-GB' : language;
  }
}
