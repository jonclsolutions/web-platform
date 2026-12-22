/**
 * @file surveys.app.ts
 * @path src/app/apps/surveys/surveys.app.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Manifest of JS Dotazníky - surveys like a form builder (sections, nine types of
 *   questions, "Other…" answers, jumps between the sections by an answer, a closing date), the
 *   anonymous responses with their table, charts and CSV, the public survey pages with their own
 *   maintenance (translation module `surveys`) - what the core needs to know about it
 *   (apps.registry.ts).
 * @dependencies AppManifest; its admin and public route tables.
 */

import type { AppManifest } from '../app-manifest';
import { SURVEYS_ADMIN_ROUTES } from './admin/surveys-admin.routes';
import { SURVEYS_PUBLIC_AREA, SURVEYS_PUBLIC_ROUTES } from './public/surveys-public.routes';

export const SURVEYS_APP: AppManifest = {
  id: 'surveys',
  icon: 'clipboard',
  color: 'rose',
  nameKey: 'module_surveys',
  descriptionKey: 'app_description_surveys',
  tabPermission: 'view-surveys',
  adminI18n: true,
  nav: [
    {
      key: 'surveys-main', labelKey: 'nav_group_surveys',
      items: [
        { path: 'surveys', permission: 'surveys-manage|surveys-results-view', labelKey: 'nav_surveys_list', keywords: ['dotazníky', 'ankety', 'formuláře', 'otázky', 'odpovědi', 'výsledky', 'grafy', 'surveys', 'forms', 'questions', 'responses', 'results'], icon: 'clipboard' },
      ],
    },
    {
      key: 'surveys-system', labelKey: 'nav_group_system',
      items: [
        { path: 'texts', permission: 'surveys-settings-view', labelKey: 'nav_surveys_texts', keywords: ['texty dotazníků', 'překlady', 'jazyky', 'názvy stránek', 'survey texts', 'translations', 'languages', 'page titles'], icon: 'code' },
        { path: 'logs', permission: 'surveys-view-logs', labelKey: 'nav_surveys_logs', keywords: ['logy dotazníků', 'záznamy', 'audit', 'logs'], icon: 'file-lines' },
      ],
    },
  ],
  maintenance: { endpoint: 'surveys/maintenance', permission: 'surveys-set-maintenance-mode', activeField: 'is_surveys_active', messageField: 'maintenance_message', showsMessage: true },
  logsPage: 'logs',
  // the window "Jazyky" of the texts of the surveys (which central languages they offer)
  languagesPage: 'texts',
  // what a language lacks outside the texts page (SurveysApp::contentMissing() of the API)
  missingPartLinks: {
    surveys_questions: '/admin/surveys/surveys',
  },
  adminRoutes: SURVEYS_ADMIN_ROUTES,
  // the public survey pages (/<language>/survey/…) - their texts are the module `surveys`
  publicArea: SURVEYS_PUBLIC_AREA,
  publicRoutes: SURVEYS_PUBLIC_ROUTES,
};
