/**
 * @file index.ts
 * @path src/app/admin/core-pages/settings/index.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Types of the company profile page (core/settings): languages, company details
 *   (SiteSetting) and social links (with the state of their row in the form).
 */

export interface LangMeta {
  code: string;
  name: string;
  iconUrl?: string | null;
  active: boolean;
  isBuiltIn?: boolean;
}

type I18nMap = Record<string, string>;

export interface SiteSetting {
  id?: number;
  /** Registered name from the commercial register (footers, legal documents, billing details). */
  company_name: string;
  /** Name customers know (e-mail headings, Contact page, tab title, SEO); empty = the registered name. */
  brand_name?: string | null;
  brand_tagline: string;
  brand_tagline_i18n: I18nMap;
  ico: string | null;
  dic: string | null;
  /** Entry in the commercial / trade register, e.g. "C 52450, Městský soud v Praze". */
  register_entry?: string | null;
  /** GA4 Measurement ID (format "G-XXXXXXXXXX"). Optional - the web works the same without GA. */
  google_analytics_id?: string | null;
  contact_email: string;
  contact_phone: string | null;
  address: string | null;
  logo_path?: string | null;
  /** Keys of the switched-off optional fields (not shown on the public pages). */
  hidden_fields?: CompanyOptionalField[];
}

/**
 * Company detail fields that can be switched off (API SiteSetting::HIDEABLE_FIELDS). The copyright
 * line and the footer text are texts of the applications (2026-11) - not company details.
 */
export type CompanyOptionalField =
  | 'brand_tagline' | 'ico' | 'dic' | 'register_entry'
  | 'google_analytics_id' | 'contact_phone' | 'address';

/** Stored version of a social link (the unsaved-changes check of its row). */
export interface SocialLinkSaved {
  name: string;
  url: string;
  position: number;
}

export interface SocialLink {
  id?: number;
  name: string;
  url: string;
  icon_path: string;
  position: number;
  /** Stable key of the row in the form (tracking of the list, also for a row not yet saved). */
  _key?: number;
  /** Stored version - null / missing for a new row. */
  _saved?: SocialLinkSaved | null;
  _iconFile?: File | null;
  _iconPreview?: string | null;
  _isNew?: boolean;
}
