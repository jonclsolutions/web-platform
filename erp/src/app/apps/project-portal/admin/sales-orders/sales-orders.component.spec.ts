/**
 * @file sales-orders.component.spec.ts
 * @path src/app/apps/project-portal/admin/sales-orders/sales-orders.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of SalesOrdersComponent and sales-orders.config.ts – sales orders
 *   (realisations created from sales leads): translated configuration, form validation, GDPR /
 *   terms consent charts, toolbar by permission and view, toolbar actions, creating or opening
 *   the project of an order and saving an edited order.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (all admin doubles), Router (spy on navigate)
 */

import { ComponentFixture, TestBed, fakeAsync, discardPeriodicTasks } from '@angular/core/testing';
import { Router } from '@angular/router';
import { of } from 'rxjs';

import { SalesOrdersComponent } from './sales-orders.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';
import { AdminNotificationsService } from '../../../../core/services/admin-notifications.service';

describe('SalesOrdersComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<SalesOrdersComponent>;
  let component: SalesOrdersComponent;
  let navigate: jasmine.Spy;

  const toolbar = () => Object.fromEntries(component.toolbarButtons.map(b => [b.action, b]));
  const field = (name: string) => component.formFields.find(f => f.column_name === name) as any;

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [SalesOrdersComponent], providers: ctx.providers }).compileComponents();
    navigate = spyOn(TestBed.inject(Router), 'navigate').and.returnValue(Promise.resolve(true));
    fixture = TestBed.createComponent(SalesOrdersComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => fixture.destroy());

  /**
   * @description The page configuration is built from the 'sales-orders' translations.
   * @input  component created
   * @output caption; row buttons details / project (project-portal-projects-create) / edit / delete;
   *   6 columns (salesman label, project - PP-17) + 4 trash columns; 5 filters (preset without a
   *   project); 17 detail columns (project, internal note, proof of both consents - VP-13)
   */
  it('builds the page configuration from translations', () => {
    expect(component.tableCaption).toBe('sales-orders.table_header');
    expect(component.buttons.map(b => [b.action, b.permission])).toEqual([
      ['details', undefined], ['generate_form', 'project-portal-projects-create'],
      ['edit', 'project-portal-sales-orders-update'], ['delete', 'project-portal-sales-orders-delete']
    ]);
    expect(component.columns.map(c => c.key)).toEqual(['id', 'client_name', 'salesman_label', 'ico', 'project_label', 'created_at', 'created_by_label', 'updated_by_label']);
    expect(component.trashColumns.map(c => c.key)).toEqual(['id', 'client_name', 'salesman_name', 'deleted_at']);
    expect(component.filterColumns.map(c => c.key)).toEqual(['client_name', 'client_email', 'ico', 'salesman_name', 'created_at', 'id', 'preset', 'created_by_type', 'created_by_label', 'updated_by_type', 'updated_by_label']);
    expect(component.filterColumns[6].quick).toBeTrue();
    expect((component.filterColumns[6] as any).options).toEqual([{ value: 'without_project', label: 'sales-orders.filter_without_project' }]);
    expect(component.detailsColumns.length).toBe(17);
    expect(component.detailsColumns.filter(c => c.key.startsWith('consent_')).map(c => c.key)).toEqual(['consent_privacy_label', 'consent_terms_label']);
    expect(component.t('btn_edit')).toBe('sales-orders.btn_edit');
  });

  /**
   * @description Client name and e-mail are required; the e-mail must contain '@' and a domain;
   *   what the client ordered is read-only (PP-11), the salesman and the internal note editable.
   * @input  formFields; client_email pattern
   * @output required ['client_name', 'client_email']; 'a@b.cz' ok, 'a@b' and 'ab.cz' rejected;
   *   order_description editable false with a hint; salesman_name and internal_note (max 5000)
   *   editable; attachments as files
   */
  it('validates the order form', () => {
    expect(component.formFields.filter(f => f.required).map(f => f.column_name)).toEqual(['client_name', 'client_email']);
    expect(field('order_description').editable).toBeFalse();
    expect(field('order_description').hint).toBe('sales-orders.field_description_readonly_hint');
    expect(field('salesman_name').editable).toBeTrue();
    expect([field('internal_note').type, field('internal_note').max, field('internal_note').editable]).toEqual(['textarea', 5000, true]);
    const re = new RegExp(`^${field('client_email').pattern}$`);
    expect(re.test('a@b.cz')).toBeTrue();
    expect(re.test('a@b')).toBeFalse();
    expect(re.test('ab.cz')).toBeFalse();
    expect(field('attachments').type).toBe('files');
    expect(field('client_phone').type).toBe('tel');
  });

  /**
   * @description Salesman and both consents (GDPR, terms) can be charted; consents as '1'/'0'
   *   yes / no columns (shown as Ano / Ne).
   * @input  detailsColumns
   * @output graphColumns salesman_name, data_processing_agreement ['1','0'] boolean, tos_agreement ['1','0'] boolean
   */
  it('offers chartable columns', () => {
    expect(component.graphColumns).toEqual([
      { key: 'salesman_name', label: 'sales-orders.details_salesman', aggregation: 'count', possibleValues: undefined },
      { key: 'data_processing_agreement', label: 'sales-orders.details_gdpr_agreement', aggregation: 'count', possibleValues: ['1', '0'], boolean: true },
      { key: 'tos_agreement', label: 'sales-orders.details_tos_agreement', aggregation: 'count', possibleValues: ['1', '0'], boolean: true }
    ]);
  });

  /**
   * @description A language change rebuilds the configuration.
   * @input  getValue returns 'EN:<path>'; translations$.next({})
   * @output tableCaption 'EN:sales-orders.table_header'
   */
  it('rebuilds the configuration when translations change', () => {
    ctx.i18n.getValue.and.callFake((p: string) => `EN:${p}`);
    ctx.i18n.translations$.next({});
    expect(component.tableCaption).toBe('EN:sales-orders.table_header');
  });

  /**
   * @description Toolbar: report, e-mail template and trash need permissions; export hidden in the trash; labels follow the state.
   * @input  granted []; then all with trash view and open filters
   * @output report/template/trash hidden without permission; trash view: export hidden, 'sales-orders.toolbar_show_active', 'sales-orders.toolbar_hide_filters'
   */
  it('builds the toolbar by permission and view', () => {
    ctx.permissions.granted = new Set();
    expect(toolbar()['openGraphBuilder'].showIf).toBeFalse();
    expect(toolbar()['openEmailTemplateEditor'].showIf).toBeFalse();
    expect(toolbar()['toggleTable'].showIf).toBeFalse();
    ctx.permissions.granted = 'all';
    let t = toolbar();
    expect(t['openEmailTemplateEditor'].showIf).toBeTrue();
    expect(t['openEmailTemplateEditor'].label).toBe('sales-orders.toolbar_edit_email_template');
    expect(t['exportActiveTable'].showIf).toBeTrue();
    expect(t['toggleTable'].label).toBe('sales-orders.toolbar_show_trash');
    expect(t['toggleFilters'].label).toBe('sales-orders.toolbar_filters');
    component.showTrashTable = true;
    component.isFilterVisible = true;
    t = toolbar();
    expect(t['exportActiveTable'].showIf).toBeFalse();
    expect(t['toggleTable'].label).toBe('sales-orders.toolbar_show_active');
    expect(t['toggleTable'].isActive).toBeTrue();
    expect(t['toggleFilters'].label).toBe('sales-orders.toolbar_hide_filters');
    expect(t['toggleFilters'].isActive).toBeTrue();
  });

  /**
   * @description The e-mail item of the Actions menu carries the dot of the attention kind
   *   portal_order_email_missing (orange count / grey preparing).
   * @input kind 1; then 0 + preparing de 14.
   * @output tone 'attention'; then 'preparing'.
   */
  it('marks the e-mail item while the template lacks texts', () => {
    const notifications = TestBed.inject(AdminNotificationsService);
    notifications.kinds.set([{ kind: 'portal_order_email_missing', module: 'project-portal', link: '/admin/project-portal/sales-orders', count: 1, attention: true }]);
    expect(toolbar()['openEmailTemplateEditor'].attentionTone).toBe('attention');
    notifications.kinds.set([{ kind: 'portal_order_email_missing', module: 'project-portal', link: '/admin/project-portal/sales-orders', count: 0, attention: true, preparing: { de: 14 } }]);
    expect(toolbar()['openEmailTemplateEditor'].attentionTone).toBe('preparing');
  });

  /**
   * @description Toolbar actions call their handlers; unknown actions are ignored.
   * @input  handleToolbarAction(toggleFilters | exportActiveTable | openGraphBuilder | openEmailTemplateEditor | toggleTable | 'unknown')
   * @output each handler called once; 'unknown' does nothing
   */
  it('dispatches the toolbar actions', () => {
    const names = ['toggleFilters', 'exportActiveTable', 'openGraphBuilder', 'openEmailTemplateEditor', 'toggleTable'];
    const spies = names.map(n => spyOn(component as any, n));
    names.forEach(a => component.handleToolbarAction(a));
    spies.forEach(s => expect(s).toHaveBeenCalledTimes(1));
    expect(() => component.handleToolbarAction('unknown')).not.toThrow();
  });

  /**
   * @description Orders of project-portal/sales_orders are loaded after the auth check; refresh keeps the filters.
   * @input  ngOnInit(); filters { ico: '123' }; refreshData()
   * @output getPaginatedData('project-portal/sales_orders', …) twice; refresh with ico '123'
   */
  it('loads the orders', fakeAsync(() => {
    component.ngOnInit();
    expect(ctx.genericTable.getPaginatedData.calls.allArgs().map(a => a[0])).toEqual(['project-portal/sales_orders', 'project-portal/sales_orders']);
    component.filters = { ico: '123' };
    component.refreshData();
    expect(ctx.genericTable.getPaginatedData.calls.mostRecent().args[3]).toEqual(jasmine.objectContaining({ ico: '123' }));
    discardPeriodicTasks();
  }));

  /**
   * @description The project button opens the projects page with the order (it opens the
   *   project of the order or starts a new one).
   * @input  createProject({ id: 5 }), ({}), (null)
   * @output navigate(['/admin/project-portal/projects'], { order_id: 5 }); nothing for rows without id
   */
  it('opens or creates the project of an order', () => {
    component.createProject({ id: 5 });
    expect(navigate).toHaveBeenCalledWith(['/admin/project-portal/projects'], { queryParams: { order_id: 5 } });
    navigate.calls.reset();
    component.createProject({});
    component.createProject(null);
    expect(navigate).not.toHaveBeenCalled();
  });

  /**
   * @description Saving updates the order, shows a success message, reloads and closes the form.
   * @input  handleFormSubmitted({ id: 4, client_name: 'ACME' })
   * @output put('project-portal/sales_orders/4', …); alert ('shared.success', 'sales-orders.crud_updated_message', 'success'); form closed
   */
  it('saves an edited order', () => {
    component.showCreateForm = true;
    component.handleFormSubmitted({ id: 4, client_name: 'ACME' });
    expect((ctx.dataHandler as any).put).toHaveBeenCalledWith('project-portal/sales_orders/4', { id: 4, client_name: 'ACME' });
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'sales-orders.crud_updated_message', 'success');
    expect(ctx.genericTable.getPaginatedData).toHaveBeenCalled();
    expect(component.showCreateForm).toBeFalse();
  });

  /**
   * @description The page renders its title.
   * @input  detectChanges(); then the e-mail template editor opened
   * @output text contains 'sales-orders.table_header'; the editor loads the order template endpoint
   */
  it('renders the page', fakeAsync(() => {
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('sales-orders.table_header');
    component.openEmailTemplateEditor();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('app-email-template-editor')).not.toBeNull();
    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('project-portal/sales_orders/email-template');
    discardPeriodicTasks();
  }));

  /**
   * @description The order e-mail template editor gets the summary rows of the order e-mail
   *   with sample values (date in the admin locale); closing hides it.
   * @input  openEmailTemplateEditor(); closeEmailTemplateEditor().
   * @output modal open; rows name … date; address sample translated; closed.
   */
  it('opens and closes the e-mail template editor', () => {
    component.openEmailTemplateEditor();
    expect(component.showEmailTemplateModal).toBeTrue();
    expect(component.emailTemplateRows.map(r => r.key)).toEqual(['label_name', 'label_ico', 'label_email', 'label_phone',
      'label_address', 'label_description', 'label_attachments', 'label_date']);
    expect(component.emailTemplateRows[4].sample).toBe('sales-orders.email_tpl_preview_address');
    expect(component.emailTemplateRows[7].sample).toBe(new Date(2026, 7, 21, 15, 32).toLocaleString('cs-CZ',
      { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }));
    component.closeEmailTemplateEditor();
    expect(component.showEmailTemplateModal).toBeFalse();
  });

  /**
   * @description Display values of a row (PP-04 / PP-17): the salesman or "without a lead", the
   *   project of the order, the proof of both consents (VP-13: time + version of the privacy
   *   policy / the terms, "not recorded" for an older order); the record popup heading names the
   *   order and its client.
   * @input  rows { salesman 'Petr', project 9, consent_at + privacy v3 cz + terms v2 cz } and
   *   { salesman null, project null, no consent }; record { id 5, client 'ACME' }
   * @output labels 'Petr' / '#9' / '30. 11. 2026 14:05 · v3 (cz)' / '… · v2 (cz)' and
   *   'sales-orders.salesman_without_lead' / 'sales-orders.project_none' / 'shared.consent_not_recorded' ×2;
   *   heading 'sales-orders.record_heading' with {id} / {client} replaced; '' without a record
   */
  it('labels the salesman and the project of an order', () => {
    ctx.i18n.getValue.and.callFake((p: string) => (p === 'sales-orders.record_heading' ? 'Order #{id} {client}' : p === 'shared.consent_version' ? 'v{version} ({lang})' : p));
    const map = (row: any) => (component as any).mapListRow(row);
    const version = (document: string, v: number) => ({ id: v, document, version: v, lang: 'cz', effective_from: '2026-11-01' });
    expect(map({ id: 1, salesman_name: 'Petr', project_id: 9, consent_at: '2026-11-30 14:05:00', privacy_policy: version('privacy_policy', 3), terms: version('terms', 2) }))
      .toEqual(jasmine.objectContaining({ salesman_label: 'Petr', project_label: '#9', consent_privacy_label: '30. 11. 2026 14:05 · v3 (cz)', consent_terms_label: '30. 11. 2026 14:05 · v2 (cz)' }));
    expect(map({ id: 2, salesman_name: null, project_id: null })).toEqual(jasmine.objectContaining({
      salesman_label: 'sales-orders.salesman_without_lead', project_label: 'sales-orders.project_none',
      consent_privacy_label: 'shared.consent_not_recorded', consent_terms_label: 'shared.consent_not_recorded',
    }));
    expect(component.recordHeading({ id: 5, client_name: 'ACME' })).toBe('Order #5 ACME');
    expect(component.recordHeading(null)).toBe('');
  });
});
