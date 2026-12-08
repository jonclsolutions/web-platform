/**
 * @file dashboard-attention.component.spec.ts
 * @path src/app/admin/components/dashboard/dashboard-attention.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of DashboardAttentionComponent: the request of the module, the button
 *   (number of items, colour of the most serious one) opening the popup with the items sorted by
 *   severity as links with their list preset (a click closes it), the calm pill with nothing to
 *   do, a failure keeping the shown items and a new `reload` loading again.
 * @dependencies src/testing/admin-test-helpers.ts (admin doubles).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Subject, of, throwError } from 'rxjs';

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

  /** @description Opens the popup by its button (the items are only there). */
  function openPopup(): void {
    (fixture.nativeElement.querySelector('button.dat-button') as HTMLButtonElement).click();
    fixture.detectChanges();
  }

  /**
   * @description The items of the module are asked for; the dashboard shows only a button with
   *   their number in the colour of the most serious one; it opens the popup with the items as
   *   links, the most serious first, with the count, the label of the section and the list preset
   *   in the query; a click on an item (its page opens) and the close of the popup close it.
   * @input API answers info, danger, warning items; click the button; click the first item;
   *   open again and dismiss.
   * @output request core/dashboard/attention?module=core; button .dat-button--danger with badge 3,
   *   aria-label "dashboard.attention_title: 3", no link before opening; in the popup order danger,
   *   warning, info; first link /admin/core/security-events?preset=new with count 3, label
   *   core-dashboard.attention_security_events_new, class dat-item--danger; closed after the click
   *   and after dismiss.
   */
  it('opens the items sorted by severity from its button', () => {
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(of({ items }));
    fixture.detectChanges();

    expect(ctx.dataHandler.getInBackground).toHaveBeenCalledWith('core/dashboard/attention?module=core');
    const button = fixture.nativeElement.querySelector('button.dat-button') as HTMLButtonElement;
    expect(button.classList).toContain('dat-button--danger');
    expect(button.querySelector('.dat-badge')!.textContent!.trim()).toBe('3');
    expect(button.getAttribute('aria-label')).toBe('dashboard.attention_title: 3');
    expect(fixture.nativeElement.querySelector('a.dat-item')).toBeNull();

    openPopup();
    expect(component.items!.map(i => i.key)).toEqual(['security_events_new', 'activations_expiring', 'apps_maintenance']);
    const first = fixture.nativeElement.querySelector('a.dat-item') as HTMLAnchorElement;
    expect(first.getAttribute('href')).toBe('/admin/core/security-events?preset=new');
    expect(first.classList).toContain('dat-item--danger');
    expect(first.querySelector('.dat-count')!.textContent!.trim()).toBe('3');
    expect(first.querySelector('.dat-label')!.textContent!.trim()).toBe('core-dashboard.attention_security_events_new');

    first.click();
    fixture.detectChanges();
    expect(component.open).toBeFalse();
    expect(fixture.nativeElement.querySelector('app-admin-modal')).toBeNull();

    openPopup();
    expect(fixture.nativeElement.querySelector('app-admin-modal')).not.toBeNull();
    component.closePopup();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('app-admin-modal')).toBeNull();
  });

  /**
   * @description Nothing to do = a calm pill instead of the button; before the first answer a
   *   skeleton of the button.
   * @input No answer yet; then API answers no items.
   * @output .dat-skeleton, no button; then .dat-clear with dashboard.attention_all_clear_short, no
   *   button; topSeverity 'none'.
   */
  it('shows a calm pill when nothing needs attention', () => {
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(new Subject());
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.dat-skeleton')).not.toBeNull();
    expect(fixture.nativeElement.querySelector('button.dat-button')).toBeNull();

    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(of({ items: [] }));
    component.load();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.dat-clear').textContent.trim()).toBe('dashboard.attention_all_clear_short');
    expect(fixture.nativeElement.querySelector('button.dat-button')).toBeNull();
    expect(component.topSeverity).toBe('none');
  });

  /**
   * @description A failed reload keeps the shown items (in the popup with the note that they may
   *   be older); a new `reload` asks again; nothing left to do then shows the calm line there.
   * @input First answer with items, then reload = 1 failing, open; then items [] and failed in an
   *   open popup.
   * @output Two requests; items unchanged; failed true; the note data_stale; then the line
   *   dashboard.attention_all_clear in the popup.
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
    openPopup();
    expect(fixture.nativeElement.querySelector('.dat-note').textContent.trim()).toBe('dashboard.data_stale');

    component.items = [];
    component.openPopup();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('app-admin-modal .dat-clear').textContent.trim()).toBe('dashboard.attention_all_clear');
  });

  /**
   * @description A state without a count (the checks do not run) shows only its label; a first
   *   load that fails says so; another label section loads nothing.
   * @input Item system_status_stale countable false; a new component failing; section changed.
   * @output Button .dat-button--warning; no .dat-count, the label; no new request; the failed
   *   one: the button with "!" (aria-label without a number), the popup with the note
   *   attention_error.
   */
  it('shows a state without a count and a failed first load', () => {
    (ctx.dataHandler.getInBackground as jasmine.Spy).and.returnValue(of({ items: [{ key: 'system_status_stale', count: 1, link: '/admin/core/system-status', severity: 'warning', countable: false }] }));
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('button.dat-button').classList).toContain('dat-button--warning');
    openPopup();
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
    const failedButton = second.nativeElement.querySelector('button.dat-button') as HTMLButtonElement;
    expect(failedButton.querySelector('.dat-badge')!.textContent!.trim()).toBe('!');
    expect(failedButton.getAttribute('aria-label')).toBe('dashboard.attention_title');
    failedButton.click();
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
    openPopup();
    expect(fixture.nativeElement.querySelector('.dat-label').textContent.trim()).toBe('dashboard.attention_errors_recent');
  });
});
