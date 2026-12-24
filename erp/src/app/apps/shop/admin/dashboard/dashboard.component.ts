/**
 * @file dashboard.component.ts
 * @path src/app/apps/shop/admin/dashboard/dashboard.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Dashboard of the e-shop (/admin/shop/dashboard, permission `shop-view-dashboard`) -
 *   the shared module dashboard (ModuleDashboardComponent) for the module shop, with money:
 *   in the header the state of the storefront with its maintenance switch; what needs attention
 *   (orders to process, low stock, texts missing in a language, errors of the shop log); the
 *   nodes of the sales (revenue, orders, average order, lost orders - amounts in the default currency of the shop, revenue in the others apart), the
 *   customers and the shop log with the chart for 1 / 3 / 6 months; under them the latest orders
 *   (number, buyer, state, payment, amount - with `shop-orders-view`; a row opens the order); the
 *   latest actions of the shop log (only with its permission). The latest orders come without any
 *   contact of the buyer but the name (GDPR - data minimisation).
 * @note The sales are summed by the API (ShopDashboardSource - the paid orders that were not
 *   cancelled or returned count as revenue); the dashboard never loads all orders.
 * @dependencies ModuleDashboardComponent, DashboardListComponent, SHOP_AUDIT_LOG,
 *   APP_ACTIVITY_FILTERS, formatMetricValue, DataHandler (getInBackground), PermissionService,
 *   AdminLocalizationService.
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, OnInit, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { Subscription } from 'rxjs';

import { DataHandler } from '../../../../core/services/data-handler.service';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { ModuleDashboardComponent } from '../../../../admin/components/dashboard/module-dashboard.component';
import { DashboardListComponent, DashboardListRow } from '../../../../admin/components/dashboard/dashboard-list.component';
import { APP_ACTIVITY_FILTERS, formatMetricValue } from '../../../../admin/components/dashboard/dashboard.models';
import { SHOP_AUDIT_LOG } from '../shop-logs/shop-logs.config';

/** @description Currency of an order without one (orders from before the currencies). */
export const SHOP_CURRENCY = 'EUR';

/** @description Permission of the orders (the latest orders). */
const ORDERS_PERMISSION = 'shop-orders-view';

/** @description The latest orders - only the columns shown (API ShopDashboardController). */
export const RECENT_ORDERS_URL = 'shop/dashboard/recent-orders';

/** @description One of the latest orders. */
export interface RecentOrder {
  id: number;
  order_number: string;
  /** Name of the buyer as given for the order (null = none). */
  buyer: string | null;
  status: string;
  payment_status: string;
  final_amount: number | string;
  currency?: string;
  created_at: string;
}

/** @description Badge tone of a state of an order. */
const STATUS_TONES: Record<string, NonNullable<DashboardListRow['badge']>['tone']> = {
  pending: 'warn', confirmed: 'neutral', processing: 'neutral', shipped: 'neutral', delivered: 'good', canceled: 'bad', returned: 'bad',
};

@Component({
  selector: 'app-dashboard',
  standalone: true,
  imports: [ModuleDashboardComponent, DashboardListComponent],
  templateUrl: './dashboard.component.html',
  styleUrls: ['./dashboard.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DashboardComponent implements OnInit {
  /** Translation section of the dashboard. */
  readonly section = 'shop-dashboard';
  /** Log of the shop (endpoint and labels of the activity). */
  readonly log = SHOP_AUDIT_LOG;
  /** Filters of the activity of the shop log (no sign-ins there). */
  readonly activityFilters = APP_ACTIVITY_FILTERS;

  private readonly dataHandler = inject(DataHandler);
  private readonly permissionService = inject(PermissionService);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);

  /** The latest orders (null = not loaded yet). */
  orders: RecentOrder[] | null = null;
  /** Rows of the latest orders (texts of the current language; null while loading). */
  orderRows: DashboardListRow[] | null = null;
  /** The last load of the latest orders failed (shown rows stay). */
  ordersFailed = false;
  /** The request in flight (a newer one replaces it). */
  private request: Subscription | null = null;

  constructor() {
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => {
      this.buildRows();
      this.cd.markForCheck();
    });
  }

  /** @description Loads the latest orders. */
  ngOnInit(): void {
    this.loadOrders();
  }

  /** @description Text of the dashboard (its own section). */
  t(key: string): string {
    return this.i18n.getValue(`${this.section}.${key}`);
  }

  /** @description The user may see the orders (the latest orders). */
  get canSeeOrders(): boolean {
    return this.permissionService.hasPermission(ORDERS_PERMISSION);
  }

  /** @description Loads the newest orders (quietly - a failure keeps the shown rows). */
  loadOrders(): void {
    if (!this.canSeeOrders) return;
    this.request?.unsubscribe();
    this.request = this.dataHandler
      .getInBackground<RecentOrder[]>(RECENT_ORDERS_URL)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: rows => {
          this.orders = Array.isArray(rows) ? rows : [];
          this.ordersFailed = false;
          this.buildRows();
          this.cd.markForCheck();
        },
        error: () => {
          this.ordersFailed = true;
          this.cd.markForCheck();
        },
      });
  }

  /**
   * @description An amount of an order ("1 284 €").
   * @param value Amount (a decimal text of the API too).
   * @param currency Its currency.
   */
  formatAmount(value: number | string, currency = SHOP_CURRENCY): string {
    const amount = Number(value);
    return formatMetricValue(Number.isFinite(amount) ? amount : 0, { unit: 'money', currency }, this.i18n.getDateLocale());
  }

  /** @description Builds the rows of the latest orders: number, buyer, date · payment, state, amount. */
  private buildRows(): void {
    if (this.orders === null) {
      this.orderRows = null;
      return;
    }
    const date = new Intl.DateTimeFormat(this.i18n.getDateLocale(), { day: 'numeric', month: 'numeric', hour: '2-digit', minute: '2-digit' });
    this.orderRows = this.orders.map(order => ({
      id: order.id,
      title: `#${order.order_number}`,
      text: order.buyer || '—',
      meta: `${date.format(new Date(order.created_at))} · ${this.label('payment_status_', order.payment_status)}`,
      badge: { label: this.label('status_', order.status), tone: STATUS_TONES[order.status] ?? 'neutral' },
      aside: this.formatAmount(order.final_amount, order.currency),
      link: '/admin/shop/orders',
      query: { record: order.id },
    }));
  }

  /**
   * @description Translated state of an order / of its payment (the raw value when unknown).
   * @param prefix `status_` or `payment_status_`.
   * @param value The state.
   */
  private label(prefix: string, value: string): string {
    return this.i18n.findValue(`${this.section}.${prefix}${value}`) ?? value;
  }
}
