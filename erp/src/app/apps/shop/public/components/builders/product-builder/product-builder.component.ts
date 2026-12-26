/**
 * @file product-builder.component.ts
 * @path src/app/apps/shop/public/components/builders/product-builder/product-builder.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Presentational component responsible for rendering individual product cards within the catalog, handling thumbnail resolution and price formatting.
 * @dependencies
 * - CommonModule: Standard Angular utilities for structural directives.
 * - RouterModule: Enables navigation to specific product detail pages via templates (productLink).
 * @note 2026-11: the card linked to the non-existent /eshop/produkt/<slug> (404) - now
 *   /shop/products/<slug or id> like the cart, with the title as a crawlable <a href>.
 */

import { Component, Input } from '@angular/core';
import { CommonModule } from '@angular/common';
import { RouterModule } from '@angular/router';
import { FavoriteButtonComponent } from '../../favorite-button/favorite-button.component';
import { RatingStarsComponent } from '../../rating-stars/rating-stars.component';
import { unitPrice } from '../../unit-price';
import { BasePublicComponent } from '../../../../../../public/base-public.component';

/**
 * @description Component for building and displaying a product card.
 * @usage Used in catalog and listing views to represent a product entry.
 * @note Implements logic to gracefully handle missing image assets and formatted currency strings.
 */
@Component({
  selector: 'app-product-builder',
  standalone: true,
  imports: [CommonModule, RouterModule, RatingStarsComponent, FavoriteButtonComponent],
  templateUrl: './product-builder.component.html',
  styleUrls: ['../../../shared-styles/theme.css', './product-builder.component.css'],
})
export class ProductBuilderComponent extends BasePublicComponent {
  protected readonly translationKey = 'product_card';

  /** The product data object containing metadata, prices, and image arrays */
  @Input() product: any;

  /** @description Average of the reviews ("4,6"). */
  get average(): string {
    const language = this.localizationService.getCurrentLanguage();
    return new Intl.NumberFormat(language === 'cz' ? 'cs-CZ' : language).format(this.product?.reviews?.average ?? 0);
  }

  /**
   * @description Address of the product detail (route `shop/products/:slugOrId`; the language
   *   prefix is added by the URL serializer).
   * @returns `['/shop/products', slug]`, the id when the product has no slug.
   */
  get productLink(): (string | number)[] {
    return ['/shop/products', this.product?.slug || this.product?.id];
  }

  /**
   * @description Resolves the primary thumbnail URL for the product.
   * @returns A URL string or a fallback placeholder path.
   * @note Prioritizes explicitly defined primary images, then searches the image collection, finally falls back to a default asset.
   */
  getThumbnailUrl(): string {
    if (!this.product) return 'assets/images/placeholder-product.png';

    // 1. Primary image object priority
    if (this.product.primary_image?.url) {
      return this.product.primary_image.url;
    }

    // 2. Search image array for marked primary or default to first index
    if (this.product.images && this.product.images.length > 0) {
      const primary = this.product.images.find((img: any) => img.is_primary);
      if (primary?.url) return primary.url;
      return this.product.images[0].url;
    }

    // 3. Fallback to placeholder
    return 'assets/images/placeholder-product.png';
  }

  /** @description Price of a unit of the package the shown price belongs to, '' = not told. */
  get unitText(): string {
    const price = unitPrice(this.product?.list_price ?? this.product?.prices?.price_with_vat ?? 0, this.product?.unit_code, this.product?.unit_quantity);
    const text = (key: string) => this.localizationService.getText(`units.${key}`);
    return price === null ? '' : text('price').replace('{price}', this.formatMoney(price, this.product?.prices?.currency)).replace('{unit}', text(this.product.unit_code));
  }

  /**
   * @description Formats the price of the product in the currency of the visitor.
   * @returns A localized formatted string (e.g., "1.234,56 €").
   */
  getFormattedPrice(): string {
    return this.formatMoney(this.product?.list_price ?? (this.product?.prices?.price_with_vat || 0), this.product?.prices?.currency);
  }
}
