/**
 * @file order-reviews.component.ts
 * @path src/app/apps/shop/public/order/order-reviews/order-reviews.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reviews on the page of a delivered order: stars, a text and a shown name for every product; the buyer can change them and take them back.
 * @dependencies ShopPublicService (orders/{number}/review), texts `reviews`
 */

import { ChangeDetectionStrategy, Component, inject, input, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';

import { BasePublicComponent } from '../../../../../public/base-public.component';
import { OrderReview, PublicOrder } from '../../components/interfaces/public-order.interface';
import { STAR } from '../../components/rating-stars/rating-stars.component';
import { ShopPublicService } from '../../components/services/public-data.service';

/**
 * @description Section of the page of an order.
 * @usage <app-order-reviews [number]="number" [key]="key" [goods]="order.reviews" (changed)="show($event)" />
 */
@Component({
  selector: 'app-order-reviews',
  standalone: true,
  imports: [FormsModule],
  templateUrl: './order-reviews.component.html',
  styleUrls: ['../../shared-styles/theme.css', '../order.component.css', './order-reviews.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class OrderReviewsComponent extends BasePublicComponent {
  protected readonly translationKey = 'reviews';

  readonly number = input.required<string>();
  readonly key = input.required<string>();
  readonly goods = input.required<OrderReview[]>();
  /** The order after the change. */
  readonly changed = output<PublicOrder>();

  /** Edited review, null = none. */
  readonly edited = signal<OrderReview | null>(null);
  /** Goods whose review is to be deleted, waiting for the answer. */
  readonly asked = signal<number | null>(null);
  readonly saving = signal(false);
  /** What the last change ended with. */
  readonly notice = signal<'' | 'saved' | 'deleted' | 'failed'>('');
  readonly star = STAR;
  readonly values = [1, 2, 3, 4, 5];

  private readonly shop = inject(ShopPublicService);

  /** @description Opens the form with what was written. */
  edit(goods: OrderReview): void {
    this.notice.set('');
    this.asked.set(null);
    this.edited.set({ ...goods });
  }

  /** @description Chooses the stars. */
  rate(rating: number): void {
    this.edited.update(review => review && { ...review, rating });
  }

  /** @description Publishes the review. */
  save(): void {
    const review = this.edited();
    if (review?.rating) this.send(review, 'saved');
  }

  /** @description Takes the review back. */
  remove(goods: OrderReview): void {
    this.send({ ...goods, rating: null, author: null, content: null }, 'deleted');
  }

  /** @description Sends a change. */
  private send(review: OrderReview, done: 'saved' | 'deleted'): void {
    if (this.saving()) return;
    this.saving.set(true);
    this.notice.set('');
    this.shop.sendReview(this.number(), this.key(), review).pipe(finalize(() => this.saving.set(false))).subscribe({
      next: order => {
        this.edited.set(null);
        this.asked.set(null);
        this.notice.set(done);
        this.changed.emit(order);
      },
      error: () => this.notice.set('failed')
    });
  }

  /** @description Name of a number of stars for a screen reader. */
  outOf(value: number): string {
    return (this.t?.out_of ?? '{value} / 5').replace('{value}', String(value));
  }
}
