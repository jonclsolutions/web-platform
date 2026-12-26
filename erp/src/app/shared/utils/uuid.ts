/**
 * @file uuid.ts
 * @path src/app/shared/utils/uuid.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Random UUID (version 4) also where crypto.randomUUID is missing - a page without HTTPS, an old browser.
 * @dependencies none
 */

/**
 * @description New random UUID.
 * @returns E.g. "0b0f6e0c-9f0a-4d7e-8b57-3a6d7c1f2e10".
 */
export function newUuid(): string {
  if (typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  const b = crypto.getRandomValues(new Uint8Array(16));
  b[6] = (b[6] & 0x0f) | 0x40;
  b[8] = (b[8] & 0x3f) | 0x80;
  const h = Array.from(b, x => x.toString(16).padStart(2, '0')).join('');
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}
