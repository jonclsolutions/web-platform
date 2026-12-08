/**
 * @file module-dashboard.component.spec.ts
 * @path src/app/admin/components/dashboard/module-dashboard.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ModuleDashboardComponent (the dashboard of every module): the parts
 *   for the given module and log, the state of an application in the header, the projected own
 *   parts of a module, "Aktualizovat" (also the state of the application) and the minute timer
 *   loading every part again (not in a hidden tab), `reloaded` for the own parts, the time of
 *   the last update.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles), AppStatusService (spied on).
 */

import { Component } from '@angular/core';
import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync, tick } from '@angular/core/testing';
import { of } from 'rxjs';

import { ModuleDashboardComponent } from './module-dashboard.component';
import { DashboardActivityComponent } from './dashboard-activity.component';
import { DashboardTrendsComponent } from './dashboard-trends.component';
import { APP_ACTIVITY_FILTERS } from './dashboard.models';
import { AppStatusService } from '../app-status/app-status.service';
import { AuditLogPageConfig } from '../audit-log-page/audit-log-page.config';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

/** @description Log of a test application. */
const TEST_LOG: AuditLogPageConfig = { endpoint: 'shop/logs', section: 'shop-logs', reportPermission: 'shop-view-logs', eventTypes: ['create'], modules: ['ShopOrder'] };

/** @description A module dashboard of an application with its own parts. */
@Component({
  standalone: true,
  imports: [ModuleDashboardComponent],
  template: `
    <app-module-dashboard module="shop" section="shop-dashboard" appId="shop" [log]="log" logsRoute="/admin/shop/logs"
                          logsPermission="shop-view-logs" [activityFilters]="filters" (reloaded)="reloads.push($event)">
      <section dashboardTop class="own-top">top</section>
      <section dashboardBottom class="own-bottom">bottom</section>
    </app-module-dashboard>`,
})
class HostComponent {
  log = TEST_LOG;
  filters = APP_ACTIVITY_FILTERS;
  reloads: number[] = [];
}

