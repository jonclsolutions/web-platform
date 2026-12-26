/**
 * @file shop-header.component.ts
 * @path src/app/apps/shop/public/components/shop-header/shop-header.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Presentational component for the e-shop header, handling UI state for navigation and cart
 *   access. The language switcher is in the footer (FooterLanguageSwitcherComponent, 2026-11).
 * @dependencies
 * - CartService: Provides reactive access to cart item counts and status.
 * - PublicDataService: Fetches global site branding and configuration.
 * - Angular Router: Enables navigation to cart or shop pages.
 * - LocalizationService: Translations of the `shop` module.
 */

import { ChangeDetectorRef, Component, ElementRef, HostListener, OnDestroy, OnInit, inject, viewChild } from '@angular/core';
import { NavigationEnd, RouterModule, Router } from '@angular/router';
import { Subject } from 'rxjs';
import { filter, startWith, takeUntil } from 'rxjs/operators';
import { CartService } from '../services/cart.service';
import { PublicDataService } from '../../../../../shared/services/public-data.service';
import { LocalizationService } from '../../../../../shared/services/localization.service';
import { CurrencyService } from '../services/currency.service';
import { FavoritesService } from '../services/favorites.service';
import { ShopPublicService } from '../services/public-data.service';

/**
 * @description Component for the e-shop navigation header.
 * @usage Provides a persistent navigation bar with contact details and cart status.
 * @note Implements a HostListener to react to scroll events for sticky UI effects.
 */
@Component({
  selector: 'app-shop-header',
  standalone: true,
  imports: [RouterModule],
  templateUrl: './shop-header.component.html',
  styleUrls: ['../../shared-styles/theme.css', './shop-header.component.css']
})
export class ShopHeaderComponent implements OnInit, OnDestroy {
  isScrolled = false;

  siteSettings: any = null;

  /** Texts of the `header` section of the shop translations. */
  t: any = null;

  /** Currencies offered to the visitor. */
  readonly currencies = inject(CurrencyService);

  readonly favorites = inject(FavoritesService);

  /** The catalogue is shown. */
  inCatalog = false;
  /** Main categories of the menu, loaded when it opens for the first time. */
  categories: { id: number; name: string; slug: string }[] = [];
  /** Language the categories are loaded in. */
  private categoriesIn: string | null = null;
  private readonly menu = viewChild<ElementRef<HTMLDetailsElement>>('categoryMenu');
  private readonly shop = inject(ShopPublicService);

  private destroy$ = new Subject<void>();

  constructor(
    private router: Router,
    public cartService: CartService,
    private publicDataService: PublicDataService,
    private localizationService: LocalizationService,
    private cdr: ChangeDetectorRef
  ) {
    this.localizationService.setModule('shop');
    this.currencies.load();
  }

  /**
   * @description Initializes header texts and site branding.
   */
  ngOnInit(): void {
    this.localizationService.currentTranslations$
      .pipe(takeUntil(this.destroy$))
      .subscribe(translations => {
        this.t = translations?.header ?? null;
        this.cdr.markForCheck();
      });

    this.router.events.pipe(filter(event => event instanceof NavigationEnd), startWith(null), takeUntil(this.destroy$)).subscribe(() => {
      this.inCatalog = /\/shop(\/catalog)?$/.test(this.router.url.split(/[?#]/)[0]);
      this.cdr.markForCheck();
    });

    this.publicDataService.get<{settings: any}>('public/legal/config')
      .subscribe({
        next: (data) => {
          this.siteSettings = data.settings;
          this.cdr.markForCheck();
        },
        error: (err) => console.error('Error loading header site data:', err)
      });
  }

  /**
   * @description Monitors scroll position to toggle the 'scrolled' class on the header element.
   */
  @HostListener('window:scroll', [])
  onWindowScroll() {
    this.isScrolled = window.scrollY > 20;
  }

  /**
   * @description The menu was opened or closed: the main categories in the language of the page.
   * @param open It is open.
   */
  loadCategories(open: boolean): void {
    const lang = this.localizationService.getCurrentLanguage();
    if (!open || this.categoriesIn === lang) return;
    this.categoriesIn = lang;
    this.shop.getCategories().pipe(takeUntil(this.destroy$)).subscribe({
      next: categories => {
        this.categories = (categories ?? []).filter((category: any) => !category.parent_id);
        this.cdr.markForCheck();
      },
      // The link to all goods stays; the next opening tries it again.
      error: () => { this.categoriesIn = null; },
    });
  }

  /** @description A click elsewhere or Escape closes the menu. */
  @HostListener('document:click', ['$event'])
  @HostListener('document:keydown.escape', ['$event'])
  closeMenu(event: Event): void {
    const menu = this.menu()?.nativeElement;
    if (!menu?.open || (event.type === 'click' && menu.contains(event.target as Node))) return;
    menu.open = false;
    if (event.type !== 'click') menu.querySelector('summary')?.focus();
  }

  /** @description Looks for the text in the catalogue. */
  search(event: Event, text: string): void {
    event.preventDefault();
    this.router.navigate(['/shop/catalog'], { queryParams: { search: text.trim() || null } });
  }

  /**
   * @description Navigates to the shopping cart interface.
   */
  openCart() { this.router.navigate(['/shop/cart']); }

  ngOnDestroy(): void {
    this.destroy$.next();
    this.destroy$.complete();
  }
}
