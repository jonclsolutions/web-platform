/**
 * @file consent-proof.ts
 * @path src/app/admin/shared-date/consent-proof.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Text of the proof of a consent kept with a record of a public form (audit of the
 *   public part 2026-11, VP-13): when it was given and to which published legal document -
 *   "30. 11. 2026 14:05 · version 3 (cz)". A record sent before the proof was kept shows the
 *   "not recorded" text; a record created in the administration (an admin or the system as its
 *   author, issue #82) needs no consent of the form - "not required (created in the
 *   administration)". Used by the details of inquiries, job applications and orders.
 * @usage `consentProofText(record.privacy_consent_at, record.privacy_policy, i18n, 'shared.consent_version', 'shared.consent_not_recorded', record.created_by_type)`
 * @dependencies admin-date-format (the one date format of the administration), Angular DatePipe
 */
import { DatePipe } from '@angular/common';
import { adminDateFormat } from './admin-date-format';

/** @description Published version a consent points to (API LegalDocuments::versionSummary()). */
export interface LegalVersionSummary {
  id: number;
  document: string;
  version: number;
  lang: string;
  effective_from: string;
}

/** @description Text of a record created in the administration - no consent of a form is asked there. */
export const CONSENT_ADMIN_KEY = 'shared.consent_admin';

/** @description What the helper needs of the admin localization. */
export interface ConsentTexts {
  getValue(path: string): string;
  getDateLocale?(): string;
}

/**
 * @description "<date and time> · <version text>" of a kept consent, "not required" for a record
 *   created in the administration, or the "not recorded" text (sent before the proof was kept).
 * @param at Time of the consent (Y-m-d H:i:s) or null.
 * @param version Version of the document or null.
 * @param i18n Admin localization.
 * @param versionKey Text key of the version, placeholders {version} and {lang}.
 * @param noneKey Text key of a consent that was not recorded.
 * @param createdByType Type of the author who created the record (`created_by_type`): `user` /
 *   `system` = created in the administration.
 * @returns string
 */
export function consentProofText(at: string | null | undefined, version: LegalVersionSummary | null | undefined,
  i18n: ConsentTexts, versionKey: string, noneKey: string, createdByType?: string | null): string {
  if (!at) return i18n.getValue(createdByType === 'user' || createdByType === 'system' ? CONSENT_ADMIN_KEY : noneKey);
  let when = at;
  try {
    when = new DatePipe(i18n.getDateLocale?.() ?? 'en-US').transform(at.replace(' ', 'T'), adminDateFormat(i18n, 'datetime')) ?? at;
  } catch {
    when = at;
  }
  if (!version) return when;
  return `${when} · ${i18n.getValue(versionKey).replace('{version}', String(version.version)).replace('{lang}', version.lang)}`;
}
