/**
 * @file dashboard-attention.component.spec.ts
 * @path src/app/admin/components/dashboard/dashboard-attention.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of DashboardAttentionComponent: the request of the module, the items
 *   sorted by severity as links with their list preset, the calm line with nothing to do, a
 *   failure keeping the shown items and a new `reload` loading again.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { DashboardAttentionComponent } from './dashboard-attention.component';
import { AttentionItem } from './dashboard.models';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('DashboardAttentionComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<DashboardAttentionComponent>;
  let component: DashboardAttentionComponent;

  const items: AttentionItem[] = [
    { key: 'apps_maintenance', count: 1, link: '/admin/core/apps', severity: 'info' },
    { key: 'security_events_new', count: 3, link: '/admin/core/security-events?preset=new', severity: 'danger' },
    { key: 'activations_expiring', count: 2, link: '/admin/core/administrators', severity: 'warning' },
  ];

  beforeEach(async () => {
    ctx = createAdminTestContext();
    // the section of the core has its own labels; any other falls back to the shared ones
    ctx.i18n.findValue.and.callFake((path: string) => (path.startsWith('core-dashboard.') ? path : null));
    await TestBed.configureTestingModule({ imports: [DashboardAttentionComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(DashboardAttentionComponent);
    component = fixture.componentInstance;
    fixture.componentRef.setInput('module', 'core');
    fixture.componentRef.setInput('section', 'core-dashboard');
  });

  /**
   * @description The items of the module are asked for and shown as links, the most serious
   *   first, with the count, the label of the section and the list preset in the query.
   * @input API answers info, danger, warning items.
   * @output request core/dashboard/attention?module=core; order danger, warning, info; first link
   *   /admin/core/security-events?preset=new with count 3, label core-dashboard.attention_security_events_new,
   *   class dat-item--danger.
   */
  it('shows the items sorted by severity as links', () => {
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(of({ items }));
    fixture.detectChanges();

    expect(ctx.dataHandler.getInBackground).toHaveBeenCalledWith('core/dashboard/attention?module=core');
    expect(component.items!.map(i => i.key)).toEqual(['security_events_new', 'activations_expiring', 'apps_maintenance']);
    const first = fixture.nativeElement.querySelector('a.dat-item') as HTMLAnchorElement;
    expect(first.getAttribute('href')).toBe('/admin/core/security-events?preset=new');
    expect(first.classList).toContain('dat-item--danger');
    expect(first.querySelector('.dat-count')!.textContent!.trim()).toBe('3');
    expect(first.querySelector('.dat-label')!.textContent!.trim()).toBe('core-dashboard.attention_security_events_new');
  });

  /**
   * @description Nothing to do = one calm line instead of the list.
   * @input API answers no items.
   * @output p.dat-clear with dashboard.attention_all_clear; no link.
   */
  it('shows a calm line when nothing needs attention', () => {
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(of({ items: [] }));
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('.dat-clear').textContent.trim()).toBe('dashboard.attention_all_clear');
    expect(fixture.nativeElement.querySelector('a.dat-item')).toBeNull();
  });

  /**
   * @description A failed reload keeps the shown items; a new `reload` asks again.
   * @input First answer with items, then reload = 1 failing.
   * @output Two requests; items unchanged; failed true; the note data_stale.
   */
  it('keeps the items when a reload fails', () => {
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(of({ items }));
    fixture.detectChanges();
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(throwError(() => new Error('offline')));
    fixture.componentRef.setInput('reload', 1);
    fixture.detectChanges();

    expect(ctx.dataHandler.getInBackground).toHaveBeenCalledTimes(2);
    expect(component.items!.length).toBe(3);
    expect(component.failed).toBeTrue();
    expect(fixture.nativeElement.querySelector('.dat-note').textContent.trim()).toBe('dashboard.data_stale');
  });

  /**
   * @description A state without a count (the checks do not run) shows only its label; a first
   *   load that fails says so; another label section loads nothing.
   * @input Item system_status_stale countable false; a new component failing; section changed.
   * @output No .dat-count, the label; .dat-note attention_error; no new request.
   */
  it('shows a state without a count and a failed first load', () => {
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(of({ items: [{ key: 'system_status_stale', count: 1, link: '/admin/core/system-status', severity: 'warning', countable: false }] }));
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.dat-count')).toBeNull();
    expect(fixture.nativeElement.querySelector('.dat-label').textContent.trim()).toBe('core-dashboard.attention_system_status_stale');
    fixture.componentRef.setInput('section', 'other-dashboard');
    fixture.detectChanges();
    expect(ctx.dataHandler.getInBackground).toHaveBeenCalledTimes(1);

    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(throwError(() => new Error('offline')));
    const second = TestBed.createComponent(DashboardAttentionComponent);
    second.componentRef.setInput('module', 'core');
    second.componentRef.setInput('section', 'core-dashboard');
    second.detectChanges();
    expect(second.nativeElement.querySelector('.dat-note').textContent.trim()).toBe('dashboard.attention_error');
  });
  /**
   * @description A label the section of the dashboard does not have is the shared one (the
   *   errors of the log every application has).
   * @input Section shop-dashboard (no own labels); an item errors_recent.
   * @output Label dashboard.attention_errors_recent.
   */
  it('falls back to the shared label', () => {
    fixture.componentRef.setInput('section', 'shop-dashboard');
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(of({ items: [{ key: 'errors_recent', count: 2, link: '/admin/shop/logs?preset=errors', severity: 'danger' }] }));
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.dat-label').textContent.trim()).toBe('dashboard.attention_errors_recent');
  });
});
