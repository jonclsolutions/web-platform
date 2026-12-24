/**
 * @file product-detail.component.ts
 * @path src/app/apps/shop/public/product-detail/product-detail.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Product detail page of the public e-shop (gallery, variants, stock, add to cart).
 */

import { Component, OnInit, computed, effect, inject, signal, untracked } from '@angular/core';
import { ActivatedRoute, RouterModule } from '@angular/router';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { ShopPublicService } from '../components/services/public-data.service';
import { CartService } from '../components/services/cart.service';
import { takeUntil } from 'rxjs/operators';
import { CommonModule } from '@angular/common';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { CurrencyService } from '../components/services/currency.service';

@Component({
  selector: 'app-product-detail',
  standalone: true,
  imports: [RouterModule, CommonModule],
  templateUrl: './product-detail.component.html',
  styleUrls: ['../shared-styles/theme.css', '../shared-styles/quantity.css', './product-detail.component.css'],
})
export class ProductDetailComponent extends BasePublicComponent implements OnInit {

  protected readonly translationKey = 'product_detail';

  private route = inject(ActivatedRoute);
  private shopService = inject(ShopPublicService);
  public cartService = inject(CartService);
  /** Dialog of the add-to-cart errors (was `window.alert()`, finding #45). */
  private alertDialogService = inject(AlertDialogService);

  private readonly currencies = inject(CurrencyService);

  // Signals of the reactive UI
  product = signal<any>(null);
  selectedVariant = signal<any>(null);
  isLoading = signal(true);
  activeImage = signal<string | null>(null);
  selectedQuantity = signal<number>(1);
  addedToCart = signal<boolean>(false);

  // Computeds of the derived state
  variantImages = computed(() => this.selectedVariant()?.images || []);
  generalImages = computed(() => {
    const allImgs = this.product()?.images || [];
    return allImgs.filter((img: any) => !img.variant_id);
  });

  /** Prices of the chosen variant (else of the product) in the currency of the visitor; null = not sold in it. */
  prices = computed(() => this.selectedVariant()?.prices ?? this.product()?.prices ?? null);
  currentPrice = computed(() => this.prices()?.price_with_vat ?? 0);
  priceWithoutVat = computed(() => this.prices()?.price_without_vat ?? 0);

  currentStock = computed(() => {
    const variant = this.selectedVariant();
    return variant ? variant.stock_quantity : (this.product()?.stock_quantity || 0);
  });

  isAvailable = computed(() => this.currentStock() > 0 && this.currentPrice() > 0);

  currentCartItemId = computed(() => {
    const prod = this.product();
    if (!prod) return '';
    const variant = this.selectedVariant();
    const variantIdStr = variant?.id || 'novariant';
    return `${prod.id}_${variantIdStr}`;
  });

  isInCart = computed(() => {
    const itemId = this.currentCartItemId();
    return this.cartService.cartItems().some(item => item.id === itemId);
  });

  constructor() {
    super();
    // Another currency: the same product with its prices.
    let first = true;
    effect(() => {
      this.currencies.chosen();
      const id = untracked(() => this.product()?.id);
      if (!first && id) untracked(() => this.loadProduct(String(id)));
      first = false;
    });
    // Effect that adjusts the quantity to the stock automatically
    effect(() => {
      const stock = this.currentStock();
      if (this.selectedQuantity() > stock) {
        this.selectedQuantity.set(Math.max(1, stock));
      }
    });
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.route.paramMap.pipe(takeUntil(this.destroy$)).subscribe(params => {
      const slugOrId = params.get('slugOrId');
      if (slugOrId) this.loadProduct(slugOrId);
    });
  }

  loadProduct(id: string): void {
    this.isLoading.set(true);
    this.shopService.getProductDetail(id).subscribe({
      next: (data) => {
        this.product.set(data);
        if (data.variants?.length > 0) {
          // The chosen variant stays when only the currency changed.
          this.selectVariant(data.variants.find((v: any) => v.id === this.selectedVariant()?.id) ?? data.variants[0]);
        } else {
          this.selectedVariant.set(null); // the variant of the product shown before
          const primary = data.images?.find((img: any) => img.is_primary);
          this.activeImage.set(primary?.url || data.images?.[0]?.url || 'assets/images/placeholder-product.png');
        }
        this.isLoading.set(false);
      },
      error: (err) => {
        console.error('Error loading product detail:', err);
        this.isLoading.set(false);
      }
    });
  }

  selectVariant(variant: any): void {
    this.selectedVariant.set(variant);
    if (variant.images?.length > 0) {
      this.activeImage.set(variant.images[0].url);
    } else {
      const primary = this.product().images?.find((img: any) => img.is_primary);
      this.activeImage.set(primary?.url || this.product().images?.[0]?.url);
    }
  }

  onVariantChange(event: Event): void {
    const variantId = Number((event.target as HTMLSelectElement).value);
    const variant = this.product().variants.find((v: any) => v.id === variantId);
    if (variant) this.selectVariant(variant);
  }

  setActiveImage(url: string): void {
    this.activeImage.set(url);
  }

  increaseQuantity(): void {
    this.selectedQuantity.update(q => Math.min(q + 1, this.currentStock()));
  }

  decreaseQuantity(): void {
    this.selectedQuantity.update(q => Math.max(1, q - 1));
  }

  getVariantPrice(variant: any): string {
    return this.getFormattedPrice((variant.prices ?? this.product()?.prices)?.price_with_vat ?? 0);
  }

  getFormattedPrice(value: number): string {
    return this.formatMoney(value, this.product()?.prices?.currency ?? this.currencies.current() ?? undefined);
  }

  addToCart(): void {
    if (!this.isAvailable()) {
      this.alertDialogService.open(this.t?.errors?.alert_title, this.t?.errors?.unavailable, 'warning');
      return;
    }
    const product = this.product();
    const variant = this.selectedVariant();
    const quantity = this.selectedQuantity();

    if (quantity > this.currentStock()) {
      this.alertDialogService.open(this.t?.errors?.alert_title, this.t?.errors?.max_stock?.replace('{count}', String(this.currentStock())), 'warning');
      return;
    }

    this.cartService.addItem(product, variant, quantity);
    this.addedToCart.set(true);
    setTimeout(() => this.addedToCart.set(false), 2000);
  }
}
