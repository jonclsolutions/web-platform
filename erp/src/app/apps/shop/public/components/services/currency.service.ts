/**
 * @file currency.service.ts
 * @path src/app/apps/shop/public/components/services/currency.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Currency of the storefront: the ones the shop offers (the default one first) and the choice of
 *   the visitor, remembered in the browser. Prices come from the API in the chosen currency - nothing is
 *   converted here.
 * @dependencies PublicDataService (shop/public/settings)
 */

import { Injectable, computed, inject, signal } from '@angular/core';
import { PublicDataService } from '../../../../../shared/services/public-data.service';

/** Key of the remembered choice (needed for the function the visitor asked for - no consent). */
const STORAGE_KEY = 'shop_currency';

@Injectable({ providedIn: 'root' })
export class CurrencyService {
  private readonly api = inject(PublicDataService);
  private loaded = false;

  /** Offered currencies, the default one first ([] until loaded). */
  readonly options = signal<string[]>([]);
  /** Pieces of one item in an order (null = no limit). */
  readonly maxPerItem = signal<number | null>(null);
  /** The prices are with VAT (false = the seller is no VAT payer). */
  readonly withVat = signal(true);
  /** The e-shop has discount coupons. */
  readonly coupons = signal(true);
  /** The customer gets the invoice by e-mail. */
  readonly invoicesByEmail = signal(false);
  /** The e-shop uses favourite goods. */
  readonly favorites = signal(false);
  /** The checkout offers a reminder of an unfinished purchase. */
  readonly cartReminders = signal(false);
  /** Choice of the visitor (null = none, the API uses the default one). */
  readonly chosen = signal<string | null>(CurrencyService.stored());
  /** Currency the prices are in (null until the offer is known and nothing was chosen). */
  readonly current = computed(() => this.chosen() ?? this.options()[0] ?? null);

  /** @description Loads the offer once; a remembered currency that is not offered any more is forgotten. */
  load(): void {
    if (this.loaded) return;
    this.loaded = true;
    this.api.get<{ currencies?: string[]; max_per_item?: number | null; vat_payer?: boolean; coupons?: boolean; invoices_by_email?: boolean; favorites?: boolean; cart_reminders?: boolean }>('shop/public/settings').subscribe({
      next: answer => {
        const offered = answer?.currencies ?? [];
        if (this.chosen() && !offered.includes(this.chosen()!)) this.remember(null);
        this.options.set(offered);
        this.maxPerItem.set(answer?.max_per_item ?? null);
        this.withVat.set(answer?.vat_payer ?? true);
        this.coupons.set(answer?.coupons ?? true);
        this.invoicesByEmail.set(answer?.invoices_by_email ?? false);
        this.favorites.set(answer?.favorites ?? false);
        this.cartReminders.set(answer?.cart_reminders ?? false);
      },
      error: error => {
        this.loaded = false;
        console.error('Error loading the currencies:', error);
      }
    });
  }

  /**
   * @description The visitor chose a currency.
   * @param code Currency code.
   */
  choose(code: string): void {
    if (this.options().includes(code)) this.remember(code);
  }

  private remember(code: string | null): void {
    this.chosen.set(code);
    try {
      code ? localStorage.setItem(STORAGE_KEY, code) : localStorage.removeItem(STORAGE_KEY);
    } catch { /* a blocked storage only forgets the choice */ }
  }

  private static stored(): string | null {
    try {
      return localStorage.getItem(STORAGE_KEY);
    } catch {
      return null;
    }
  }
}
