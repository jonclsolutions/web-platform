/**
 * @file catalog.component.ts
 * @path src/app/apps/shop/public/catalog/catalog.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Product catalog page of the public e-shop (listing, filters, pagination).
 */

import { Component, computed, effect, ElementRef, HostListener, inject, OnInit, signal, untracked, viewChildren } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink, TitleStrategy } from '@angular/router';
import { Subscription } from 'rxjs';
import { FormsModule } from '@angular/forms';
import { BasePublicComponent } from '../../../../public/base-public.component';
import { IconComponent } from '../../../../shared/components/icon/icon.component';
import { SeoService } from '../../../../shared/services/seo.service';
import { PageTitleStrategy } from '../../../../shared/services/page-title.strategy.service';
import { CatalogAttribute, ShopPublicService } from '../components/services/public-data.service';
import { ProductBuilderComponent } from '../components/builders/product-builder/product-builder.component';
import { PaginationButtonsBuilderComponent } from '../components/builders/pagination-buttons-builder/pagination-buttons-builder.component';
import { takeUntil } from 'rxjs/operators';
import { CurrencyService } from '../components/services/currency.service';

/** Choices of the sorting in the address -> parameters of the API. */
const SORTS: Record<string, { sort_by: string; sort_direction: string }> = {
  '': { sort_by: 'created_at', sort_direction: 'desc' }, // while searching: the best match first (loadProducts)
  newest: { sort_by: 'created_at', sort_direction: 'desc' },
  name: { sort_by: 'name', sort_direction: 'asc' },
  price: { sort_by: 'price', sort_direction: 'asc' },
  'price-desc': { sort_by: 'price', sort_direction: 'desc' },
};

/** A category of the filter as the API sends it. */
interface CatalogCategory {
  id: number;
  name: string;
  /** Address of the category (`?category=`). */
  slug: string;
  description?: string | null;
  image_url?: string | null;
  parent_id?: number | null;
}

@Component({
  selector: 'app-catalog',
  standalone: true,
  imports: [
    FormsModule,
    RouterLink,
    IconComponent,
    ProductBuilderComponent,
    PaginationButtonsBuilderComponent
  ],
  templateUrl: './catalog.component.html',
  styleUrls: ['../shared-styles/theme.css', './catalog.component.css'],
})
export class CatalogComponent extends BasePublicComponent implements OnInit {

  protected readonly translationKey = 'catalog';

  private shopService = inject(ShopPublicService);
  private readonly currencies = inject(CurrencyService);

  private readonly router = inject(Router);
  private readonly titleStrategy = inject(TitleStrategy);
  private readonly route = inject(ActivatedRoute);
  private readonly seo = inject(SeoService);
  /** The running request of the goods - a newer one cancels it. */
  private request?: Subscription;

  /** Language of the page - the texts of the goods follow it. */
  private readonly language = toSignal(this.currentLanguage$);

  constructor() {
    super();
    // Another currency: the goods sold in it with their prices, from the first page. Another language: their texts.
    let first = true;
    let chosen: string | null | undefined;
    effect(() => {
      const currency = this.currencies.chosen();
      this.language();
      // A range of prices means nothing in another currency.
      if (!first && currency !== chosen) this.filters.priceFrom = this.filters.priceTo = null;
      chosen = currency;
      if (!first) untracked(() => { this.loadCategories(); this.loadAttributes(); this.reloadFromStart(); });
      first = false;
    });
  }

  /** Lists of values that open and close. */
  private readonly valueLists = viewChildren<ElementRef<HTMLDetailsElement>>('valueList');
  products = signal<any[]>([]);
  categories = signal<CatalogCategory[]>([]);
  totalItems = signal(0);
  totalPages = signal(1);
  isLoading = signal(false);
  /** The goods could not be loaded (not the same as "nothing found"). */
  failed = signal(false);
  /** The address asks for a category that is not in the e-shop (any more). */
  unknownCategory = signal(false);

  /** Choices of the page, the same as in its address (`?search=&category=&values=&price_from=&price_to=&sort=&page=`). */
  filters = { search: '', category: '', values: [] as number[], priceFrom: null as number | null, priceTo: null as number | null, sort: '', page: 1 };
  /** Currency of the prices of the filter. */
  readonly currency = computed(() => this.currencies.current() ?? 'EUR');
  /** Attributes the shown goods can be filtered by. */
  attributes = signal<CatalogAttribute[]>([]);
  /** Category and search the attributes are loaded for. */
  private attributesOf: string | null = null;

