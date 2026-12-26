/**
 * @file uuid.spec.ts
 * @path src/app/shared/utils/uuid.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of newUuid().
 * @dependencies none
 */

import { newUuid } from './uuid';

describe('newUuid', () => {
  /**
   * @description Two different UUIDs of the version 4, also without crypto.randomUUID.
   * @input  two calls; two calls with randomUUID missing
   * @output the shape of the version 4, all different
   */
  it('makes random UUIDs', () => {
    const ids = [newUuid(), newUuid()];
    const own = Object.getOwnPropertyDescriptor(crypto, 'randomUUID');
    Object.defineProperty(crypto, 'randomUUID', { value: undefined, configurable: true });
    ids.push(newUuid(), newUuid());
    if (own) Object.defineProperty(crypto, 'randomUUID', own); else delete (crypto as any).randomUUID;
    ids.forEach(id => expect(id).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/));
    expect(new Set(ids).size).toBe(4);
  });
});
