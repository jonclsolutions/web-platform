/**
 * @file dashboard.component.spec.ts
 * @path src/app/apps/shop/admin/dashboard/dashboard.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the dashboard of the e-shop (DashboardComponent): the shared module
 *   dashboard for the module shop (state of the storefront in the header, the shop log with the
 *   filters of an application log), the latest orders under the metrics (number, buyer, date and
 *   payment, a state badge, the amount in EUR, a link to the order), reloaded with every reload
 *   of the dashboard, hidden without the orders; the dashboard never loads all orders any more.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { of, throwError } from 'rxjs';

import { DashboardComponent, RECENT_ORDERS_COUNT, RecentOrder } from './dashboard.component';
import { ModuleDashboardComponent } from '../../../../admin/components/dashboard/module-dashboard.component';
import { DashboardActivityComponent } from '../../../../admin/components/dashboard/dashboard-activity.component';
import { DashboardListComponent } from '../../../../admin/components/dashboard/dashboard-list.component';
import { AppStatusControlComponent } from '../../../../admin/components/app-status/app-status-control.component';
import { APP_ACTIVITY_FILTERS } from '../../../../admin/components/dashboard/dashboard.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('Shop DashboardComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<DashboardComponent>;
  let component: DashboardComponent;
  const ORDERS_URL = `shop/orders?per_page=${RECENT_ORDERS_COUNT}&sort_by=created_at&sort_direction=desc`;

  /** @description Two latest orders: one with the buyer of the order, one with the account only. */
  const orders: RecentOrder[] = [
    { id: 7, order_number: '2026-0007', contact: { full_name: 'Eva Nová' }, customer: { full_name: 'Eva N.' }, status: 'pending', payment_status: 'pending', final_amount: '1284.40', created_at: '2026-12-07T09:30:00Z' },
    { id: 6, order_number: '2026-0006', contact: null, customer: { full_name: 'Jan Malý' }, status: 'delivered', payment_status: 'paid', final_amount: 99, created_at: '2026-12-06T12:00:00Z' },
  ];

  /** @description Creates the dashboard with the granted permissions and the answer of the orders. */
  async function create(granted: string[] | 'all' = 'all', answer = of(orders as unknown)): Promise<void> {
    ctx = createAdminTestContext({ granted });
    // the shop has its own labels of the states (the raw value only for an unknown one)
    ctx.i18n.findValue.and.callFake((path: string) => (path.startsWith('shop-dashboard.') ? path : null));
    // the state of the application (AppStatusService - the header): no application listed
    (ctx.dataHandler as any).get.and.returnValue(of([]));
    (ctx.dataHandler.getQuietly as jasmine.Spy).and.callFake((url: string) =>
      url === ORDERS_URL ? answer
        : of(url.startsWith('core/dashboard/trends') ? { metrics: [], labels: [] } : url.startsWith('core/dashboard/attention') ? { items: [] } : []));
    await TestBed.configureTestingModule({ imports: [DashboardComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(DashboardComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  }

  /** @description Requested URLs of the quiet GET. */
  function urls(): string[] {
    return (ctx.dataHandler.getQuietly as jasmine.Spy).calls.allArgs().map(args => args[0]);
  }

  /**
   * @description The shared dashboard of the shop; the sales come from the API summed - no
   *   request of all orders (no_pagination) any more.
   * @input All permissions.
   * @output module shop, section shop-dashboard; AppStatusControl of 'shop'; trends of the module;
   *   activity of shop/logs with the filters of an application log; no no_pagination request.
   */
  it('shows the shared dashboard of the shop', async () => {
    await create();
    const dashboard = fixture.debugElement.query(By.directive(ModuleDashboardComponent)).componentInstance as ModuleDashboardComponent;
    expect([dashboard.module, dashboard.section, dashboard.appId]).toEqual(['shop', 'shop-dashboard', 'shop']);
    expect((fixture.debugElement.query(By.directive(AppStatusControlComponent)).componentInstance as AppStatusControlComponent).appId).toBe('shop');
    expect(urls()).toContain('core/dashboard/trends?module=shop&range=3m');
    expect(urls().some(url => url.includes('no_pagination'))).toBeFalse();
    const activity = fixture.debugElement.query(By.directive(DashboardActivityComponent)).componentInstance as DashboardActivityComponent;
    expect([activity.log.endpoint, activity.filters]).toEqual(['shop/logs', APP_ACTIVITY_FILTERS]);
  });

  /**
   * @description The latest orders under the metrics: the buyer of the order first (else the
   *   account), the date with the payment, the state as a badge, the amount in EUR, a link to the
   *   order; every reload of the dashboard loads them again.
   * @input Two orders; render; reloaded of the dashboard.
   * @output the list right after app-dashboard-trends; rows "#2026-0007" Eva Nová, meta with
   *   payment_status_pending, badge status_pending (warn), aside = 1 284 € (cs-CZ, whole euros),
   *   query record 7; second row Jan Malý, badge good; another request on reload.
   */
  it('lists the latest orders', async () => {
    await create();
    const list = fixture.nativeElement.querySelector('app-dashboard-list') as HTMLElement;
    expect(list.previousElementSibling!.tagName.toLowerCase()).toBe('app-dashboard-trends');
    const [first, second] = component.orderRows!;
    expect([first.title, first.text]).toEqual(['#2026-0007', 'Eva Nová']);
    expect(first.meta).toContain('shop-dashboard.payment_status_pending');
    expect(first.badge).toEqual({ label: 'shop-dashboard.status_pending', tone: 'warn' });
    expect(first.aside).toBe(new Intl.NumberFormat('cs-CZ', { style: 'currency', currency: 'EUR', maximumFractionDigits: 0 }).format(1284.4));
    expect([first.link, first.query]).toEqual(['/admin/shop/orders', { record: 7 }]);
    expect([second.text, second.badge!.tone]).toEqual(['Jan Malý', 'good']);
    expect(list.querySelectorAll('.dls-row').length).toBe(2);

    const before = urls().filter(url => url === ORDERS_URL).length;
    fixture.debugElement.query(By.directive(ModuleDashboardComponent)).componentInstance.reload();
    expect(urls().filter(url => url === ORDERS_URL).length).toBe(before + 1);
  });

  /**
   * @description A failed load shows the error; without the orders there is no list and no
   *   request.
   * @input An error answer; then granted view-eshop + shop-view-dashboard.
   * @output ordersFailed, the error text; no app-dashboard-list and no orders request.
   */
  it('handles a failure and the permission', async () => {
    await create('all', throwError(() => new Error('x')));
    expect(component.ordersFailed).toBeTrue();
    expect(fixture.nativeElement.querySelector('.dls-empty').textContent).toContain('shop-dashboard.orders_error');

    TestBed.resetTestingModule();
    await create(['view-eshop', 'shop-view-dashboard']);
    expect(fixture.debugElement.query(By.directive(DashboardListComponent))).toBeNull();
    expect(urls()).not.toContain(ORDERS_URL);
  });
  /**
   * @description Unusual rows: an unknown state (its raw value, a neutral badge), a buyer without
   *   a name, an amount that is not a number; an answer that is not a list is no rows.
   * @input An order 'on_hold' without contact and customer, amount 'x'; then the answer null.
   * @output badge 'on_hold' neutral; text '—'; aside = 0 €; orders [] after null.
   */
  it('handles unusual orders', async () => {
    await create('all', of([{ ...orders[0], status: 'on_hold', contact: null, customer: null, final_amount: 'x' }]));
    // the shop has no label of this state
    ctx.i18n.findValue.and.returnValue(null);
    component.loadOrders();
    const [row] = component.orderRows!;
    expect(row.badge).toEqual({ label: 'on_hold', tone: 'neutral' });
    expect(row.text).toBe('—');
    expect(row.aside).toBe(new Intl.NumberFormat('cs-CZ', { style: 'currency', currency: 'EUR', maximumFractionDigits: 0 }).format(0));

    (ctx.dataHandler.getQuietly as jasmine.Spy).and.returnValue(of(null));
    component.loadOrders();
    expect(component.orders).toEqual([]);
  });
});