  /** @description The chosen category; the address has its slug, a link from before has its id. */
  get chosenCategory(): CatalogCategory | undefined {
    const wanted = this.filters.category;
    return wanted ? this.categories().find(category => category.slug === wanted) ?? this.categories().find(category => String(category.id) === wanted) : undefined;
  }

  /** @description Tiles over the goods: the categories one level below the chosen one, when at least one has an image; none while searching. */
  get tiles(): CatalogCategory[] {
    if (this.filters.search) return [];
    const all = this.categories();
    const parent = this.chosenCategory?.id ?? null;
    if (!parent && this.filters.category) return [];
    const below = all.filter(category => (category.parent_id ?? null) === parent);
    return below.some(category => category.image_url) ? below : [];
  }

  /** Categories in the order of the tree, the lower levels indented. */
  categoryChoices = computed(() => {
    const all = this.categories();
    const ids = new Set(all.map(category => category.id));
    const choices: { slug: string; label: string }[] = [];
    const add = (parent: number | null, level: number): void => {
      for (const category of all.filter(c => (c.parent_id && ids.has(c.parent_id) ? c.parent_id : null) === parent)) {
        choices.push({ slug: category.slug, label: '\u2013 '.repeat(level) + category.name });
        if (level < 10) add(category.id, level + 1);
      }
    };
    add(null, 0);
    return choices;
  });

  override ngOnInit(): void {
    super.ngOnInit();
    this.loadCategories();
    // The address decides what is shown: a link, a reload and Back show the same goods.
    this.route.queryParamMap.pipe(takeUntil(this.destroy$)).subscribe(params => {
      const sort = params.get('sort') ?? '';
      const price = (name: string) => { const value = Number.parseFloat(params.get(name) ?? ''); return value >= 0 ? value : null; };
      this.filters = {
        search: params.get('search') ?? '',
        category: params.get('category') ?? '',
        values: (params.get('values') ?? '').split(',').map(Number).filter(id => Number.isInteger(id) && id > 0),
        priceFrom: price('price_from'), priceTo: price('price_to'),
        // "The newest" is a choice of its own only while searching.
        sort: sort in SORTS && (sort !== 'newest' || params.get('search')) ? sort : '',
        page: Math.max(1, Number.parseInt(params.get('page') ?? '1', 10) || 1),
      };
      this.describe();
      this.loadProducts();
      if (this.attributesOf !== this.filters.category + '|' + this.filters.search) this.loadAttributes();
    });
  }

  /** @description Loads the categories of the filter. */
  private loadCategories(): void {
    this.shopService.getCategories()
      .pipe(takeUntil(this.destroy$))
      .subscribe({
        next: (res) => {
          this.categories.set(Array.isArray(res) ? res : []);
          this.describe();
        },
        error: (err) => console.error('Error loading categories:', err)
      });
  }

  /** @description Loads the attributes for the category and the search; without them the goods are shown all the same. */
  private loadAttributes(): void {
    const { category, search, values } = this.filters;
    this.attributesOf = category + '|' + search;
    this.shopService.getAttributes({ category, search: search.trim(), values: values.join(',') })
      .pipe(takeUntil(this.destroy$))
      .subscribe({
        next: attributes => this.attributes.set(attributes ?? []),
        error: () => this.attributes.set([]),
      });
  }

  /** @description Number of the chosen values of an attribute. */
  chosenOf(attribute: CatalogAttribute): number {
    return attribute.values.filter(value => this.filters.values.includes(value.id)).length;
  }

  /** @description Ticks / unticks a value; the goods change at once. */
  toggleValue(id: number): void {
    const { values } = this.filters;
    this.filters.values = values.includes(id) ? values.filter(other => other !== id) : [...values, id];
    this.applyFilters();
  }

  /** @description A click elsewhere or Escape closes the open list of values. */
  @HostListener('document:click', ['$event'])
  @HostListener('document:keydown.escape', ['$event'])
  closeValues(event: Event): void {
    for (const list of this.valueLists()) {
      const details = list.nativeElement;
      if (!details.open || (event.type === 'click' && details.contains(event.target as Node))) continue;
      details.open = false;
      if (event.type !== 'click') details.querySelector('summary')?.focus();
    }
  }

  /**
   * @description The chosen category in the title of the tab and for search engines: every category (and page of the list) is a page of its own,
   *   filters and sorting are not, results of a search are not to be listed.
   */
  private describe(): void {
    const category = this.chosenCategory;
    if (this.titleStrategy instanceof PageTitleStrategy) this.titleStrategy.setSubject(category?.name ?? null, '/shop/catalog');
    const address: Record<string, string> = { ...(category && { category: category.slug }), ...(this.filters.page > 1 && { page: String(this.filters.page) }) };
    this.seo.describePage({
      path: '/shop/catalog', query: new URLSearchParams(address).toString(),
      title: category?.name ?? '', description: category?.description?.replace(/\s+/g, ' ').trim().slice(0, 300) || undefined,
      image: category?.image_url ? new URL(category.image_url, document.baseURI).href : undefined, noindex: !!this.filters.search || this.unknownCategory(),
    });
  }

