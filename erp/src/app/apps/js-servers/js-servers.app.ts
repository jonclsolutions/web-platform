/**
 * @file js-servers.app.ts
 * @path src/app/apps/js-servers/js-servers.app.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manifest of the application "JS Servery" - the overview of the servers of the
 *   clients (every installation reports its system status to the central one). For the sysadmin
 *   role only (`sysadminOnly`: no permission shows its tab or opens a page) and switched on only on
 *   the central installation (API `JS_SERVERS_ENABLED` - the session lists it, appAccessGuard).
 * @dependencies AppManifest; its admin route table.
 */

import type { AppManifest } from '../app-manifest';
import { JS_SERVERS_ADMIN_ROUTES } from './admin/js-servers-admin.routes';

export const JS_SERVERS_APP: AppManifest = {
  id: 'js-servers',
  icon: 'server',
  color: 'emerald',
  nameKey: 'module_js-servers',
  descriptionKey: 'app_description_js_servers',
  // never granted - the application is for the sysadmin only (sysadminOnly)
  tabPermission: 'view-js-servers',
  sysadminOnly: true,
  adminI18n: true,
  nav: [
    {
      key: 'js-servers-main', labelKey: 'nav_group_js_servers',
      items: [
        { path: 'servers', permission: null, sysadminOnly: true, labelKey: 'nav_js_servers_servers', keywords: ['servery', 'klienti', 'instalace', 'stav serverů', 'monitoring', 'servers', 'clients', 'installations', 'server status'], icon: 'server' },
      ],
    },
    {
      key: 'js-servers-system', labelKey: 'nav_group_system',
      items: [
        { path: 'settings', permission: null, sysadminOnly: true, labelKey: 'nav_js_servers_settings', keywords: ['nastavení', 'e-maily', 'upozornění', 'notifikace', 'settings', 'e-mails', 'alerts', 'notifications'], icon: 'settings' },
        { path: 'logs', permission: null, sysadminOnly: true, labelKey: 'nav_js_servers_logs', keywords: ['logy', 'záznamy', 'audit', 'logs'], icon: 'file-lines' },
      ],
    },
  ],
  logsPage: 'logs',
  adminRoutes: JS_SERVERS_ADMIN_ROUTES,
};
