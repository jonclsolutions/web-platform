/**
 * @file helpdesk.app.ts
 * @path src/app/apps/helpdesk/helpdesk.app.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manifest of the application "Helpdesk" - the reports of the clients about their
 *   projects. Switched on only on the central installation (API `HELPDESK_ENABLED` - the session
 *   lists it, appAccessGuard).
 * @dependencies AppManifest; its admin route table.
 */

import type { AppManifest } from '../app-manifest';
import { HELPDESK_PUBLIC_AREA, HELPDESK_PUBLIC_ROUTES } from './public/helpdesk-public.routes';

export const HELPDESK_APP: AppManifest = {
  id: 'helpdesk',
  icon: 'message',
  color: 'indigo',
  nameKey: 'module_helpdesk',
  descriptionKey: 'app_description_helpdesk',
  tabPermission: 'view-helpdesk',
  adminI18n: true,
  nav: [
    {
      key: 'helpdesk-main', labelKey: 'nav_group_helpdesk',
      items: [
        { path: 'tickets', permission: 'helpdesk-tickets-view', labelKey: 'nav_helpdesk_tickets', keywords: ['hlášení', 'tickety', 'chyby', 'dotazy', 'podpora', 'reports', 'tickets', 'support'], icon: 'inbox' },
        { path: 'projects', permission: 'helpdesk-projects-view', labelKey: 'nav_helpdesk_projects', keywords: ['projekty', 'klienti', 'kód podpory', 'klíč', 'kontakty', 'projects', 'clients', 'support code', 'key', 'contacts'], icon: 'briefcase' },
      ],
    },
    {
      key: 'helpdesk-system', labelKey: 'nav_group_system',
      items: [
        { path: 'logs', permission: 'helpdesk-view-logs', labelKey: 'nav_helpdesk_logs', keywords: ['logy', 'záznamy', 'audit', 'logs'], icon: 'file-lines' },
      ],
    },
  ],
  logsPage: 'logs',
  adminRoutes: () => import('./admin/helpdesk-admin.routes').then(m => m.HELPDESK_ADMIN_ROUTES),
  // the public page /helpdesk (its texts are the module `helpdesk`) - only where the API has the application
  publicArea: HELPDESK_PUBLIC_AREA,
  publicRoutes: HELPDESK_PUBLIC_ROUTES,
};
