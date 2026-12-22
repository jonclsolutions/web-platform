/**
 * @file surveys-admin.routes.ts
 * @path src/app/apps/surveys/admin/surveys-admin.routes.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Admin pages of JS Dotazníky (/admin/surveys/…): the list of the surveys, the editor
 *   of one survey (sections, questions, jumps, publishing), its results (summary with the charts,
 *   the table of the responses), the texts of the public pages and the log - each with its permission and its manual page.
 * @dependencies the page components (lazy), SURVEYS_AUDIT_LOG, unsavedTextsGuard (the editor asks
 *   before leaving with unsaved changes).
 */

import { Routes } from '@angular/router';
import { unsavedTextsGuard } from '../../../admin/components/translation-editor/unsaved-texts.guard';
import { SURVEYS_AUDIT_LOG } from './surveys-logs.config';

export const SURVEYS_ADMIN_ROUTES: Routes = [
  { path: '', redirectTo: 'surveys', pathMatch: 'full' },
  { path: 'surveys', loadComponent: () => import('./list/surveys-list.component').then(m => m.SurveysListComponent), data: { help: 'surveys-list', permission: 'surveys-manage|surveys-results-view' } },
  // the editor of one survey (a published one shows its questions read-only)
  { path: 'surveys/:id', loadComponent: () => import('./editor/survey-editor.component').then(m => m.SurveyEditorComponent), canDeactivate: [unsavedTextsGuard], data: { help: 'surveys-editor', permission: 'surveys-manage|surveys-results-view' } },
  // the results of one survey: the summary with the charts and the table of the responses (the
  // permission of the list like every detail page; without surveys-results-view the page opens the editor)
  { path: 'surveys/:id/results', loadComponent: () => import('./results/survey-results.component').then(m => m.SurveyResultsComponent), data: { help: 'surveys-results', permission: 'surveys-manage|surveys-results-view' } },
  // the texts of the public pages, their languages and browser titles (Texty dotazníků)
  { path: 'texts', loadComponent: () => import('./texts/surveys-texts.component').then(m => m.SurveysTextsComponent), canDeactivate: [unsavedTextsGuard], data: { help: 'surveys-texts', permission: 'surveys-settings-view' } },
  { path: 'logs', loadComponent: () => import('../../../admin/components/audit-log-page/audit-log-page.component').then(m => m.AuditLogPageComponent), data: { help: 'surveys-logs', permission: 'surveys-view-logs', auditLog: SURVEYS_AUDIT_LOG } },
];
