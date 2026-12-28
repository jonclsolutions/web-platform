/**
 * @file tickets.component.spec.ts
 * @path src/app/apps/helpdesk/admin/tickets/tickets.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of TicketsComponent (Helpdesk → Hlášení): the views, the display values, the
 *   own e-mails, opening a report.
 * @dependencies src/testing/admin-test-helpers.ts.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Router } from '@angular/router';
import { of, throwError } from 'rxjs';

import { MY_MAIL_URL, TicketsComponent } from './tickets.component';
import { HelpdeskTicket } from '../helpdesk.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('TicketsComponent (helpdesk)', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<TicketsComponent>;
  let page: TicketsComponent;

  beforeEach(async () => {
    ctx = createAdminTestContext({ granted: 'all' });
    ctx.i18n.getValue.and.callFake((path: string) => path.replace('helpdesk-tickets.', ''));
    (ctx.dataHandler as any).getQuietly.and.returnValue(of({ email: false, delivered: false }));
    await TestBed.configureTestingModule({ imports: [TicketsComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(TicketsComponent);
    page = fixture.componentInstance;
    fixture.detectChanges();
  });

  afterEach(() => fixture.destroy());

  /**
   * @description The open reports first; a view changes only the preset, "Vymazat" keeps the view and
   *   the view is no filter of the badge.
   * @input The page; a search; resolved, all; clearFilters in resolved.
   * @output preset open; the search kept with resolved, none for all; 1 filter; the view after clearing.
   */
  it('switches the views', () => {
    expect([page.view, page.filters['preset'], page.activeFilterCount]).toEqual(['open', 'open', 0]);
    page.filters = { ...page.filters, search: 'košík' };
    page.selectView('resolved');
    expect([page.view, page.filters['search'], page.activeFilterCount]).toEqual(['resolved', 'košík', 1]);
    page.clearFilters();
    expect([page.view, page.filters['search']]).toEqual(['resolved', undefined]);
    page.selectView('all');
    expect([page.view, 'preset' in page.filters]).toEqual(['all', false]);
    expect(page.viewTabs.map(tab => tab.value)).toEqual(['open', 'resolved', 'all']);
    expect(page.linkFilterLabel).toBeNull();
  });

  /**
   * @description Names of the values; without a project a general question, without an impact nothing.
   * @input A bug of a project; a question without a project.
   * @output Their labels; the click opens the detail.
   */
  it('shows the rows', () => {
    const row = page.exportRow({ project_name: 'E-shop', status: 'new', type: 'bug', impact: 'blocked', priority: 'high' });
    expect([row.project_label, row.status_label, row.type_label, row.impact_label, row.priority_label]).toEqual(['E-shop', 'status_new', 'type_bug', 'impact_blocked', 'priority_high']);
    const general = page.exportRow({ project_name: null, status: 'new', type: 'question', impact: null, priority: 'normal' });
    expect([general.project_label, general.impact_label]).toEqual(['general', '']);
    const navigate = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
    page.openRow({ id: 7 } as HelpdeskTicket);
    expect(navigate).toHaveBeenCalledOnceWith(['/admin/helpdesk/tickets', 7]);
  });

  /**
   * @description The envelope switches the own e-mails and says what they do now; a failure keeps the state.
   * @input On and delivered; off; on but not delivered; a failure.
   * @output PUT helpdesk/my-mail; the three texts; reported, the state kept.
   */
  it('switches the own e-mails', () => {
    const put = (ctx.dataHandler as any).putQuietly;
    const flip = (answer: unknown) => {
      put.and.returnValue(answer);
      page.flipMail();
      return ctx.alert.open.calls.mostRecent()?.args[1];
    };
    expect(flip(of({ email: true, delivered: true }))).toBe('my_mail_on_text');
    expect(put).toHaveBeenCalledWith(MY_MAIL_URL, { email: true });
    expect(flip(of({ email: false, delivered: false }))).toBe('my_mail_off_text');
    expect(flip(of({ email: true, delivered: false }))).toBe('my_mail_not_delivered');
    flip(throwError(() => ({ status: 500 })));
    expect([page.myMail()!.email, page.savingMail()]).toEqual([true, false]);
    expect((ctx.dataHandler as any).reportError).toHaveBeenCalledTimes(1);
  });
});
