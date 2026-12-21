/**
 * @file company-name.spec.ts
 * @path src/app/shared/utils/company-name.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of companyDisplayName (the name shown to customers).
 * @dependencies companyDisplayName (./company-name)
 */

import { companyDisplayName } from './company-name';

describe('companyDisplayName', () => {
  /**
   * @description The company name wins; an empty / blank one gives the registered name.
   * @input {brand 'Joncl', company 'Regio s.r.o.'}; brand ' '; brand null; no settings.
   * @output 'Joncl'; 'Regio s.r.o.'; 'Regio s.r.o.'; ''.
   */
  it('prefers the company name and falls back to the registered name', () => {
    expect(companyDisplayName({ brand_name: ' Joncl ', company_name: 'Regio s.r.o.' })).toBe('Joncl');
    expect(companyDisplayName({ brand_name: ' ', company_name: ' Regio s.r.o. ' })).toBe('Regio s.r.o.');
    expect(companyDisplayName({ brand_name: null, company_name: 'Regio s.r.o.' })).toBe('Regio s.r.o.');
    expect(companyDisplayName(null)).toBe('');
  });
});
