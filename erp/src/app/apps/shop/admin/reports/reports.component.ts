/**
 * @file reports.component.ts
 * @path src/app/apps/shop/admin/reports/reports.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Overviews of the goods: what sells best in a period, what lies without a buyer, and what the stock is worth with the margins. Every overview is loaded when it is opened.
 * @dependencies DataHandler (shop/reports/*), PermissionService (shop-costs-view), RowButtonBuilderComponent
 */

import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';

import { DataHandler } from '../../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { RowButton, RowButtonItems } from '../../../../admin/components/builders/row-button-builder/row-button';
import { RowButtonBuilderComponent } from '../../../../admin/components/builders/row-button-builder/row-button-builder.component';
import { monthDays } from '../shared/month-days';
import { ShopCurrenciesService } from '../shared/shop-currencies.service';

export type ReportKind = 'best' | 'idle' | 'value';

/** A row of an overview; which numbers it has depends on the kind (API GoodsReport). */
export interface ReportRow {
  name: string;
  variant: string | null;
  pieces: number;
  /** Paid by the customers after the discounts, by currency. */
  revenue?: Record<string, number>;
  last_sold?: string | null;
  value?: number | null;
  cost?: number | null;
  price?: number | null;
  margin?: number | null;
  margin_percent?: number | null;
}

/** The value of the whole stock. */
export interface StockValue { rows: ReportRow[]; pieces: number; value: number; sale_value: number; without_cost: number }

/** Rows shown at once. */
const PAGE = 50;

/**
 * @description Page `/admin/shop/reports`.
 * @usage Lazy route of the e-shop administration.
 */
@Component({
  selector: 'app-shop-reports',
  standalone: true,
  imports: [FormsModule, PageHeaderComponent, RowButtonBuilderComponent],
  templateUrl: './reports.component.html',
  styleUrls: ['../../../../admin/shared-styles/modal.css', './reports.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class ReportsComponent implements OnInit {
  readonly i18n = inject(AdminLocalizationService);
  private readonly data = inject(DataHandler);
  /** The account sees the purchase prices. */
  readonly seesCosts = inject(PermissionService).hasPermission('shop-costs-view');

  /** The prices are with VAT. */
  private readonly vatPayer = toSignal(inject(ShopCurrenciesService).vatPayer$, { initialValue: true });

  readonly kind = signal<ReportKind>('best');
  readonly rows = signal<ReportRow[] | null>(null);
  readonly total = signal<StockValue | null>(null);
  readonly failed = signal(false);
  readonly limit = signal(PAGE);
  readonly shown = computed(() => (this.rows() ?? []).slice(0, this.limit()));

  /** Days without a sale to choose from (API GoodsReport::IDLE_DAYS). */
  readonly idleDays = [30, 90, 180, 365];
  period = monthDays(0);
  days = 90;
  /** Tabs with a stable reference (same content = same array). */
  private readonly tabButtons = new RowButtonItems();
  /** Number of the last request - a slower older answer is thrown away. */
  private asked = 0;

  ngOnInit(): void {
    this.load();
  }

  /** @description Text of the page; of a seller who is no VAT payer the one without VAT when there is one (`<key>_no_vat`). */
  t(key: string): string {
    return (this.vatPayer() ? null : this.i18n.findValue(`shop-reports.${key}_no_vat`)) ?? this.i18n.getValue(`shop-reports.${key}`);
  }

  /** @description The overviews this account may see. */
  get tabs(): RowButton[] {
    return this.tabButtons.update((['best', 'idle', ...(this.seesCosts ? ['value'] : [])] as ReportKind[]).map(value => ({ value, label: this.t(`tab_${value}`) })));
  }

  /** @description Opens an overview. */
  open(kind: string): void {
    this.kind.set(kind as ReportKind);
    this.load();
  }

  /** @description Fills in a whole month. */
  choose(shift: number): void {
    this.period = monthDays(shift);
    this.load();
  }

  /** @description Whether the period makes sense. */
  get valid(): boolean {
    return !!this.period.from && !!this.period.to && this.period.from <= this.period.to;
  }

  /** @description Loads the open overview. */
  load(): void {
    const kind = this.kind();
    if (kind === 'best' && !this.valid) return;
    const query = kind === 'best' ? `?from=${this.period.from}&to=${this.period.to}` : kind === 'idle' ? `?days=${this.days}` : '';
    const asked = ++this.asked;
    this.rows.set(null);
    this.total.set(null);
    this.failed.set(false);
    this.limit.set(PAGE);
    this.data.get<ReportRow[] | StockValue>(`shop/reports/${kind}${query}`).subscribe({
      next: answer => {
        if (asked !== this.asked) return;
        if (Array.isArray(answer)) this.rows.set(answer);
        else {
          this.total.set(answer);
          this.rows.set(answer.rows);
        }
      },
      error: () => { if (asked === this.asked) this.failed.set(true); }
    });
  }

  /** @description Shows more rows. */
  more(): void {
    this.limit.update(limit => limit + PAGE);
  }

  /** @description Amount in a currency, "–" = not known. */
  money(amount: number | null | undefined, currency = 'EUR'): string {
    return amount === null || amount === undefined ? '–' : new Intl.NumberFormat(this.i18n.getDateLocale(), { style: 'currency', currency }).format(amount);
  }

  /** @description Number in the language of the administration. */
  number(value: number): string {
    return new Intl.NumberFormat(this.i18n.getDateLocale()).format(value);
  }

  /** @description Money of the customers, every currency by itself. */
  revenue(row: ReportRow): string[] {
    return Object.entries(row.revenue ?? {}).map(([currency, amount]) => this.money(amount, currency));
  }

  /** @description Margin of a piece with its share of the price. */
  margin(row: ReportRow): string {
    const share = row.margin_percent === null || row.margin_percent === undefined ? '' : ` (${this.number(row.margin_percent)} %)`;
    return this.money(row.margin) + share;
  }

  /** @description Day of the last sale. */
  day(value: string | null | undefined): string {
    return value ? new Date(value).toLocaleDateString(this.i18n.getDateLocale()) : this.t('never');
  }
}