describe('ModuleDashboardComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<HostComponent>;
  let dashboard: ModuleDashboardComponent;
  let statusLoad: jasmine.Spy;

  /** @description Creates the dashboard of an application with the granted permissions. */
  async function create(granted: string[] | 'all' = 'all'): Promise<void> {
    ctx = createAdminTestContext({ granted });
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.callFake((url: string) =>
      of(url.startsWith('core/dashboard/trends') ? { metrics: [], labels: [] } : url.startsWith('core/dashboard/attention') ? { items: [] } : []));
    await TestBed.configureTestingModule({ imports: [HostComponent], providers: ctx.providers }).compileComponents();
    statusLoad = spyOn(TestBed.inject(AppStatusService), 'load').and.callThrough();
    fixture = TestBed.createComponent(HostComponent);
    dashboard = fixture.debugElement.query(el => el.componentInstance instanceof ModuleDashboardComponent).componentInstance;
  }

  /** @description Requested URLs of the quiet GET. */
  function urls(): string[] {
    return (ctx.dataHandler.getInBackground as jasmine.Spy).calls.allArgs().map(args => args[0]);
  }

  /**
   * @description The parts of the application: its metrics and attention (a button at the right
   *   end of the title row of the metrics), the state of the application beside the title (the
   *   compact control - the state is the maintenance switch; the header compact on a phone), the
   *   own parts of the module between them in order, the activity of its log with the filters of
   *   an application log.
   * @input All permissions; first render.
   * @output requests attention?module=shop and trends?module=shop; app-status-control compact in
   *   the title row; a compact header; the order header, top, trends (with the attention in its
   *   title row), bottom, activity; activity filters all / changes / errors.
   */
  it('shows the parts of the module with its own parts', async () => {
    await create('all');
    fixture.detectChanges();
    expect(urls()).toContain('core/dashboard/attention?module=shop');
    expect(urls()).toContain('core/dashboard/trends?module=shop&range=3m');
    // the state beside the title is the maintenance switch itself (compact control)
    const status = fixture.debugElement.query(el => el.name === 'app-status-control');
    expect(status.componentInstance.compact).toBeTrue();
    expect(status.nativeElement.closest('.ph-title-row')).not.toBeNull();
    expect(fixture.nativeElement.querySelector('app-page-header header.ph--compact')).not.toBeNull();
    const order = Array.from((fixture.nativeElement.querySelector('.mdash') as HTMLElement).children).map(el => el.tagName.toLowerCase() + (el.className ? '.' + el.className.split(' ')[0] : ''));
    expect(order).toEqual(['app-page-header', 'section.own-top', 'app-dashboard-trends', 'section.own-bottom', 'app-dashboard-activity']);
    // what needs attention is a button at the right end of the title row of the metrics
    expect(fixture.nativeElement.querySelector('app-dashboard-trends .dtr-toolbar .dtr-aside > app-dashboard-attention')).not.toBeNull();
    const activity = fixture.debugElement.query(el => el.componentInstance instanceof DashboardActivityComponent).componentInstance as DashboardActivityComponent;
    expect([activity.log.endpoint, activity.logsRoute, activity.filters]).toEqual(['shop/logs', '/admin/shop/logs', APP_ACTIVITY_FILTERS]);
    expect(fixture.debugElement.query(el => el.componentInstance instanceof DashboardTrendsComponent).componentInstance.log).toBe(TEST_LOG);
  });

  /**
   * @description Without the permission of the log there is no activity part.
   * @input Granted view-eshop + shop-view-dashboard.
   * @output No app-dashboard-activity; no shop/logs request.
   */
  it('hides the activity without the permission of the log', async () => {
    await create(['view-eshop', 'shop-view-dashboard']);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('app-dashboard-activity')).toBeNull();
    expect(urls().some(url => url.startsWith('shop/logs'))).toBeFalse();
  });

  /**
   * @description "Aktualizovat" loads every part and the state of the application again and tells
   *   the module; the answer of the metrics sets the time of the update.
   * @input refresh(); a second refresh() while running; change detection (the parts answer).
   * @output reloadKey 1 (the second press ignored), reloaded [1], AppStatusService.load(true) as a
   *   background request (core/apps/status, no DataHandler.get),
   *   isRefreshing true → false, lastUpdatedAt set and shown; the parts asked again.
   */
  it('refreshes every part', async () => {
    await create('all');
    fixture.detectChanges();
    const before = urls().length;

    dashboard.refresh();
    dashboard.refresh();
    expect(dashboard.reloadKey).toBe(1);
    expect(fixture.componentInstance.reloads).toEqual([1]);
    expect(statusLoad).toHaveBeenCalledWith(true);
    // the state of the application loads in the background too - no loading overlay, no dialog
    expect(urls()).toContain('core/apps/status');
    expect((ctx.dataHandler as any).get).not.toHaveBeenCalled();
    expect(dashboard.isRefreshing).toBeTrue();

    fixture.detectChanges();
    expect(urls().length).toBeGreaterThan(before);
    expect(dashboard.isRefreshing).toBeFalse();
    expect(dashboard.lastUpdatedAt).toEqual(jasmine.any(Date));
    expect(fixture.nativeElement.querySelector('.cd-last-updated')).not.toBeNull();
  });

  /**
   * @description A failed load of the metrics releases the refresh button too, without a new
   *   time of the update.
   * @input refresh(); onTrendsLoaded(false).
   * @output isRefreshing false; lastUpdatedAt null.
   */
  it('releases the refresh button when the metrics fail', async () => {
    await create('all');
    dashboard.refresh();
    dashboard.onTrendsLoaded(false);
    expect(dashboard.isRefreshing).toBeFalse();
    expect(dashboard.lastUpdatedAt).toBeNull();
  });

  /**
   * @description Every minute the parts are loaded again (and the module told) - not while the
   *   tab is hidden.
   * @input ngOnInit; 60 s visible; 60 s hidden.
   * @output reloadKey 1 and reloaded [1], then still 1.
   */
  it('reloads every minute while the tab is visible', fakeAsync(() => {
    create('all');
    tick();
    dashboard.ngOnInit();
    tick(ModuleDashboardComponent.POLL_MS);
    expect(dashboard.reloadKey).toBe(1);
    expect(fixture.componentInstance.reloads).toEqual([1]);

    const hidden = spyOnProperty(document, 'hidden', 'get').and.returnValue(true);
    tick(ModuleDashboardComponent.POLL_MS);
    expect(dashboard.reloadKey).toBe(1);
    hidden.and.callThrough();
    discardPeriodicTasks();
  }));
});
