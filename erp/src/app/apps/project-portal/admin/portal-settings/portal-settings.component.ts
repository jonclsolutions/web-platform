/**
 * @file portal-settings.component.ts
 * @path src/app/apps/project-portal/admin/portal-settings/portal-settings.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page "Portal settings" (project-portal/settings): the browser tab titles of the
 *   public pages of the portal - the client portal of a project and the order form - in the
 *   shared editor of the core (area `project-portal`, API project-portal/page-titles).
 *   Below the editor the places of the other settings of the portal (PP-21): the maintenance
 *   switch (core Applications), the confirmation e-mail of orders, the project templates - only
 *   the links the user may open.
 * @dependencies PageTitlesEditorComponent (core), PageHeaderComponent, AdminLocalizationService
 *   (section `project-portal-settings`), PermissionService, RouterLink.
 */

import { ChangeDetectionStrategy, Component, HostListener, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { PageTitlesEditorComponent } from '../../../../admin/components/page-titles-editor/page-titles-editor.component';

@Component({
  selector: 'app-portal-settings',
  standalone: true,
  imports: [PageHeaderComponent, PageTitlesEditorComponent, RouterLink],
  templateUrl: './portal-settings.component.html',
  styleUrl: './portal-settings.component.css',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class PortalSettingsComponent {
  /** i18n section of the page (also the labels of the pages: `pt_page_project-portal_*`). */
  readonly section = 'project-portal-settings';

  /** Unsaved titles in the editor (the browser asks before leaving). */
  titlesDirty = false;

  private readonly i18n = inject(AdminLocalizationService);
  private readonly permissions = inject(PermissionService);

  /** The maintenance switch of the portal (core Applications page, dashboard header). */
  get canMaintain(): boolean { return this.permissions.hasPermission('project-portal-set-maintenance-mode'); }
  /** The confirmation e-mail of orders (Orders page). */
  get canEditOrderEmail(): boolean { return this.permissions.hasPermission('project-portal-sales-orders-update'); }
  /** The project templates (Projects page). */
  get canViewProjects(): boolean { return this.permissions.hasPermission('project-portal-projects-view'); }

  /**
   * @description Text of the page section.
   * @param key Key in `project-portal-settings`.
   */
  t(key: string): string {
    return this.i18n.getValue(`${this.section}.${key}`);
  }

  /**
   * @description Asks the browser to confirm leaving the page with unsaved titles.
   * @param event The beforeunload event.
   */
  @HostListener('window:beforeunload', ['$event'])
  onBeforeUnload(event: BeforeUnloadEvent): void {
    if (this.titlesDirty) event.preventDefault();
  }
}
