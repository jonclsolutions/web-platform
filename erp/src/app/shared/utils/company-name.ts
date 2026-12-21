/**
 * @file company-name.ts
 * @path src/app/shared/utils/company-name.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The two names of the company profile (`public/legal/config`, admin "Company
 *   details"): `company_name` = the registered name from the commercial register (footers, legal
 *   documents, billing details) and `brand_name` = the name customers know (optional). The pages
 *   that speak to customers (tab title, SEO, Contact page) show the company name, or the
 *   registered name when it is empty - the same rule as the API (SiteSetting::displayName()).
 * @usage `companyDisplayName(settings)`
 * @dependencies none
 */

/** The part of the company details both names come from. */
export interface CompanyNames {
  company_name?: string | null;
  brand_name?: string | null;
}

/**
 * @description The name to show to customers.
 * @param settings Company details (null / undefined before they load).
 * @returns The company name (trimmed), else the registered name (trimmed), else ''.
 */
export function companyDisplayName(settings: CompanyNames | null | undefined): string {
  const brand = typeof settings?.brand_name === 'string' ? settings.brand_name.trim() : '';
  if (brand) return brand;
  return typeof settings?.company_name === 'string' ? settings.company_name.trim() : '';
}
