/**
 * @file dashboard.component.spec.ts
 * @path src/app/apps/web/admin/dashboard/dashboard.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the dashboard of the web (DashboardComponent): the shared module
 *   dashboard for the module web - its metrics and attention, the state of the web in the header,
 *   the web log with the filters of an application log (no sign-ins); no tiles, shortcuts or
 *   breakdown of the old dashboard any more.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { of } from 'rxjs';

import { DashboardComponent } from './dashboard.component';
import { ModuleDashboardComponent } from '../../../../admin/components/dashboard/module-dashboard.component';
import { DashboardActivityComponent } from '../../../../admin/components/dashboard/dashboard-activity.component';
import { AppStatusControlComponent } from '../../../../admin/components/app-status/app-status-control.component';
import { APP_ACTIVITY_FILTERS } from '../../../../admin/components/dashboard/dashboard.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('Web DashboardComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<DashboardComponent>;

  /** @description Creates the dashboard with the granted permissions. */
  async function create(granted: string[] | 'all' = 'all'): Promise<void> {
    ctx = createAdminTestContext({ granted });
    // the state of the application (AppStatusService - the header): no application listed
    (ctx.dataHandler as any).get.and.returnValue(of([]));
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.callFake((url: string) =>
      of(url.startsWith('core/dashboard/trends') ? { metrics: [], labels: [] } : url.startsWith('core/dashboard/attention') ? { items: [] } : []));
    await TestBed.configureTestingModule({ imports: [DashboardComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(DashboardComponent);
    fixture.detectChanges();
  }

  /** @description Requested URLs of the quiet GET. */
  function urls(): string[] {
    return (ctx.dataHandler.getInBackground as jasmine.Spy).calls.allArgs().map(args => args[0]);
  }

  /**
   * @description The parts of the web: metrics and attention of the module web, the state of the
   *   web in the header, the activity of the web log with all / changes / errors; no old tiles.
   * @input All permissions.
   * @output module web, section web-dashboard, appId web; requests of attention and trends (web)
   *   and of web/logs; AppStatusControl of 'web'; activity filters of an application log; no
   *   .cd-nav-card / .cd-hero.
   */
  it('shows the shared dashboard of the web', async () => {
    await create('all');
    const dashboard = fixture.debugElement.query(By.directive(ModuleDashboardComponent)).componentInstance as ModuleDashboardComponent;
    expect([dashboard.module, dashboard.section, dashboard.appId, dashboard.logsRoute, dashboard.logsPermission])
      .toEqual(['web', 'web-dashboard', 'web', '/admin/web/logs', 'web-view-web-logs']);
    expect(urls()).toContain('core/dashboard/attention?module=web');
    expect(urls()).toContain('core/dashboard/trends?module=web&range=3m');
    expect(urls().some(url => url.startsWith('web/logs?per_page=15'))).toBeTrue();
    expect((fixture.debugElement.query(By.directive(AppStatusControlComponent)).componentInstance as AppStatusControlComponent).appId).toBe('web');
    expect((fixture.debugElement.query(By.directive(DashboardActivityComponent)).componentInstance as DashboardActivityComponent).filters).toEqual(APP_ACTIVITY_FILTERS);
    expect(fixture.nativeElement.querySelector('.cd-nav-card, .cd-hero')).toBeNull();
  });

  /**
   * @description Without the permission of the web log there is no activity.
   * @input Granted view-web + web-view-dashboard.
   * @output No app-dashboard-activity; no web/logs request.
   */
  it('hides the activity without the permission of the log', async () => {
    await create(['view-web', 'web-view-dashboard']);
    expect(fixture.nativeElement.querySelector('app-dashboard-activity')).toBeNull();
    expect(urls().some(url => url.startsWith('web/logs'))).toBeFalse();
  });
});
