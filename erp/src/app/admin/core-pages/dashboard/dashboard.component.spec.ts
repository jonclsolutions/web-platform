/**
 * @file dashboard.component.spec.ts
 * @path src/app/admin/core-pages/dashboard/dashboard.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of CoreDashboardComponent: the shared module dashboard for the module
 *   core with the core log and every activity filter (the activity only with the permission of
 *   the log), no quick links / distribution / breakdown any more. The behaviour of the dashboard
 *   (refresh, minute timer) is tested in module-dashboard.component.spec.ts.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of } from 'rxjs';

import { CoreDashboardComponent } from './dashboard.component';
import { DashboardActivityComponent } from '../../components/dashboard/dashboard-activity.component';
import { DashboardAttentionComponent } from '../../components/dashboard/dashboard-attention.component';
import { DashboardTrendsComponent } from '../../components/dashboard/dashboard-trends.component';
import { ACTIVITY_FILTERS } from '../../components/dashboard/dashboard.models';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('CoreDashboardComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<CoreDashboardComponent>;

  /** @description Creates the dashboard with the granted permissions. */
  async function create(granted: string[] | 'all' = 'all'): Promise<void> {
    ctx = createAdminTestContext({ granted });
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.callFake((url: string) =>
      of(url.startsWith('core/dashboard/trends') ? { metrics: [], labels: [] } : url.startsWith('core/dashboard/attention') ? { items: [] } : []));
    await TestBed.configureTestingModule({ imports: [CoreDashboardComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(CoreDashboardComponent);
  }

  /** @description Requested URLs of the quiet GET. */
  function urls(): string[] {
    return (ctx.dataHandler.getInBackground as jasmine.Spy).calls.allArgs().map(args => args[0]);
  }

  /**
   * @description The parts of the core are shown: attention and metrics of the module core, the
   *   activity of the core log with every filter; no state of an application in the header; the
   *   old quick links, distribution and breakdown are gone.
   * @input All permissions; first render.
   * @output attention, trends (module core, section core-dashboard) and activity (endpoint core/logs,
   *   route /admin/core/logs, filters all / auth / changes / errors); requests of attention, trends
   *   (3m) and the log; no app-status-control, .cd-nav-card, .cd-distribution, .cd-breakdown.
   */
  it('shows attention, metrics and the activity of the core', async () => {
    await create('all');
    fixture.detectChanges();
    const attention = fixture.debugElement.query(el => el.componentInstance instanceof DashboardAttentionComponent).componentInstance as DashboardAttentionComponent;
    const trends = fixture.debugElement.query(el => el.componentInstance instanceof DashboardTrendsComponent).componentInstance as DashboardTrendsComponent;
    const activity = fixture.debugElement.query(el => el.componentInstance instanceof DashboardActivityComponent).componentInstance as DashboardActivityComponent;
    expect([attention.module, attention.section, trends.module, trends.section]).toEqual(['core', 'core-dashboard', 'core', 'core-dashboard']);
    expect([activity.log.endpoint, activity.logsRoute]).toEqual(['core/logs', '/admin/core/logs']);
    expect(activity.filters).toEqual(ACTIVITY_FILTERS);
    expect(urls()).toContain('core/dashboard/attention?module=core');
    expect(urls()).toContain('core/dashboard/trends?module=core&range=3m');
    expect(urls().some(url => url.startsWith('core/logs?per_page=15'))).toBeTrue();
    expect(fixture.nativeElement.querySelector('app-status-control, .cd-nav-card, .cd-distribution, .cd-breakdown-card')).toBeNull();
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
});
