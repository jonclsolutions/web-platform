/**
 * @file sales-settings.component.ts
 * @path src/app/apps/shop/admin/sales-settings/sales-settings.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Settings of the sale: the currencies customers may choose and the one they see first, VAT by the
 *   country of the customer (One Stop Shop) with its rates and the sales to the other EU countries.
 * @dependencies DataHandler (GET / PUT shop/settings/sales), ShopCurrenciesService
 */

import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';

import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { countryOptions } from '../../shared/delivery-countries';
import { ShopCurrenciesService } from '../shared/shop-currencies.service';

/** Settings of the sale (API ShopSiteSettingController::showSales). */
export interface SalesSettings {
  /** Shown currencies, the default one first. */
  currencies: string[];
  default_currency: string;
  /** All currencies the shop supports. */
  supported_currencies: string[];
  /** VAT of the country of the customer. */
  oss_enabled: boolean;
  /** Rates of the other member states (reduced / zero null = the standard one). */
  vat_rates: Record<string, VatRates>;
  /** Pieces of one item in an order, null = no limit. */
  max_per_item: number | null;
  /** Address the shop is told about a new order at, null = it is not told. */
  new_order_email: string | null;
  /** Address the shop is told about goods that are running out at, null = it is not told. */
  low_stock_email: string | null;
  /** False = the seller is no VAT payer, OSS is not offered. */
  vat_payer?: boolean;
  sales_abroad: { limit: number; years: { year: number; amounts: Record<string, number> }[] };
}

/** Rates of a country for goods that have 21 / 12 / 0 % in Czechia. */
export interface VatRates {
  standard: number | null;
  reduced: number | null;
  zero: number | null;
}

/** Endpoint of the settings. */
export const SALES_SETTINGS_URL = 'shop/settings/sales';

/**
 * @description Page `/admin/shop/sales-settings`.
 * @usage Lazy route of the e-shop administration.
 */
@Component({
  selector: 'app-shop-sales-settings',
  standalone: true,
  imports: [FormsModule, PageHeaderComponent],
  templateUrl: './sales-settings.component.html',
  styleUrls: ['../../../../admin/shared-styles/modal.css', './sales-settings.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class SalesSettingsComponent implements OnInit {
  private readonly dataHandler = inject(DataHandler);
  private readonly alerts = inject(AlertDialogService);
  private readonly permissions = inject(PermissionService);
  private readonly currencies = inject(ShopCurrenciesService);
  readonly i18n = inject(AdminLocalizationService);

  /** Edited settings (null while loading). */
  readonly settings = signal<SalesSettings | null>(null);
  readonly failed = signal(false);
  readonly saving = signal(false);
  /** Columns of the rates with the Czech rate of the goods. */
  readonly columns: { key: keyof VatRates; home: number }[] = [{ key: 'standard', home: 21 }, { key: 'reduced', home: 12 }, { key: 'zero', home: 0 }];

  /** @description Loads the settings. */
  ngOnInit(): void {
    this.dataHandler.get<SalesSettings>(SALES_SETTINGS_URL).subscribe({
      next: settings => this.settings.set(settings),
      error: () => this.failed.set(true)
    });
  }

  /** @description Text of the page. */
  t(key: string): string {
    return this.i18n.getValue(`shop-sales-settings.${key}`);
  }

  /** @description The user may save the settings. */
  get canUpdate(): boolean {
    return this.permissions.hasPermission('shop-sales-settings-update');
  }

  /** @description Name of a currency in the language of the administration ("česká koruna"). */
  nameOf(code: string): string {
    return new Intl.DisplayNames([this.i18n.getDateLocale()], { type: 'currency' }).of(code) ?? code;
  }

  /** @description Shown currencies in the order of the list. */
  shown(settings: SalesSettings): string[] {
    return settings.supported_currencies.filter(code => settings.currencies.includes(code));
  }

  /**
   * @description Ticks a currency on / off; the last one stays and a default that is not shown any more is
   *   replaced by the first shown one.
   * @param code Currency code.
   */
  toggle(code: string): void {
    this.settings.update(settings => {
      if (!settings) return settings;
      const currencies = settings.currencies.includes(code) ? settings.currencies.filter(c => c !== code) : [...settings.currencies, code];
      if (!currencies.length) return settings;
      return { ...settings, currencies, default_currency: currencies.includes(settings.default_currency) ? settings.default_currency : currencies[0] };
    });
  }

  /** @description Switches the VAT of the country of the customer on / off. */
  toggleOss(): void {
    this.settings.update(settings => settings && { ...settings, oss_enabled: !settings.oss_enabled });
  }

  /** @description The other member states sorted by their name. */
  countries(settings: SalesSettings): { code: string; name: string }[] {
    return countryOptions(Object.keys(settings.vat_rates), this.i18n.getCurrentLanguage());
  }

  /** @description Sales to the other EU countries in a year ("1 240 € · 5 000 Kč"), without any "0 €". */
  salesOf(amounts: Record<string, number>): string {
    const money = (currency: string, amount: number) => new Intl.NumberFormat(this.i18n.getDateLocale(), { style: 'currency', currency, maximumFractionDigits: 0 }).format(amount);
    return Object.entries(amounts).map(([currency, amount]) => money(currency, amount)).join(' · ') || money('EUR', 0);
  }

  /** @description The sales in EUR alone are over the limit in some of the years. */
  overLimit(settings: SalesSettings): boolean {
    return settings.sales_abroad.years.some(year => (year.amounts['EUR'] ?? 0) > settings.sales_abroad.limit);
  }

  /** @description Currency new visitors see first. */
  setDefault(code: string): void {
    this.settings.update(settings => settings && { ...settings, default_currency: code });
  }

  /** @description Saves the settings; the forms with prices offer the new currencies at once. */
  save(): void {
    const settings = this.settings();
    if (!settings || this.saving()) return;
    this.saving.set(true);
    this.dataHandler.put<SalesSettings>(SALES_SETTINGS_URL, {
      currencies: settings.currencies, default_currency: settings.default_currency, oss_enabled: settings.oss_enabled, vat_rates: settings.vat_rates, max_per_item: settings.max_per_item || null,
      new_order_email: settings.new_order_email?.trim() || null, low_stock_email: settings.low_stock_email?.trim() || null
    })
      .pipe(finalize(() => this.saving.set(false)))
      .subscribe({
        next: saved => {
          this.settings.set(saved);
          this.currencies.reload();
          this.alerts.open(this.i18n.getValue('shared.success'), this.t('saved_message'), 'success');
        }
      });
  }
}
