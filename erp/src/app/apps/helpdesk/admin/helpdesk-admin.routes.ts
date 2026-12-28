/**
 * @file helpdesk-admin.routes.ts
 * @path src/app/apps/helpdesk/admin/helpdesk-admin.routes.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Admin pages of the application "Helpdesk", below `/admin/helpdesk/` (inside
 *   AdminLayoutComponent, AuthGuard checks `data.permission` of every page). Each page is loaded
 *   on its first visit; every page has its manual page (`data.help`) and a sidebar item.
 * @usage `adminRoutes` of HELPDESK_APP; `help` = id of a page of the internal manual
 *   (api/app/Apps/Helpdesk/Resources/knowledge-base).
 */

import { Routes } from '@angular/router';
import { unsavedTextsGuard } from '../../../admin/components/translation-editor/unsaved-texts.guard';
import { HELPDESK_AUDIT_LOG } from './helpdesk-logs.config';

export const HELPDESK_ADMIN_ROUTES: Routes = [
  { path: '', redirectTo: 'tickets', pathMatch: 'full' },
  { path: 'tickets', loadComponent: () => import('./tickets/tickets.component').then(m => m.TicketsComponent), data: { help: 'helpdesk-tickets', permission: 'helpdesk-tickets-view' } },
  { path: 'tickets/:id', loadComponent: () => import('./ticket-detail/ticket-detail.component').then(m => m.TicketDetailComponent), canDeactivate: [unsavedTextsGuard], data: { help: 'helpdesk-tickets', permission: 'helpdesk-tickets-view' } },
  { path: 'projects', loadComponent: () => import('./projects/projects.component').then(m => m.ProjectsComponent), data: { help: 'helpdesk-projects', permission: 'helpdesk-projects-view' } },
  { path: 'projects/:id', loadComponent: () => import('./project-detail/project-detail.component').then(m => m.ProjectDetailComponent), data: { help: 'helpdesk-projects', permission: 'helpdesk-projects-view' } },
  { path: 'logs', loadComponent: () => import('../../../admin/components/audit-log-page/audit-log-page.component').then(m => m.AuditLogPageComponent), data: { help: 'helpdesk-logs', permission: 'helpdesk-view-logs', auditLog: HELPDESK_AUDIT_LOG } },
];
