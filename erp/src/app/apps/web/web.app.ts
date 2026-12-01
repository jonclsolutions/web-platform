/**
 * @file web.app.ts
 * @path src/app/apps/web/web.app.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manifest of the web application (public website, inquiries, job applications, texts of the web) - what the core needs to know about it (apps.registry.ts).
 * @dependencies AppManifest; its admin and public route tables.
 */

import type { AppManifest } from '../app-manifest';
import { WEB_ADMIN_ROUTES } from './admin/web-admin.routes';
import { WEB_PUBLIC_FALLBACK_ROUTES, WEB_PUBLIC_ROUTES, WEB_PUBLIC_AREA } from './public/web-public.routes';

export const WEB_APP: AppManifest = {
  id: 'web',
  icon: 'globe',
  color: 'indigo',
  nameKey: 'module_web',
  descriptionKey: 'app_description_web',
  tabPermission: 'view-web',
  adminI18n: true,
  nav: [
    {
      key: 'web-overview', labelKey: 'nav_group_overview',
      items: [
        { path: 'welcome-page', permission: 'web-welcome-page-view', labelKey: 'nav_welcome', keywords: ['vítejte', 'úvod', 'welcome'], icon: 'home' },
        { path: 'dashboard', permission: 'web-view-dashboard', labelKey: 'nav_dashboard', keywords: ['nástěnka', 'přehled', 'návštěvnost', 'statistiky', 'dashboard', 'traffic', 'analytics'], icon: 'bar-chart' },
      ],
    },
    {
      key: 'web-business', labelKey: 'nav_group_business',
      items: [
        { path: 'user-request', permission: 'web-user-requests-view', labelKey: 'nav_user_request', keywords: ['poptávky', 'dotazy', 'kontaktní formulář', 'zprávy', 'inquiries', 'requests', 'contact form', 'messages'], icon: 'file-text' },
      ],
    },
    {
      key: 'web-content', labelKey: 'nav_group_content',
      items: [
        { path: 'edit-website', permission: 'web-edit-website-view', labelKey: 'nav_edit_website', keywords: ['texty webu', 'obsah webu', 'překlady', 'faq', 'časté dotazy', 'pracovní pozice', 'kariéra', 'reference', 'názvy stránek', 'seo', 'znalostní báze', 'média', 'obrázky', 'fotky', 'video', 'website texts', 'content', 'translations', 'jobs', 'page titles', 'media', 'images'], icon: 'code' },
      ],
    },
    {
      key: 'web-people', labelKey: 'nav_group_people',
      items: [
        { path: 'job-applications', permission: 'web-job-applications-view', labelKey: 'nav_job_applications', keywords: ['uchazeči', 'životopisy', 'cv', 'přihlášky', 'nábor', 'kariéra', 'applicants', 'job applications', 'resumes', 'recruitment'], icon: 'users' },
      ],
    },
    {
      key: 'web-system', labelKey: 'nav_group_system',
      items: [
        { path: 'logs', permission: 'web-view-web-logs', labelKey: 'nav_web_logs', keywords: ['logy webu', 'záznamy', 'audit', 'web logs'], icon: 'file-lines' },
      ],
    },
  ],
  maintenance: { endpoint: 'web/settings', permission: 'web-set-maintenance-mode', activeField: 'is_web_active', messageField: 'web_maintenance_message', showsMessage: true },
  // the inquiry confirmation e-mail opened in the language (UserRequestComponent, ?email-template=)
  missingPartLinks: { inquiry_email: '/admin/web/user-request?email-template={lang}' },
  logsPage: 'logs',
  // the window "Jazyky" of the texts of the web (which central languages the website offers)
  languagesPage: 'edit-website',
  adminRoutes: WEB_ADMIN_ROUTES,
  publicArea: WEB_PUBLIC_AREA,
  publicRoutes: WEB_PUBLIC_ROUTES,
  publicFallbackRoutes: WEB_PUBLIC_FALLBACK_ROUTES,
};
