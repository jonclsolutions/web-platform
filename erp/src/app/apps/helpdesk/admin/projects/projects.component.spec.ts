/**
 * @file projects.component.spec.ts
 * @path src/app/apps/helpdesk/admin/projects/projects.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ProjectsComponent (Helpdesk → Projekty): the display values of a row,
 *   the toolbar by the permission, opening a project and the detail after creating one; the domain
 *   as the API takes it.
 * @dependencies src/testing/admin-test-helpers.ts.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Router } from '@angular/router';

import { ProjectsComponent } from './projects.component';
import { DOMAIN_PATTERN, HelpdeskProject, asciiDomain } from '../helpdesk.models';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ProjectsComponent (helpdesk)', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ProjectsComponent>;

  /** Creates the page for an account with the permissions. */
  const create = async (granted: string[] | 'all') => {
    ctx = createAdminTestContext({ granted });
    ctx.i18n.getValue.and.callFake((path: string) => path.replace('helpdesk-projects.', ''));
    await TestBed.configureTestingModule({ imports: [ProjectsComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(ProjectsComponent);
    fixture.detectChanges();
  };

  afterEach(() => fixture.destroy());

  /**
   * @description The state, kind and way of reporting get their names; "Nový projekt" only for a manager.
   * @input A closed mobile project with a key; a manager and a reader.
   * @output status_closed, type_mobile, connection_button; showIf true / false.
   */
  it('shows the rows and the toolbar', async () => {
    await create('all');
    const row = fixture.componentInstance.exportRow({ id: 1, status: 'closed', type: 'mobile', connection: 'button' });
    expect([row.status_label, row.type_label, row.connection_label]).toEqual(['status_closed', 'type_mobile', 'connection_button']);
    expect(fixture.componentInstance.toolbarButtons[0].showIf).toBeTrue();
    fixture.destroy();
    TestBed.resetTestingModule();
    await create(['helpdesk-projects-view']);
    expect(fixture.componentInstance.toolbarButtons[0].showIf).toBeFalse();
  });

  /**
   * @description "Nový projekt" opens the window; the created project opens its detail and the list
   *   drops its cache; the filters switch their label.
   * @input create; onCreated({ id: 7 }); toggleFilters.
   * @output adding true → false; invalidateEndpoint; navigation to …/projects/7; toolbar_hide_filters.
   */
  it('creates a project and opens it', async () => {
    await create('all');
    const page = fixture.componentInstance;
    const navigate = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
    page.handleToolbarAction('create');
    expect(page.adding()).toBeTrue();
    page.onCreated({ id: 7 } as HelpdeskProject);
    expect(page.adding()).toBeFalse();
    expect(ctx.genericTable.invalidateEndpoint).toHaveBeenCalledWith('helpdesk/projects');
    expect(navigate).toHaveBeenCalledOnceWith(['/admin/helpdesk/projects', 7]);
    page.handleToolbarAction('toggleFilters');
    expect(page.toolbarButtons[1].label).toBe('toolbar_hide_filters');
  });

  /**
   * @description The domain: lower case, diacritics as ASCII; an address is no domain.
   * @input 'Firma.CZ', 'pekárna.cz', 'https://firma.cz', 'firma'.
   * @output firma.cz and xn--pekrna-rta.cz pass the pattern; the others do not.
   */
  it('takes a domain as the API does', async () => {
    await create('all');
    expect(asciiDomain(' Firma.CZ ')).toBe('firma.cz');
    expect(['Firma.CZ', 'pekárna.cz', 'https://firma.cz', 'firma'].map(value => DOMAIN_PATTERN.test(asciiDomain(value)))).toEqual([true, true, false, false]);
  });
});
