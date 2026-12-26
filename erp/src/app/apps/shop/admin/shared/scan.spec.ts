/**
 * @file scan.spec.ts
 * @path src/app/apps/shop/admin/shared/scan.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the scanned codes.
 * @dependencies scan.ts
 */

import { findByCode, hasCode, isValidEan, scannedCode } from './scan';

describe('scan', () => {
  /**
   * @description Codes of a scanner and their check.
   * @input  digits with spaces; the keys of the Czech keyboard; a code of the shop; right and wrong EAN; goods with 13 digits and a 12-digit code
   * @output the digits; the same digits; untouched; true ×2, false ×2; found by both codes, not by an empty one or a part;
   *         a SKU shared by variants is ambiguous
   */
  it('reads the codes', () => {
    expect([' 96385074 ', 'éžěšč+', 'SKU-ě1'].map(scannedCode)).toEqual(['96385074', '062341', 'SKU-ě1']);
    expect(['4006381333931', '4006381 333931', '4006381333930', '123'].map(isValidEan)).toEqual([true, true, false, false]);
    const goods = { ean: '0036000291452', sku: 'Mug-1' };
    expect(['036000291452', 'MUG-1', '', '3600029145'].map(code => hasCode(goods, code))).toEqual([true, true, false, false]);
    expect(hasCode({ ean: null, sku: null }, 'x')).toBeFalse();
    const shirts = [{ sku: 'S-1', ean: '96385074' }, { sku: 'S-1', ean: null }];
    expect(['96385074', 'S-1', 'x'].map(code => findByCode(shirts, code))).toEqual([shirts[0], 'ambiguous', null]);
  });
});
