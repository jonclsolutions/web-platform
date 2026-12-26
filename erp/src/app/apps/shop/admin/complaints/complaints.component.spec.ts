/**
 * @file complaints.component.spec.ts
 * @path src/app/apps/shop/admin/complaints/complaints.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ComplaintsComponent and complaints.models.ts: the list, the windows, the time left, the printed confirmation.
 * @dependencies admin-test-helpers
 */

import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync } from '@angular/core/testing';
import { of } from 'rxjs';
import { ComplaintsComponent } from './complaints.component';
import { complaintState, dayAfter, printedComplaint } from './complaints.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ComplaintsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ComplaintsComponent>;
  let component: ComplaintsComponent;
  const complaint = (more = {}): any => ({ id: 3, number: 'REK-1', order_id: null, order_number: null, product_id: null, product_name: 'Lamp', quantity: 2, name: 'Jan', email: null, phone: null,
    description: 'Broken', demand: 'repair', received_on: '2025-01-01', due_on: '2025-01-31', days_left: 5, status: 'open', resolution: null, statement: null, repair_days: null, resolved_at: null, note: null, created_at: '', ...more });

  const setup = async (granted: string[] | 'all' = 'all') => {
    ctx = createAdminTestContext({ granted });
    await TestBed.configureTestingModule({ imports: [ComplaintsComponent], providers: ctx.providers }).compileComponents();
    (ctx.dataHandler as any).get.and.returnValue(of(complaint()));
    fixture = TestBed.createComponent(ComplaintsComponent);
    component = fixture.componentInstance;
  };

  afterEach(() => fixture?.destroy());

  /**
   * @description A row opens the detail, its Edit the form; a saved complaint is shown again; giving the form up returns to the detail.
   * @input  render; openComplaint(); edit; form given up; a saved new one
   * @output row with the state soon; the right windows; one refresh
   */
  it('lists, opens and changes the complaints', async () => {
    await setup();
    fakeAsync(() => {
      const shown = () => { fixture.detectChanges(); return ['app-complaint-modal', 'app-complaint-form-modal'].filter(tag => fixture.nativeElement.querySelector(tag)); };
      fixture.detectChanges();
      expect(ctx.genericTable.getPaginatedData.calls.mostRecent().args[0]).toBe('shop/complaints');
      expect((component as any).mapListRow(complaint())).toEqual(jasmine.objectContaining({ state: 'soon', demand_label: 'shop-complaints.demand_repair', resolution_label: '' }));
      const refresh = spyOn(component, 'refreshData');
      component.openComplaint({ id: 3 });
      expect(shown()).toEqual(['app-complaint-modal']);
      component.closeComplaint({ changed: false, edit: true });
      expect(shown()).toEqual(['app-complaint-form-modal']);
      component.formClosed(null);
      expect(shown()).toEqual(['app-complaint-modal']);
      component.closeComplaint({ changed: false });
      expect(shown()).toEqual([]);
      component.handleToolbarAction('handleCreateFormOpened');
      expect(shown()).toEqual(['app-complaint-form-modal']);
      component.formClosed(complaint());
      expect([shown(), refresh.calls.count()]).toEqual([['app-complaint-modal'], 1]);
      discardPeriodicTasks();
    })();
  });

  /**
   * @description Without the permission nothing can be entered.
   * @input  granted only shop-orders-view; action handleCreateFormOpened
   * @output the action hidden, no window
   */
  it('enters only with the permission', async () => {
    await setup(['shop-orders-view']);
    expect(component.toolbarButtons.find(b => b.action === 'handleCreateFormOpened')?.showIf).toBeFalse();
    component.handleToolbarAction('handleCreateFormOpened');
    expect(component.creating).toBeFalse();
  });

  /**
   * @description The urgency, the days over the end of a month and the printed confirmations.
   * @input  days left null, -1, 0, 7, 8; 30 days after 31 January 2027; an open and a rejected complaint
   * @output states; '2027-03-02'; the period / the reasons in the rows, empty values left out
   */
  it('counts and prints', async () => {
    await setup();
    expect([null, -1, 0, 7, 8].map(days_left => complaintState({ days_left }))).toEqual(['resolved', 'over', 'soon', 'soon', 'open']);
    expect([dayAfter('2027-01-31', 30), dayAfter('', 30)]).toEqual(['2027-03-02', '']);
    const keys = (value: any) => printedComplaint(value, ctx.i18n as any).rows.map(row => String(row[0]).replace('shop-complaints.', ''));
    expect(keys(complaint())).toEqual(['col_goods', 'col_name', 'col_received_on', 'label_description', 'label_demand', 'col_due_on']);
    expect(keys(complaint({ status: 'resolved', resolution: 'rejected', statement: 'Cut', resolved_at: '2025-01-05T10:00:00Z' })))
      .toEqual(['col_goods', 'col_name', 'col_received_on', 'label_description', 'label_demand', 'label_resolved_at', 'label_resolution', 'label_reason']);
  });
});
