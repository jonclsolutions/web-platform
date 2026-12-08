/**
 * @file dashboard.component.spec.ts
 * @path src/app/apps/project-portal/admin/dashboard/dashboard.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ProjectPortalDashboardComponent: the shared module dashboard for the
 *   module project-portal - its metrics and attention (the shared endpoints), the state of the
 *   public portal in the header and the portal log
 *   with the filters of an application log.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { of } from 'rxjs';

import { ProjectPortalDashboardComponent } from './dashboard.component';
import { ModuleDashboardComponent } from '../../../../admin/components/dashboard/module-dashboard.component';
import { DashboardActivityComponent } from '../../../../admin/components/dashboard/dashboard-activity.component';
import { AppStatusControlComponent } from '../../../../admin/components/app-status/app-status-control.component';
import { APP_ACTIVITY_FILTERS } from '../../../../admin/components/dashboard/dashboard.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ProjectPortalDashboardComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ProjectPortalDashboardComponent>;

  beforeEach(async () => {
    ctx = createAdminTestContext();
    // the state of the application (AppStatusService - the header): no application listed
    (ctx.dataHandler as any).get.and.returnValue(of([]));
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.callFake((url: string) =>
      of(url.startsWith('core/dashboard/trends') ? { metrics: [], labels: [] } : url.startsWith('core/dashboard/attention') ? { items: [] } : []));
    await TestBed.configureTestingModule({ imports: [ProjectPortalDashboardComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(ProjectPortalDashboardComponent);
    fixture.detectChanges();
  });

  /** @description Requested URLs of the quiet GET. */
  function urls(): string[] {
    return (ctx.dataHandler.getInBackground as jasmine.Spy).calls.allArgs().map(args => args[0]);
  }

  /**
   * @description The parts of the portal through the shared endpoints; the state of the portal in
   *   the header; the portal log with all / changes / errors.
   * @input All permissions.
   * @output module project-portal, section project-portal-dashboard; attention and trends of the
   *   module; AppStatusControl of 'project-portal';
   *   activity of project-portal/logs with the filters of an application log.
   */
  it('shows the shared dashboard of the portal', () => {
    const dashboard = fixture.debugElement.query(By.directive(ModuleDashboardComponent)).componentInstance as ModuleDashboardComponent;
    expect([dashboard.module, dashboard.section, dashboard.appId, dashboard.logsRoute])
      .toEqual(['project-portal', 'project-portal-dashboard', 'project-portal', '/admin/project-portal/logs']);
    expect(urls()).toContain('core/dashboard/attention?module=project-portal');
    expect(urls()).toContain('core/dashboard/trends?module=project-portal&range=3m');
    expect((fixture.debugElement.query(By.directive(AppStatusControlComponent)).componentInstance as AppStatusControlComponent).appId).toBe('project-portal');
    const activity = fixture.debugElement.query(By.directive(DashboardActivityComponent)).componentInstance as DashboardActivityComponent;
    expect([activity.log.endpoint, activity.filters]).toEqual(['project-portal/logs', APP_ACTIVITY_FILTERS]);
  });
});