  override ngOnDestroy(): void {
    if (this.titleStrategy instanceof PageTitleStrategy) this.titleStrategy.setSubject(null, '');
    this.seo.describePage(null);
    super.ngOnDestroy();
  }

  /**
   * @description Goods of a category.
   * @param slug Its address, '' = all.
   */
  chooseCategory(slug: string): void {
    this.filters.category = slug;
    // Another category has other values.
    this.filters.values = [];
    this.applyFilters();
  }

  /** @description Loads the goods of the current choices. */
  loadProducts(): void {
    this.isLoading.set(true);
    this.failed.set(false);
    this.request?.unsubscribe();
    const { search, category, values, priceFrom, priceTo, sort, page } = this.filters;
    this.request = this.shopService.getProducts({ page, per_page: 15, search: search.trim(), category, values: values.join(','), price_from: priceFrom, price_to: priceTo, ...(search.trim() && !sort ? { sort_by: 'match', sort_direction: 'desc' } : SORTS[sort]) })
      .pipe(takeUntil(this.destroy$))
      .subscribe({
        next: (response) => {
          if (this.moves(response.meta)) return;
          this.products.set(response.data || []);
          this.totalItems.set(response.meta?.total || 0);   // pagination in meta (finding #6)
          this.totalPages.set(response.meta?.last_page || 1);
          this.isLoading.set(false);
          this.cdr.markForCheck();
        },
        error: (err) => {
          console.error('Error loading products:', err);
          this.isLoading.set(false);
          this.failed.set(true);
          this.products.set([]);
          this.cdr.markForCheck();
        }
      });
  }

  /**
   * @description Corrects an old link: an address the category had before leads to the present one, a page behind the last one to the last one.
   * @param meta Pages of the answer and `category` - the present address of the asked category, null = there is none.
   * @returns Whether the page goes elsewhere (the goods load again from there).
   */
  private moves(meta?: { last_page?: number; category?: string | null }): boolean {
    const { category, page } = this.filters;
    this.unknownCategory.set(!!category && meta?.category === null);
    if (this.unknownCategory()) this.describe();
    const last = meta?.last_page || 1;
    if (category && meta?.category && meta.category !== category) this.filters.category = meta.category;
    else if (page > last) this.filters.page = last;
    else return false;
    this.go(true);
    return true;
  }

  /** @description The first page again, also when the address stays the same (another currency). */
  private reloadFromStart(): void {
    if (this.filters.page > 1 || this.route.snapshot.queryParamMap?.has('price_from') || this.route.snapshot.queryParamMap?.has('price_to')) this.applyFilters();
    else this.loadProducts();
  }

  /** @description Another choice: from the first page. */
  applyFilters(): void {
    this.filters.page = 1;
    this.go();
  }

  /** @description All goods again (the sorting stays). */
  clearFilters(): void {
    this.filters.search = '';
    this.filters.category = '';
    this.filters.values = [];
    this.filters.priceFrom = this.filters.priceTo = null;
    this.applyFilters();
  }

  /** @description Another price range; a range entered the other way round is turned. */
  applyPrice(): void {
    const [from, to] = [this.filters.priceFrom, this.filters.priceTo].map(value => (typeof value === 'number' && value >= 0 ? value : null));
    [this.filters.priceFrom, this.filters.priceTo] = from !== null && to !== null && from > to ? [to, from] : [from, to];
    this.applyFilters();
  }

  /**
   * @description Another page of the goods.
   * @param page Number of the page.
   */
  onPageChange(page: number): void {
    this.filters.page = page;
    this.go();
  }

  /**
   * @description Writes the choices into the address (the empty ones left out) - the goods load from there.
   * @param replace The address before was wrong, Back must not return to it.
   */
  private go(replace = false): void {
    const { search, category, values, priceFrom, priceTo, sort, page } = this.filters;
    this.router.navigate([], {
      relativeTo: this.route,
      ...(replace ? { replaceUrl: true } : {}),
      queryParams: { search: search.trim() || null, category: category || null, values: values.join(',') || null, price_from: priceFrom, price_to: priceTo, sort: sort || null, page: page > 1 ? page : null },
    });
  }
}
