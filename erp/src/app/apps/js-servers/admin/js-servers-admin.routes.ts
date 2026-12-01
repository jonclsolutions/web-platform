/**
 * @file js-servers-admin.routes.ts
 * @path src/app/apps/js-servers/admin/js-servers-admin.routes.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Admin pages of the application "JS Servery", below `/admin/js-servers/` (inside
 *   AdminLayoutComponent). STRICTLY the sysadmin role: appAccessGuard on the application and
 *   sysadminGuard on every page (no `data.permission` - the application has no permissions; the API
 *   refuses everybody else too, middleware `sysadmin`). Each page is loaded on its first visit and
 *   has its manual page (`data.help`) and a sidebar item.
 * @usage `adminRoutes` of JS_SERVERS_APP; `help` = id of a page of the internal manual
 *   (api/app/Apps/JsServers/Resources/knowledge-base).
 */

import { Routes } from '@angular/router';
import { sysadminGuard } from '../../../core/auth/guards/sysadmin.guard';
import { JS_SERVERS_AUDIT_LOG } from './js-servers-logs.config';

export const JS_SERVERS_ADMIN_ROUTES: Routes = [
  { path: '', redirectTo: 'logs', pathMatch: 'full' },
  { path: 'logs', loadComponent: () => import('../../../admin/components/audit-log-page/audit-log-page.component').then(m => m.AuditLogPageComponent), data: { help: 'js-servers-logs', auditLog: JS_SERVERS_AUDIT_LOG }, canActivate: [sysadminGuard] },
];
