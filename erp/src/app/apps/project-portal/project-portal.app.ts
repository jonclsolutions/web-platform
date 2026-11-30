/**
 * @file project-portal.app.ts
 * @path src/app/apps/project-portal/project-portal.app.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manifest of the customer project portal (dashboard, sales leads, orders with the public order form, projects, their client portal, templates, settings, the portal log) - what the core needs to know about it (apps.registry.ts).
 * @dependencies AppManifest; its admin and public route tables.
 */

import type { AppManifest } from '../app-manifest';
import { PROJECT_PORTAL_ADMIN_ROUTES } from './admin/project-portal-admin.routes';
import { PROJECT_PORTAL_PUBLIC_ROUTES } from './public/project-portal-public.routes';

export const PROJECT_PORTAL_APP: AppManifest = {
  id: 'project-portal',
  icon: 'folder',
  color: 'rose',
  nameKey: 'module_project-portal',
  descriptionKey: 'app_description_project_portal',
  tabPermission: 'view-project-portal',
  adminI18n: true,
  nav: [
    {
      key: 'project-portal-overview', labelKey: 'nav_group_overview',
      items: [
        { path: 'dashboard', permission: 'project-portal-view-dashboard', labelKey: 'nav_dashboard', keywords: ['nástěnka', 'přehled', 'dashboard', 'overview'], icon: 'bar-chart' },
      ],
    },
    {
      key: 'project-portal-business', labelKey: 'nav_group_business',
      items: [
        { path: 'sales-leads', permission: 'project-portal-sales-leads-view', labelKey: 'nav_sales_leads', keywords: ['leady', 'obchodní případy', 'příležitosti', 'zájemci', 'sales leads', 'opportunities', 'prospects'], icon: 'user-check' },
        { path: 'sales-orders', permission: 'project-portal-sales-orders-view', labelKey: 'nav_sales_orders', keywords: ['objednávky', 'zakázky', 'smlouvy', 'e-mail objednávky', 'orders', 'contracts'], icon: 'box' },
      ],
    },
    {
      key: 'project-portal-projects', labelKey: 'nav_group_projects',
      items: [
        { path: 'projects', permission: 'project-portal-projects-view', labelKey: 'nav_projects', keywords: ['projekty', 'klientský portál', 'vlákna', 'zprávy', 'projects', 'client portal', 'threads'], icon: 'folder' },
      ],
    },
    {
      key: 'project-portal-system', labelKey: 'nav_group_system',
      items: [
        { path: 'settings', permission: 'project-portal-settings-view', labelKey: 'nav_project_portal_settings', keywords: ['nastavení portálu', 'klientský portál', 'portal settings'], icon: 'globe-settings' },
        { path: 'logs', permission: 'project-portal-view-logs', labelKey: 'nav_project_portal_logs', keywords: ['logy portálu', 'záznamy', 'audit', 'portal logs'], icon: 'file-lines' },
      ],
    },
  ],
  maintenance: { endpoint: 'project-portal/maintenance', permission: 'project-portal-set-maintenance-mode', activeField: 'is_portal_active', messageField: 'portal_maintenance_message', showsMessage: true },
  // the order confirmation e-mail opened in the language (?email-template=)
  missingPartLinks: { portal_order_email: '/admin/project-portal/sales-orders?email-template={lang}' },
  logsPage: 'logs',
  // Security events of the portal API (sign-in to a project, its session, the form of a lead).
  securityEventTypes: ['project_login_failed', 'project_login_invalid_token', 'project_session_invalid', 'sales_lead_token_invalid'],
  adminRoutes: PROJECT_PORTAL_ADMIN_ROUTES,
  publicRoutes: PROJECT_PORTAL_PUBLIC_ROUTES,
};
