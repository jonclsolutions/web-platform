/**
 * @file surveys-logs.config.ts
 * @path src/app/apps/surveys/admin/surveys-logs.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The log page of JS Dotazníky (/admin/surveys/logs) - the shared audit log page with
 *   the endpoint, the texts and the event types / modules of the surveys (SurveyLog of the API;
 *   the exports and reports are the common types of the page).
 * @dependencies AuditLogPageConfig.
 */

import { AuditLogPageConfig } from '../../../admin/components/audit-log-page/audit-log-page.config';

export const SURVEYS_AUDIT_LOG: AuditLogPageConfig = {
  endpoint: 'surveys/logs',
  section: 'surveys-logs',
  reportPermission: 'surveys-view-logs',
  eventTypes: [
    'survey_created', 'survey_updated', 'survey_deleted', 'survey_duplicated', 'survey_published',
    'survey_closed', 'survey_reopened', 'survey_texts_imported', 'survey_link_regenerated',
    'responses_deleted', 'responses_exported', 'footer_updated',
    'maintenance_status_changed', 'unauthorized_maintenance_toggle_attempt',
  ],
  modules: ['Survey', 'SurveySetting'],
};
