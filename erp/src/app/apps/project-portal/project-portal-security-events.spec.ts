/**
 * @file project-portal-security-events.spec.ts
 * @path src/app/apps/project-portal/project-portal-security-events.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the security events of the Project portal: its manifest registers the
 *   event types its API writes, and its admin texts explain each of them in both languages (the
 *   security monitoring of the core reads them through the merged `security-events` section).
 * @dependencies project-portal.app (PROJECT_PORTAL_APP), admin/i18n/{cz,en}.json
 */

import { PROJECT_PORTAL_APP } from './project-portal.app';
import appCz from './admin/i18n/cz.json';
import appEn from './admin/i18n/en.json';

describe('Project portal security events', () => {
  /**
   * @description The manifest lists the four event types of the portal API, and each has its label,
   *   "what happened" and "we recommend" in the `security-events` section of both languages.
   * @input PROJECT_PORTAL_APP.securityEventTypes; the admin texts cz / en of the application.
   * @output The four types; no missing text.
   */
  it('registers its event types with their texts', () => {
    const types = PROJECT_PORTAL_APP.securityEventTypes ?? [];
    expect([...types]).toEqual(['project_login_failed', 'project_login_invalid_token', 'project_session_invalid', 'sales_lead_token_invalid']);
    for (const [lang, file] of [['cz', appCz], ['en', appEn]] as const) {
      const section = (file as any)['security-events'] ?? {};
      const missing = types.flatMap(type =>
        [`event_${type}`, `explain_${type}_what`, `explain_${type}_recommendation`].filter(key => !section[key]));
      expect(missing).withContext(lang).toEqual([]);
    }
  });
});
