/**
 * @file product-detail.component.ts
 * @path src/app/apps/shop/public/product-detail/product-detail.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Product detail page of the public e-shop (gallery, variants, stock, add to cart).
 */

import { Component, OnInit, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterModule, TitleStrategy } from '@angular/router';
import { PageTitleStrategy } from '../../../../shared/services/page-title.strategy.service';
import { SeoService } from '../../../../shared/services/seo.service';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { ShopPublicService } from '../components/services/public-data.service';
import { CartService } from '../components/services/cart.service';
import { takeUntil } from 'rxjs/operators';
import { CommonModule } from '@angular/common';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { CurrencyService } from '../components/services/currency.service';
import { unitPrice } from '../components/unit-price';
import { ProductBuilderComponent } from '../components/builders/product-builder/product-builder.component';
import { FavoriteButtonComponent } from '../components/favorite-button/favorite-button.component';
import { RatingStarsComponent } from '../components/rating-stars/rating-stars.component';
import { ProductReviewsComponent } from './product-reviews/product-reviews.component';
import { LegalGuaranteeComponent } from '../components/legal-guarantee/legal-guarantee.component';

@Component({
  selector: 'app-product-detail',
  standalone: true,
  imports: [RouterModule, CommonModule, LegalGuaranteeComponent, ProductBuilderComponent, ProductReviewsComponent, RatingStarsComponent, FavoriteButtonComponent],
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
  private readonly seo = inject(SeoService);
  private readonly titleStrategy = inject(TitleStrategy);
  private readonly router = inject(Router);
  /** Address of the product in the route (slug or id). */
  private address = '';

  // Signals of the reactive UI
  product = signal<any>(null);
  selectedVariant = signal<any>(null);
  isLoading = signal(true);
  /** Why there is no product: it is not offered (any more), or it could not be loaded. */
  problem = signal<'not_found' | 'failed' | null>(null);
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
  /** Announced discount of the shown price: the lowest price of the 30 days before it, the percentage and the last day. */
  sale = computed<{ reference: number; percent: number; until: string | null } | null>(() => this.prices()?.sale ?? null);
  priceWithoutVat = computed(() => this.prices()?.price_without_vat ?? 0);

  /** Price of a unit of the chosen package ("99,60 Kč za 100 ml"), '' = not told. */
  unitText(): string {
    const { unit_code, unit_quantity } = this.product() ?? {};
    const price = unitPrice(this.currentPrice(), unit_code, this.selectedVariant()?.unit_quantity ?? unit_quantity);
    const text = (key: string) => this.localizationService.getText(`units.${key}`);
    return price === null ? '' : text('price').replace('{price}', this.getFormattedPrice(price)).replace('{unit}', text(unit_code));
  }

  currentStock = computed(() => {
    const variant = this.selectedVariant();
    return variant ? variant.stock_quantity : (this.product()?.stock_quantity || 0);
  });
  /** Most pieces the customer can choose. */
  maxQuantity = computed(() => this.cartService.limitOf(this.currentStock()));

  /** Stores with the pickup and whether the chosen goods are there; [] = no stores, or the goods are sold out everywhere. */
  stores = computed<{ id: number; name: string; address: string | null; opening_hours: string | null; there: boolean }[]>(() => {
    const variant = this.selectedVariant();
    return this.isAvailable() ? (this.product()?.pickup_stores ?? []).map((store: any) => ({ ...store, there: variant ? store.variants.includes(variant.id) : store.in_stock })) : [];
  });

  isAvailable = computed(() => this.currentStock() > 0 && this.currentPrice() > 0);

  /** There is something to tell about the safety of the goods. */
  hasSafetyData = computed(() => !!(this.product()?.manufacturer || this.product()?.model_type || this.product()?.safety_info));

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

  /** Language of the page - the texts of the goods follow it. */
  private readonly language = toSignal(this.currentLanguage$);

  constructor() {
    super();
    // Another currency or language: the same product with its prices and texts.
    let first = true;
    effect(() => {
      this.currencies.chosen();
      this.language();
      const id = untracked(() => this.product()?.id);
      if (!first && id) untracked(() => this.loadProduct(String(id)));
      first = false;
    });
    // Effect that adjusts the quantity to the stock automatically
    effect(() => {
      const stock = this.maxQuantity();
      if (this.selectedQuantity() > stock) {
        this.selectedQuantity.set(Math.max(1, stock));
      }
    });
  }

  override ngOnInit(): void {
    super.ngOnInit();
    this.route.paramMap.pipe(takeUntil(this.destroy$)).subscribe(params => {
      const slugOrId = params.get('slugOrId');
      if (slugOrId && slugOrId !== this.address) {
        this.address = slugOrId;
        this.loadProduct(slugOrId);
      }
    });
  }

  /** @description Loads the product of the address again (after an error). */
  retry(): void {
    this.loadProduct(this.address);
  }

  /**
   * @description Name of the goods in the title of the tab, their data for search engines and link previews; a page without goods
   *   is not to be listed.
   * @param product The shown product, null = none.
   */
  private describe(product: any): void {
    const path = `/shop/products/${this.address}`;
    if (this.titleStrategy instanceof PageTitleStrategy) this.titleStrategy.setSubject(product?.name ?? null, path);
    if (!product) {
      this.seo.describePage({ path, title: '', noindex: true });
      return;
    }
    const absolute = (url: string | null | undefined) => (url ? new URL(url, document.baseURI).href : undefined);
    const image = absolute(product.images?.find((i: any) => i.is_primary)?.url ?? product.images?.[0]?.url);
    const description = String(product.short_description || product.description || '').replace(/\s+/g, ' ').trim().slice(0, 300) || undefined;
    const prices = (product.variants?.length ? product.variants.map((v: any) => v.prices ?? product.prices) : [product.prices]).map((p: any) => p?.price_with_vat).filter((p: any) => p > 0);
    const availability = `https://schema.org/${product.stock_quantity > 0 ? 'InStock' : 'OutOfStock'}`;
    this.seo.describePage({
      path, title: product.name, description, image,
      jsonLd: {
        '@type': 'Product', name: product.name, ...(description && { description }), ...(image && { image }), ...(product.sku && { sku: product.sku }), ...(product.ean && !product.variants?.length && { gtin: product.ean }),
        ...(product.manufacturer?.name && { manufacturer: { '@type': 'Organization', name: product.manufacturer.name } }),
        ...(product.reviews && { aggregateRating: { '@type': 'AggregateRating', ratingValue: product.reviews.average, reviewCount: product.reviews.count } }),
        ...(prices.length && { offers: Math.min(...prices) === Math.max(...prices)
          ? { '@type': 'Offer', price: prices[0], priceCurrency: product.prices?.currency, availability }
          : { '@type': 'AggregateOffer', lowPrice: Math.min(...prices), highPrice: Math.max(...prices), offerCount: prices.length, priceCurrency: product.prices?.currency, availability } }),
      },
    });
  }

  override ngOnDestroy(): void {
    if (this.titleStrategy instanceof PageTitleStrategy) this.titleStrategy.setSubject(null, '');
    this.seo.describePage(null);
    super.ngOnDestroy();
  }

  loadProduct(id: string): void {
    this.isLoading.set(true);
    this.problem.set(null);
    this.shopService.getProductDetail(id).subscribe({
      next: (data) => {
        this.product.set(data);
        if (data.variants?.length > 0) {
          // The chosen variant stays when only the currency changed; at first the first one that can be bought.
          this.selectVariant(data.variants.find((v: any) => v.id === this.selectedVariant()?.id) ?? data.variants.find((v: any) => v.stock_quantity > 0) ?? data.variants[0]);
        } else {
          this.selectedVariant.set(null); // the variant of the product shown before
          const primary = data.images?.find((img: any) => img.is_primary);
          this.activeImage.set(primary?.url || data.images?.[0]?.url || 'assets/images/placeholder-product.png');
        }
        this.isLoading.set(false);
        this.moveToPresentAddress(data.slug);
        this.describe(data);
      },
      error: (err) => {
        console.error('Error loading product detail:', err);
        this.product.set(null);
        this.problem.set(err?.status === 404 ? 'not_found' : 'failed');
        this.isLoading.set(false);
        this.describe(null);
      }
    });
  }

  /** @description An address the product had before (or its number) turns into the present one - bookmarks and search engines learn it. */
  private moveToPresentAddress(slug: string | null | undefined): void {
    if (!slug || slug === this.address) return;
    this.address = slug;
    void this.router.navigate(['/shop/products', slug], { replaceUrl: true, queryParamsHandling: 'preserve', preserveFragment: true });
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

  /**
   * Attributes to choose the variant by, each with its values in the order of the variants; [] = the variants do not have the same
   * attributes, or two of them the same values - then they are chosen by their names.
   */
  choices = computed<{ id: number; name: string; values: { id: number; name: string }[] }[]>(() => {
    const variants: any[] = this.product()?.variants ?? [];
    const keyOf = (variant: any, field: string) => (variant.options ?? []).map((option: any) => option[field]).join();
    if (!variants.length || !variants[0].options?.length || variants.some(variant => keyOf(variant, 'attribute_id') !== keyOf(variants[0], 'attribute_id'))
      || new Set(variants.map(variant => keyOf(variant, 'value_id'))).size !== variants.length) return [];
    return variants[0].options.map((option: any, index: number) => ({
      id: option.attribute_id, name: option.attribute,
      values: [...new Map(variants.map(variant => [variant.options[index].value_id, { id: variant.options[index].value_id, name: variant.options[index].value }])).values()],
    }));
  });

  /** @description Whether the shown variant has the value. */
  hasValue(value: number): boolean {
    return !!this.selectedVariant()?.options?.some((option: any) => option.value_id === value);
  }

  /** @description The variant with the value and the other chosen ones, undefined = it is not made. */
  private variantWith(attribute: number, value: number): any {
    const wanted = (this.selectedVariant()?.options ?? []).map((option: any) => (option.attribute_id === attribute ? value : option.value_id));
    return this.product().variants.find((variant: any) => variant.options.every((option: any, index: number) => option.value_id === wanted[index]));
  }

  /** @description Whether the value can be bought together with the other chosen ones. */
  isOffered(attribute: number, value: number): boolean {
    return this.variantWith(attribute, value)?.stock_quantity > 0;
  }

  /** @description Chooses a value; when it is not made with the other chosen ones, the first variant with it that is in stock is shown. */
  chooseValue(attribute: number, value: number): void {
    const having = this.product().variants.filter((variant: any) => variant.options.some((option: any) => option.value_id === value));
    this.selectVariant(this.variantWith(attribute, value) ?? having.find((variant: any) => variant.stock_quantity > 0) ?? having[0]);
  }

  onVariantChange(event: Event): void {
    const variantId = Number((event.target as HTMLSelectElement).value);
    const variant = this.product().variants.find((v: any) => v.id === variantId);
    if (variant) this.selectVariant(variant);
  }

  /**
   * @description Link of an electronic address: a page as it is, an e-mail opens a new message.
   * @param contact E-mail or a http(s) address.
   */
  contactLink(contact: string): string {
    return /^https?:\/\//i.test(contact) ? contact : `mailto:${contact}`;
  }

  /** Description of the shown image: its own one, else the name of the variant / product. */
  activeAlt = computed(() => {
    const image = [...this.variantImages(), ...(this.product()?.images ?? [])].find((img: any) => img.url === this.activeImage());
    return image?.alt_text || this.selectedVariant()?.variant_name || this.product()?.name || '';
  });

  /**
   * @description Name of a thumbnail for a screen reader ("Mug, image 2").
   * @param name Description of the image.
   * @param index Order from 0.
   */
  imageLabel(name: string, index: number): string {
    return (this.t?.image_label ?? '{name} {number}').replace('{name}', name ?? '').replace('{number}', String(index + 1));
  }

  /** @description Address of a file of the shown product. */
  fileUrl(file: number): string {
    return this.shopService.productFileUrl(this.product().id, file);
  }

  /** @description Average of the reviews ("4,6"). */
  average(): string {
    return new Intl.NumberFormat(this.pageLocale()).format(this.product()?.reviews?.average ?? 0);
  }

  /** @description Type and size of a file ("PDF, 1,2 MB"). */
  fileNote(file: { type: string; size: number }): string {
    const [value, unit] = file.size >= 1048576 ? [file.size / 1048576, 'MB'] : [Math.max(file.size / 1024, 0.1), 'kB'];
    return `${file.type.toUpperCase()}, ${new Intl.NumberFormat(this.pageLocale(), { maximumFractionDigits: value < 10 ? 1 : 0 }).format(value)} ${unit}`;
  }

  /** @description Locale of the language of the page. */
  private pageLocale(): string {
    const language = this.localizationService.getCurrentLanguage();
    return language === 'cz' ? 'cs-CZ' : language === 'en' ? 'en-GB' : language;
  }

  setActiveImage(url: string): void {
    this.activeImage.set(url);
  }

  increaseQuantity(): void {
    this.selectedQuantity.update(q => Math.min(q + 1, this.maxQuantity()));
  }

  decreaseQuantity(): void {
    this.selectedQuantity.update(q => Math.max(1, q - 1));
  }

  getVariantPrice(variant: any): string {
    return this.getFormattedPrice((variant.prices ?? this.product()?.prices)?.price_with_vat ?? 0);
  }

  /** @description The last day of a sale in the language of the page. */
  saleDay(day: string): string {
    return new Date(`${day}T12:00:00`).toLocaleDateString(this.pageLocale(), { day: 'numeric', month: 'numeric', year: 'numeric' });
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

    // Fewer pieces than chosen (some are in the cart already) are said, not only cut.
    const added = this.cartService.addItem(product, variant, quantity);
    if (added < quantity) {
      this.alertDialogService.open(this.t?.errors?.alert_title, this.t?.errors?.max_stock?.replace('{count}', String(this.maxQuantity())), 'warning');
    }
    if (!added) return;
    this.addedToCart.set(true);
    setTimeout(() => this.addedToCart.set(false), 2000);
  }
}
