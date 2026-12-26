/**
 * @file audit-log-page.component.spec.ts
 * @path src/app/admin/components/audit-log-page/audit-log-page.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of AuditLogPageComponent and audit-log-page.config.ts - the read-only
 *   audit log page shared by the core and the applications: configuration from the route, shared
 *   and page texts, toolbar by permission and filter state, toolbar actions, loading and the
 *   detail view; every log route of the admin (core + installed applications) is configured;
 *   the common types of the core, the label fallback, filters of the day, the readable detail with
 *   its links, "deleted account #id" for people and the export by pages with its real size.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (all admin doubles), adminRoutes() (route tables).
 */

import { ComponentFixture, TestBed, fakeAsync, discardPeriodicTasks } from '@angular/core/testing';
import { ActivatedRoute, Route, convertToParamMap } from '@angular/router';
import { of } from 'rxjs';

import { AuditLogPageComponent } from './audit-log-page.component';
import {
  AUDIT_LOG_COMMON_EVENT_TYPES, AUDIT_LOG_COMMON_MODULES, AUDIT_LOG_ROUTE_DATA, AuditLogPageConfig, auditLogLabel,
  auditLogLabelKey, changeLines,
} from './audit-log-page.config';
import { adminRoutes } from '../../admin-routing.module';
import { appRouteTables } from '../../../apps/apps.registry';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('AuditLogPageComponent', () => {
  const CONFIG: AuditLogPageConfig = {
    endpoint: 'demo/logs',
    section: 'demo-logs',
    reportPermission: 'demo-view-logs',
    eventTypes: ['create', 'PasswordChanged'],
    modules: ['DemoThing', 'Translation:demo'],
  };
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<AuditLogPageComponent>;
  let component: AuditLogPageComponent;

  const toolbar = () => Object.fromEntries(component.toolbarButtons.map(b => [b.action, b]));

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({
      imports: [AuditLogPageComponent],
      providers: [...ctx.providers, { provide: ActivatedRoute, useValue: { snapshot: { data: { [AUDIT_LOG_ROUTE_DATA]: CONFIG } } } }],
    }).compileComponents();
    fixture = TestBed.createComponent(AuditLogPageComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => fixture.destroy());

  /**
   * @description The route configures the page; the newest rows come first; the column labels
   *   are shared (`audit-log`), the caption is the page's.
   * @input  route data { auditLog: CONFIG }
   * @output apiEndpoint 'demo/logs'; sort created_at desc; caption 'demo-logs.table_header', no
   *   subtitle (then the subtitle of the section after a change of the texts);
   *   column header 'audit-log.col_time'; details button only; 7 columns; filter builder fields
   *   (event first, the day as one date field, the ID a number); 10 readable details; labels of type and module (2 definitions)
   */
  it('is configured by its route', () => {
    expect(component.apiEndpoint).toBe('demo/logs');
    expect(component.filters).toEqual({ sort_by: 'created_at', sort_direction: 'desc' });
    expect(component.tableCaption).toBe('demo-logs.table_header');
    // without its own subtitle no line under the heading (the stub answers the key = missing)
    expect(component.pageSubtitle).toBe('');
    ctx.i18n.findValue.and.callFake((path: string) => (path === 'demo-logs.subtitle' ? 'Kdo co změnil' : null));
    (ctx.i18n.translations$ as any).next({});
    expect(component.pageSubtitle).toBe('Kdo co změnil');
    ctx.i18n.findValue.and.returnValue(null);
    expect(component.tableColumns.map(c => c.key)).toEqual(['id', 'created_at', 'user_plain', 'event_type', 'module', 'description', 'origin']);
    expect(component.tableColumns[1].header).toBe('audit-log.col_time');
    expect(component.buttons.map(b => [b.action, b.header_name])).toEqual([['details', 'audit-log.btn_details']]);
    expect(component.filterColumns.map(c => c.key)).toEqual(['event_type', 'module', 'user_plain', 'origin', 'description', 'created_at', 'id', 'request_id']);
    expect(component.filterColumns.find(c => c.key === 'created_at')).toEqual(jasmine.objectContaining({ type: 'date', canSort: true }));
    expect(component.filterColumns.find(c => c.key === 'id')).toEqual(jasmine.objectContaining({ type: 'number' }));
    expect(component.detailsColumns.map(c => c.key)).toEqual(['id', 'created_at', 'event_type', 'module', 'description', 'author_label', 'origin', 'affected_label', 'changes_text', 'context_text', 'request_id']);
    expect(component.inputDefinitions.map(d => d.column_name)).toEqual(['event_type', 'module']);
  });

  /**
   * @description `?preset=errors` (the link of the page Applications) filters the log to the
   *   errors and labels the link filter bar from the shared section; an unknown preset is ignored.
   * @input recordRoute query preset=errors; then preset=nonsense.
   * @output filters.preset 'errors'; linkFilterLabel 'audit-log.preset_errors'; unknown: no
   *   preset, label null.
   */
  it('applies the errors preset of a link', () => {
    (component as any).recordRoute = { snapshot: { queryParamMap: convertToParamMap({ preset: 'errors' }) } };
    (component as any).applyLinkPreset();
    expect(component.filters['preset']).toBe('errors');
    expect(component.linkFilterLabel).toBe('audit-log.preset_errors');

    component.filters = { sort_by: 'created_at', sort_direction: 'desc' };
    (component as any).recordRoute = { snapshot: { queryParamMap: convertToParamMap({ preset: 'nonsense' }) } };
    (component as any).applyLinkPreset();
    expect(component.filters['preset']).toBeUndefined();
    expect(component.linkFilterLabel).toBeNull();
  });

  /**
   * @description `?request=<id>` (the link of an entry of the history of a record, issue #82):
   *   the rows of that action as a condition of the filter builder, the panel open; anything that
   *   is not the id of a request is ignored; the field is offered in the filter and the detail.
   * @input route query request=<uuid>; then request=nonsense.
   * @output conditions [{request_id eq uuid}], filters visible, the parameter dropped from the
   *   address, the bar preset_request; "Zobrazit vše" drops only that condition (a preset bar its
   *   own); nonsense: no conditions, still dropped; a request_id filter field and detail column.
   */
  it('shows the rows of one request of a link', () => {
    const id = '0f0e0d0c-0b0a-4908-8706-050403020100';
    const navigate = spyOn((component as any).router, 'navigate').and.resolveTo(true);
    (component as any).route = { snapshot: { queryParamMap: convertToParamMap({ request: id }) } };
    (component as any).applyLinkPreset();
    expect(JSON.parse(component.filters['conditions'] as string)).toEqual([{ f: 'request_id', o: 'eq', v: id }]);
    expect(component.isFilterVisible).toBeTrue();
    // the parameter leaves the address, the bar of the link names it (audit #8)
    expect(navigate).toHaveBeenCalledWith([], jasmine.objectContaining({ queryParams: { request: null }, replaceUrl: true }));
    expect(component.linkFilterLabel).toBe('audit-log.preset_request');
    // "Zobrazit vše" drops only the condition of the action
    const refresh = spyOn(component, 'refreshData');
    component.filters = { ...component.filters, conditions: JSON.stringify([{ f: 'request_id', o: 'eq', v: id }, { f: 'module', o: 'eq', v: 'User' }]) };
    component.clearLinkPreset();
    expect(JSON.parse(component.filters['conditions'] as string)).toEqual([{ f: 'module', o: 'eq', v: 'User' }]);
    expect(refresh).toHaveBeenCalled();
    component.filters = { ...component.filters, conditions: JSON.stringify([{ f: 'request_id', o: 'eq', v: id }]) };
    component.clearLinkPreset();
    expect(component.filters['conditions']).toBeUndefined();
    expect(component.linkFilterLabel).toBeNull();
    // without a request a preset bar keeps its own clearing
    component.filters = { preset: 'errors' };
    const base = spyOn(Object.getPrototypeOf(Object.getPrototypeOf(component)), 'clearLinkPreset');
    component.clearLinkPreset();
    expect(base).toHaveBeenCalled();
    navigate.calls.reset();

    component.filters = { sort_by: 'created_at', sort_direction: 'desc' };
    (component as any).route = { snapshot: { queryParamMap: convertToParamMap({ request: 'nonsense' }) } };
    (component as any).applyLinkPreset();
    expect(component.filters['conditions']).toBeUndefined();
    expect(navigate).toHaveBeenCalled();
    expect(component.filterColumns.some(f => f.key === 'request_id')).toBeTrue();
    expect(component.detailsColumns.some(c => c.key === 'request_id')).toBeTrue();
  });

  /**
   * @description Event types and modules are labelled from the page section (snake case keys)
   *   and can be charted.
   * @input  filter options; graphColumns
   * @output 'demo-logs.event_create' / 'demo-logs.event_password_changed' first, then the
   *   common types of the core; modules likewise; chart columns event_type and module with all
   *   the values
   */
  it('labels event types and modules from the page section', () => {
    const options = (key: string) => component.filterColumns.find(c => c.key === key)!.options!.map(o => (o as { label: string }).label);
    expect(options('event_type').slice(0, 2)).toEqual(['demo-logs.event_create', 'demo-logs.event_password_changed']);
    expect(options('event_type').length).toBe(2 + AUDIT_LOG_COMMON_EVENT_TYPES.length);
    expect(options('module').slice(0, 2)).toEqual(['demo-logs.module_demo_thing', 'demo-logs.module_translation_demo']);
    expect(component.graphColumns.map(g => [g.key, g.aggregation, g.possibleValues])).toEqual([
      ['event_type', 'count', [...CONFIG.eventTypes, ...AUDIT_LOG_COMMON_EVENT_TYPES]],
      ['module', 'count', [...CONFIG.modules, ...AUDIT_LOG_COMMON_MODULES]],
    ]);
    expect(auditLogLabelKey('module_', 'ShopOrder (Checkout)')).toBe('module_shop_order_checkout');
  });

  /**
   * @description Toolbar: filters, reports (only with the report permission), export; the filter
   *   button follows the state of the panel.
   * @input  without / with 'demo-view-logs'; filter panel open
   * @output report hidden / shown; filter label 'audit-log.toolbar_hide_filters', active
   */
  it('builds the toolbar by permission and filter state', () => {
    ctx.permissions.granted = new Set();
    expect(component.toolbarButtons.map(b => b.action)).toEqual(['toggleFilters', 'openGraphBuilder', 'exportActiveTable']);
    expect(toolbar()['openGraphBuilder'].showIf).toBeFalse();
    ctx.permissions.granted = new Set(['demo-view-logs']);
    expect(toolbar()['openGraphBuilder'].showIf).toBeTrue();
    component.isFilterVisible = true;
    expect(toolbar()['toggleFilters'].label).toBe('audit-log.toolbar_hide_filters');
    expect(toolbar()['toggleFilters'].isActive).toBeTrue();
  });

  /**
   * @description Only the filter, report and export actions do something.
   * @input  toggleFilters, openGraphBuilder, handleCreateFormOpened, toggleTable
   * @output filters open; graph builder open; no create form; no trash table
   */
  it('handles only its own toolbar actions', () => {
    component.handleToolbarAction('toggleFilters');
    component.handleToolbarAction('openGraphBuilder');
    component.handleToolbarAction('handleCreateFormOpened');
    component.handleToolbarAction('toggleTable');
    expect(component.isFilterVisible).toBeTrue();
    expect(component.showGraphBuilder).toBeTrue();
    expect(component.showCreateForm).toBeFalse();
    expect(component.showTrashTable).toBeFalse();
  });

  /**
   * @description The detail of a row is loaded by its id; a row without id opens nothing;
   *   closing clears it.
   * @input  handleViewDetails({ id: 5 }); ({}); handleCloseDetails()
   * @output getOne('demo/logs/5') once; detail shown (headed by the event), then cleared
   */
  it('opens and closes the detail of a row', () => {
    (ctx.dataHandler as any).getOne.and.returnValue(of({ id: 5, event_type: 'create' }));
    component.handleViewDetails({ id: 5 });
    component.handleViewDetails({});
    expect((ctx.dataHandler as any).getOne.calls.allArgs()).toEqual([['demo/logs/5']]);
    expect(component.showDetails).toBeTrue();
    expect(component.selectedItemForDetails).toEqual(jasmine.objectContaining({ id: 5 }));
    expect(component.detailsHeading).toBe('demo-logs.event_create');
    component.handleCloseDetails();
    expect(component.showDetails).toBeFalse();
    expect(component.selectedItemForDetails).toBeNull();
  });

  /**
   * @description After sign-in the rows are loaded; a reload uses the current filters; the page
   *   renders its caption.
   * @input  ngOnInit(); refreshData(); detectChanges()
   * @output getPaginatedData('demo/logs', …); invalidateEndpoint('demo/logs'); text
   *   'demo-logs.table_header'
   */
  it('loads, reloads and renders the log', fakeAsync(() => {
    component.ngOnInit();
    expect(ctx.genericTable.getPaginatedData.calls.argsFor(0)[0]).toBe('demo/logs');
    component.refreshData();
    expect(ctx.genericTable.invalidateEndpoint).toHaveBeenCalledWith('demo/logs');
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('demo-logs.table_header');
    discardPeriodicTasks();
  }));

  /**
   * @description Every route of the admin showing this page (core and installed applications)
   *   carries a complete configuration whose report permission is the permission of the route
   *   ('' for a sysadmin-only page without a permission).
   * @input  page routes of the admin with data.auditLog
   * @output core/logs and at least one more; endpoint, section, event types and modules set;
   *   reportPermission = data.permission ('' without one)
   */
  it('is configured on every log route of the admin', async () => {
    const pages: { path: string; data: Route['data'] }[] = [];
    const collect = (routes: Route[], prefix: string) => routes.forEach(route => {
      const path = [prefix, route.path].filter(Boolean).join('/');
      if (route.data?.[AUDIT_LOG_ROUTE_DATA]) pages.push({ path, data: route.data });
      if (route.children) collect(route.children, path);
    });
    collect(adminRoutes(await appRouteTables()), '');
    expect(pages.map(p => p.path)).toContain('core/logs');
    expect(pages.length).toBeGreaterThan(1);
    for (const { path, data } of pages) {
      const config: AuditLogPageConfig = data![AUDIT_LOG_ROUTE_DATA];
      expect(config.endpoint).withContext(path).toMatch(/^[a-z-]+\/logs$/);
      expect(config.section).withContext(path).toMatch(/-logs$/);
      expect(config.eventTypes.length).withContext(path).toBeGreaterThan(0);
      expect(config.modules.length).withContext(path).toBeGreaterThan(0);
      // a sysadmin-only page (no data.permission, sysadmin guard) has no report permission either
      expect(config.reportPermission).withContext(path).toBe(data!['permission'] ?? '');
    }
  });

  /**
   * @description A label comes from the page section, then from the shared one, otherwise the
   *   stored value itself stays (a type without a text is still readable).
   * @input getMergedSection: page has event_create, audit-log has event_log_error; values create,
   *   log_error, unknown_type.
   * @output 'Vytvoření', 'Chyba aplikace', 'unknown_type'.
   */
  it('falls back from the page label to the shared one and to the value', () => {
    ctx.i18n.getMergedSection.and.callFake((section: string) =>
      section === 'demo-logs' ? { event_create: 'Vytvoření' } : section === 'audit-log' ? { event_log_error: 'Chyba aplikace' } : {});
    expect(['create', 'log_error', 'unknown_type'].map(v => auditLogLabel(CONFIG, 'event_', v, ctx.i18n as any)))
      .toEqual(['Vytvoření', 'Chyba aplikace', 'unknown_type']);
  });

  /**
   * @description The detail is readable: the author for people (an account deleted for good
   *   translated), what it concerns, the changes "old → new" by record (also created, deleted and
   *   the dropped rest) and the other details as lines without the changes.
   * @input a row of 'deleted account #7' about User #3 with changes (updated, created,
   *   force_deleted, _more 2) and context {email, remember}.
   * @output author 'audit-log.deleted_account' with 7; affected 'User #3'; change lines; context
   *   lines without `changes`; a moment of the API (activated_at in the changes, expires_at in the
   *   context) in the zone and format of the browser, a text starting with a day as it is.
   */
  it('shows a readable detail', () => {
    ctx.i18n.getValue.and.callFake((key: string) => key === 'audit-log.deleted_account' ? 'Smazaný účet #{id}' : key);
    component.showLogDetails({
      id: 9, event_type: 'update', user_plain: 'deleted account #7', affected_entity_type: 'User', affected_entity_id: 3,
      context_data: {
        email: 'eva@x.cz', remember: false,
        changes: [
          { model: 'User', id: 3, event: 'updated', changes: { full_name: ['Eva Malá', 'Eva Hlavní'], internal_note: ['[masked]', '[masked]'] } },
          { model: 'CoreRole', id: 2, event: 'created', values: { role_name: 'editor' } },
          { model: 'User', id: 4, event: 'force_deleted' },
          { _more: 2 },
        ],
      },
    });
    const view = component.selectedItemForDetails as any;
    expect([view.author_label, view.affected_label]).toEqual(['Smazaný účet #7', 'User #3']);
    expect(view.changes_text.split('\n')).toEqual([
      'User #3 · audit-log.change_updated', '  full_name: Eva Malá → Eva Hlavní', '  internal_note: [masked] → [masked]',
      'CoreRole #2 · audit-log.change_created', '  role_name: editor',
      'User #4 · audit-log.change_force_deleted',
      'audit-log.change_more',
    ]);
    expect(view.context_text).toBe('email: eva@x.cz\nremember: false');
    expect(changeLines([], ctx.i18n as any)).toBeNull();

    // a moment of the API in the zone of the browser and the format of the admin (issue #86, U2)
    ctx.i18n.getValue.and.callFake((p: string) => (p === 'shared.datetime_seconds_format' ? 'd. M. yyyy HH:mm:ss' : p));
    const moment = '2026-12-03T20:15:00.000000Z';
    const local = new Date(moment);
    const pad = (n: number) => String(n).padStart(2, '0');
    const expected = `${local.getDate()}. ${local.getMonth() + 1}. ${local.getFullYear()} ${pad(local.getHours())}:${pad(local.getMinutes())}:00`;
    expect(changeLines([{ model: 'User', id: 3, event: 'updated', changes: { activated_at: [null, moment], note: ['2026-12-03 x', 'b'] } }], ctx.i18n as any)!.split('\n'))
      .toEqual(['User #3 · audit-log.change_updated', `  activated_at: - → ${expected}`, '  note: 2026-12-03 x → b']);
    // the other values of the context the same way (audit 2026-12-03, 2nd round R5)
    component.showLogDetails({ id: 10, event_type: 'update', context_data: { expires_at: moment, note: '2026-12-03 x' } });
    expect((component.selectedItemForDetails as any).context_text).toBe(`expires_at: ${expected}\nnote: 2026-12-03 x`);
  });

  /**
   * @description The detail links: "Otevřít účet" for a row about an account (only with access to
   *   the Accounts page), "Vše od tohoto uživatele" / "Vše z této IP" filter the table and close it.
   * @input a row about User #3 by eva@x.cz from 10.0.0.1; without / with core-administrators-view;
   *   rendered; click on the author link; then showAllBy('origin').
   * @output account id null / 3 with the link /admin/core/administrators?record=3; filters
   *   user_plain eva@x.cz, detail closed, panel open; then also origin 10.0.0.1 - as conditions of the
   *   filter builder ("=").
   */
  it('links the account, the author and the IP from the detail', () => {
    ctx.permissions.granted = new Set();
    component.showLogDetails({ id: 9, event_type: 'update', user_plain: 'eva@x.cz', origin: '10.0.0.1', affected_entity_type: 'User', affected_entity_id: 3 });
    expect(component.detailsAccountId).toBeNull();
    ctx.permissions.granted = new Set(['core-administrators-view']);
    expect(component.detailsAccountId).toBe(3);
    fixture.detectChanges();
    const links = Array.from(document.querySelectorAll('.log-details-links .log-link')) as HTMLElement[];
    expect(links.map(l => l.textContent!.trim())).toEqual(['audit-log.link_open_account', 'audit-log.link_author_rows', 'audit-log.link_ip_rows']);
    expect(links[0].getAttribute('href')).toBe('/admin/core/administrators?record=3');
    links[1].click();
    expect(JSON.parse(component.filters['conditions'] as string)).toEqual([{ f: 'user_plain', o: 'eq', v: 'eva@x.cz' }]);
    expect([component.showDetails, component.isFilterVisible]).toEqual([false, true]);
    component.showAllBy('origin', '10.0.0.1');
    expect(JSON.parse(component.filters['conditions'] as string)).toEqual([{ f: 'user_plain', o: 'eq', v: 'eva@x.cz' }, { f: 'origin', o: 'eq', v: '10.0.0.1' }]);
  });

  /**
   * @description The table shows an account deleted for good for people; the rows are mapped once
   *   per loaded list.
   * @input data [{user_plain 'deleted account #7'}, {user_plain 'jan@x.cz'}]; viewRows twice.
   * @output 'Smazaný účet #7', 'jan@x.cz'; the same array both times.
   */
  it('shows a deleted account for people in the table', () => {
    ctx.i18n.getValue.and.callFake((key: string) => key === 'audit-log.deleted_account' ? 'Smazaný účet #{id}' : key);
    component.data = [{ id: 1, user_plain: 'deleted account #7' }, { id: 2, user_plain: 'jan@x.cz' }];
    const rows = component.viewRows;
    expect(rows.map(r => r['user_plain'])).toEqual(['Smazaný účet #7', 'jan@x.cz']);
    expect(component.viewRows).toBe(rows);
  });

  /**
   * @description The export of a log names its real size, loads it by pages of 5000 and offers the
   *   newest 50 000 records or all of them.
   * @input rendered page; totalItems 48211.
   * @output table inputs exportTotal 48211, exportPageSize 5000, exportLimit 50000; exportRowMap
   *   gives the readable columns of the detail.
   */
  it('exports the log by pages with its real size', () => {
    fixture.detectChanges();
    component.totalItems = 48211;
    (component as any).cd.markForCheck();
    fixture.detectChanges();
    const table = component.activeTable as any;
    expect([table.exportTotal, table.exportPageSize, table.exportLimit]).toEqual([48211, 5000, 50000]);
    // The export holds the readable columns of the detail.
    expect(table.exportRowMap({ id: 1, user_plain: 'jan@x.cz', affected_entity_type: 'User', affected_entity_id: 3 }))
      .toEqual(jasmine.objectContaining({ author_label: 'jan@x.cz', affected_label: 'User #3' }));
  });
});
