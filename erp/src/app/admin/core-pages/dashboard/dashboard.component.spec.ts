/**
 * @file dashboard.component.spec.ts
 * @path src/app/admin/core-pages/dashboard/dashboard.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of CoreDashboardComponent: the three parts for the module core (the
 *   activity only with the permission of the log), no quick links / distribution / breakdown
 *   any more, "Aktualizovat" and the minute timer loading every part again (not in a hidden tab)
 *   and the time of the last update.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles).
 */

import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync, tick } from '@angular/core/testing';
import { of } from 'rxjs';

import { CoreDashboardComponent } from './dashboard.component';
import { DashboardActivityComponent } from '../../components/dashboard/dashboard-activity.component';
import { DashboardAttentionComponent } from '../../components/dashboard/dashboard-attention.component';
import { DashboardTrendsComponent } from '../../components/dashboard/dashboard-trends.component';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('CoreDashboardComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<CoreDashboardComponent>;
  let component: CoreDashboardComponent;

  /** @description Creates the dashboard with the granted permissions. */
  async function create(granted: string[] | 'all' = 'all'): Promise<void> {
    ctx = createAdminTestContext({ granted });
    (ctx.dataHandler.getQuietly as jasmine.Spy).and.callFake((url: string) =>
      of(url.startsWith('core/dashboard/trends') ? { metrics: [], labels: [] } : url.startsWith('core/dashboard/attention') ? { items: [] } : []));
    await TestBed.configureTestingModule({ imports: [CoreDashboardComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(CoreDashboardComponent);
    component = fixture.componentInstance;
  }

  /** @description Requested URLs of the quiet GET. */
  function urls(): string[] {
    return (ctx.dataHandler.getQuietly as jasmine.Spy).calls.allArgs().map(args => args[0]);
  }

  /**
   * @description The parts of the core are shown: attention and metrics of the module core, the
   *   activity of the core log; the old quick links, distribution and breakdown are gone.
   * @input All permissions; first render.
   * @output attention, trends (module core, section core-dashboard) and activity (endpoint core/logs,
   *   route /admin/core/logs); requests of attention, trends (3m) and the log; no .cd-nav-card,
   *   .cd-distribution, .cd-breakdown.
   */
  it('shows attention, metrics and the activity of the core', async () => {
    await create('all');
    fixture.detectChanges();
    const attention = fixture.debugElement.query(el => el.componentInstance instanceof DashboardAttentionComponent).componentInstance as DashboardAttentionComponent;
    const trends = fixture.debugElement.query(el => el.componentInstance instanceof DashboardTrendsComponent).componentInstance as DashboardTrendsComponent;
    const activity = fixture.debugElement.query(el => el.componentInstance instanceof DashboardActivityComponent).componentInstance as DashboardActivityComponent;
    expect([attention.module, attention.section, trends.module, trends.section]).toEqual(['core', 'core-dashboard', 'core', 'core-dashboard']);
    expect([activity.log.endpoint, activity.logsRoute]).toEqual(['core/logs', '/admin/core/logs']);
    expect(urls()).toContain('core/dashboard/attention?module=core');
    expect(urls()).toContain('core/dashboard/trends?module=core&range=3m');
    expect(urls().some(url => url.startsWith('core/logs?per_page=15'))).toBeTrue();
    expect(fixture.nativeElement.querySelector('.cd-nav-card, .cd-distribution, .cd-breakdown-card')).toBeNull();
  });

  /**
   * @description Without the permission of the log there is no activity part (and no request of
   *   the log).
   * @input Granted view-core only.
   * @output No app-dashboard-activity; no core/logs request.
   */
  it('hides the activity without the permission of the log', async () => {
    await create(['view-core']);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('app-dashboard-activity')).toBeNull();
    expect(urls().some(url => url.startsWith('core/logs'))).toBeFalse();
  });

  /**
   * @description "Aktualizovat" loads every part again and waits for the metrics; their answer sets
   *   the time of the update.
   * @input refresh(); a second refresh() while running; change detection (the parts answer).
   * @output reloadKey 1 (the second press ignored), isRefreshing true → false after the answer
   *   of the metrics, lastUpdatedAt set and shown; the parts asked again.
   */
  it('refreshes every part', async () => {
    await create('all');
    fixture.detectChanges();
    const before = urls().length;

    component.refresh();
    component.refresh();
    expect(component.reloadKey).toBe(1);
    expect(component.isRefreshing).toBeTrue();

    // the parts load again; the answer of the metrics ends the refresh
    fixture.detectChanges();
    expect(urls().length).toBeGreaterThan(before);
    expect(component.isRefreshing).toBeFalse();
    expect(component.lastUpdatedAt).toEqual(jasmine.any(Date));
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
    component.refresh();
    component.onTrendsLoaded(false);
    expect(component.isRefreshing).toBeFalse();
    expect(component.lastUpdatedAt).toBeNull();
  });

  /**
   * @description Every minute the parts are loaded again - not while the tab is hidden.
   * @input ngOnInit; 60 s visible; 60 s hidden.
   * @output reloadKey 1, then still 1.
   */
  it('reloads every minute while the tab is visible', fakeAsync(() => {
    create('all');
    tick();
    component.ngOnInit();
    tick(CoreDashboardComponent.POLL_MS);
    expect(component.reloadKey).toBe(1);

    const hidden = spyOnProperty(document, 'hidden', 'get').and.returnValue(true);
    tick(CoreDashboardComponent.POLL_MS);
    expect(component.reloadKey).toBe(1);
    hidden.and.callThrough();
    discardPeriodicTasks();
  }));
});
