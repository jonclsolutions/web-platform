/**
 * @file catalog.component.ts
 * @path src/app/apps/shop/public/catalog/catalog.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Product catalog page of the public e-shop (listing, filters, pagination).
 */

import { Component, OnInit, effect, inject, signal, untracked } from '@angular/core';
import { RouterModule } from '@angular/router';
import { FormsModule } from '@angular/forms';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { ShopPublicService } from '../components/services/public-data.service';
import { ProductBuilderComponent } from '../components/builders/product-builder/product-builder.component';
import { PaginationButtonsBuilderComponent } from '../components/builders/pagination-buttons-builder/pagination-buttons-builder.component';
import { takeUntil } from 'rxjs/operators';
import { CurrencyService } from '../components/services/currency.service';

const CATALOG_CONFIG = {
  ENDPOINTS: { PRODUCT_DETAIL_BASE: '/shop/products' }
};

@Component({
  selector: 'app-catalog',
  standalone: true,
  imports: [
    RouterModule,
    FormsModule,
    ProductBuilderComponent,
    PaginationButtonsBuilderComponent
  ],
  templateUrl: './catalog.component.html',
  styleUrls: ['../shared-styles/theme.css', './catalog.component.css'],
})
export class CatalogComponent extends BasePublicComponent implements OnInit {

  protected readonly translationKey = 'catalog';
  readonly config = CATALOG_CONFIG;

  private shopService = inject(ShopPublicService);
  private readonly currencies = inject(CurrencyService);

  constructor() {
    super();
    // Another currency: the goods sold in it with their prices, from the first page.
    let first = true;
    effect(() => {
      this.currencies.chosen();
      if (!first) untracked(() => this.applyFilters());
      first = false;
    });
  }

  products = signal<any[]>([]);
  categories = signal<any[]>([]);
  totalItems = signal(0);
  totalPages = signal(1);
  isLoading = signal(false);
  showFilters = signal(false);

  filters: any = {
    page: 1,
    per_page: 15,
    search: '',
    category_id: '',
    sort_by: 'created_at',
    sort_direction: 'desc'
  };

  override ngOnInit(): void {
    super.ngOnInit();
    this.loadInitialData();
  }

  loadInitialData(): void {
    this.shopService.getCategories()
      .pipe(takeUntil(this.destroy$))
      .subscribe({
        next: (res) => this.categories.set(Array.isArray(res) ? res : []),
        error: (err) => console.error('Error loading categories:', err)
      });

    this.loadProducts();
  }

  loadProducts(): void {
    this.isLoading.set(true);

    const activeFilters = Object.keys(this.filters)
      .filter(key => this.filters[key] !== '' && this.filters[key] !== null)
      .reduce((obj: any, key) => {
        obj[key] = this.filters[key];
        return obj;
      }, {});

    this.shopService.getProducts(activeFilters)
      .pipe(takeUntil(this.destroy$))
      .subscribe({
        next: (response) => {
          this.products.set(response.data || []);
          this.totalItems.set(response.meta?.total || 0);   // pagination in meta (finding #6)
          this.totalPages.set(response.meta?.last_page || 1);
          this.isLoading.set(false);
          this.cdr.markForCheck();
        },
        error: (err) => {
          console.error('Error loading products:', err);
          this.isLoading.set(false);
          this.products.set([]);
          this.cdr.markForCheck();
        }
      });
  }

  toggleFilters(): void {
    this.showFilters.update(v => !v);
  }

  applyFilters(): void {
    this.filters.page = 1;
    this.loadProducts();
  }

  onPageChange(page: number): void {
    this.filters.page = page;
    this.loadProducts();
  }
}
