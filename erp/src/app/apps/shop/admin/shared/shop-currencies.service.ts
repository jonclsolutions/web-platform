/**
 * @file shop-currencies.service.ts
 * @path src/app/apps/shop/admin/shared/shop-currencies.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Currencies the shop sells in, for the forms with prices (the default one first), and whether the seller is a VAT payer. Loaded once
 *   and again after the settings were saved.
 * @dependencies DataHandler (GET shop/settings/currencies)
 */

import { Injectable, inject } from '@angular/core';
import { BehaviorSubject, Observable, map } from 'rxjs';

import { DataHandler } from '../../../../core/services/data-handler.service';
import { BASE_CURRENCY } from './currency-prices';

@Injectable({ providedIn: 'root' })
export class ShopCurrenciesService {
  private readonly dataHandler = inject(DataHandler);
  private readonly shown = new BehaviorSubject<string[]>([BASE_CURRENCY]);
  private readonly payer = new BehaviorSubject(true);
  private loaded = false;

  /** @description Shown currencies, the default one first (EUR until loaded). */
  get shown$(): Observable<string[]> {
    if (!this.loaded) this.reload();
    return this.shown.asObservable();
  }

  /** @description Shown currencies that need a price of their own (all but EUR). */
  get others$(): Observable<string[]> {
    return this.shown$.pipe(map(codes => codes.filter(code => code !== BASE_CURRENCY)));
  }

  /** @description Whether the prices are with VAT (true until loaded). */
  get vatPayer$(): Observable<boolean> {
    if (!this.loaded) this.reload();
    return this.payer.asObservable();
  }

  /** @description Loads the list (quietly - without it the forms offer EUR only). */
  reload(): void {
    this.loaded = true;
    this.dataHandler.getInBackground<{ currencies: string[]; vat_payer?: boolean }>('shop/settings/currencies').subscribe({
      next: answer => {
        if (answer?.currencies?.length) this.shown.next(answer.currencies);
        this.payer.next(answer?.vat_payer ?? true);
      },
      error: error => { this.loaded = false; console.error('Error loading the currencies:', error); }
    });
  }
}
