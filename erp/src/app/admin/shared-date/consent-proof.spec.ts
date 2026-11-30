/**
 * @file consent-proof.spec.ts
 * @path src/app/admin/shared-date/consent-proof.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of consentProofText() (proof of a consent of a public form shown in the
 *   administration, VP-13): the time in the date format of the administration with the version of
 *   the legal document, the time alone without a version, the "not recorded" text without a time
 *   and the raw time when it cannot be formatted.
 * @dependencies i18n stub (getValue → key or the version text; getDateLocale 'en-US').
 */

import { consentProofText } from './consent-proof';

describe('consentProofText', () => {
  /** Admin translations: the version text has placeholders, other keys are returned as they are. */
  const i18n = {
    getValue: (path: string) => (path === 'shared.consent_version' ? 'version {version} ({lang})' : path),
    getDateLocale: () => 'en-US',
  };
  const version = { id: 4, document: 'privacy_policy', version: 3, lang: 'cz', effective_from: '2026-11-01' };

  /**
   * @description A kept consent shows when and to which version; without a version only when;
   *   without a time the "not recorded" text (older records, records made in the administration).
   * @input '2026-11-30 14:05:00' + version 3 cz; the same without a version; null; undefined.
   * @output '30. 11. 2026 14:05 · version 3 (cz)'; '30. 11. 2026 14:05'; 'shared.consent_not_recorded' ×2.
   */
  it('describes the kept consent', () => {
    expect(consentProofText('2026-11-30 14:05:00', version, i18n, 'shared.consent_version', 'shared.consent_not_recorded'))
      .toBe('30. 11. 2026 14:05 · version 3 (cz)');
    expect(consentProofText('2026-11-30 14:05:00', null, i18n, 'shared.consent_version', 'shared.consent_not_recorded'))
      .toBe('30. 11. 2026 14:05');
    expect(consentProofText(null, version, i18n, 'shared.consent_version', 'shared.consent_not_recorded')).toBe('shared.consent_not_recorded');
    expect(consentProofText(undefined, undefined, i18n, 'shared.consent_version', 'shared.consent_not_recorded')).toBe('shared.consent_not_recorded');
  });

  /**
   * @description A time that cannot be formatted (unknown locale, broken value) is shown as it came.
   * @input Locale 'xx-YY'; value 'not a date'.
   * @output The raw times with the version text.
   */
  it('shows the raw time when it cannot be formatted', () => {
    const unknown = { ...i18n, getDateLocale: () => 'xx-YY' };
    expect(consentProofText('2026-11-30 14:05:00', version, unknown, 'shared.consent_version', 'shared.consent_not_recorded'))
      .toBe('2026-11-30 14:05:00 · version 3 (cz)');
    expect(consentProofText('not a date', null, i18n, 'shared.consent_version', 'shared.consent_not_recorded')).toBe('not a date');
  });
});
