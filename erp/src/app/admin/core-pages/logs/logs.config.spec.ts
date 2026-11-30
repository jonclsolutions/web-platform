/**
 * @file logs.config.spec.ts
 * @path src/app/admin/core-pages/logs/logs.config.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the configuration of the core log: every event type and module of the
 *   page and every common type of the core has its label in Czech and in English (49 types showed
 *   their technical key before 2026-11-30). That the API writes no type missing from the list is
 *   checked by AuditLogEventTypesTest of the API.
 * @dependencies logs.config (CORE_AUDIT_LOG), audit-log-page.config (common types / modules,
 *   auditLogLabelKey), assets/i18n/admin/{cz,en}.
 */

import { CORE_AUDIT_LOG } from './logs.config';
import { AUDIT_LOG_COMMON_EVENT_TYPES, AUDIT_LOG_COMMON_MODULES, auditLogLabelKey } from '../../components/audit-log-page/audit-log-page.config';
import adminCz from '../../../../assets/i18n/admin/cz/cz.json';
import adminEn from '../../../../assets/i18n/admin/en/en.json';

describe('CORE_AUDIT_LOG', () => {
  /**
   * @description Labels of the core log: its own types / modules in `core-logs`, the common ones
   *   of every log in `audit-log`, both languages; no type listed twice.
   * @input CORE_AUDIT_LOG, AUDIT_LOG_COMMON_*; the admin texts cz / en.
   * @output No missing key; the lists without duplicates.
   */
  it('has a label for every event type and module in both languages', () => {
    for (const [lang, file] of [['cz', adminCz], ['en', adminEn]] as const) {
      const own = (file as any)['core-logs'];
      const common = (file as any)['audit-log'];
      const missing = [
        ...CORE_AUDIT_LOG.eventTypes.map(t => auditLogLabelKey('event_', t)).filter(k => !own[k]),
        ...CORE_AUDIT_LOG.modules.map(m => auditLogLabelKey('module_', m)).filter(k => !own[k]),
        ...AUDIT_LOG_COMMON_EVENT_TYPES.map(t => auditLogLabelKey('event_', t)).filter(k => !common[k]),
        ...AUDIT_LOG_COMMON_MODULES.map(m => auditLogLabelKey('module_', m)).filter(k => !common[k]),
      ];
      expect(missing).withContext(lang).toEqual([]);
    }
    expect(new Set(CORE_AUDIT_LOG.eventTypes).size).toBe(CORE_AUDIT_LOG.eventTypes.length);
    expect(CORE_AUDIT_LOG.eventTypes.filter(t => AUDIT_LOG_COMMON_EVENT_TYPES.includes(t))).toEqual([]);
  });
});
