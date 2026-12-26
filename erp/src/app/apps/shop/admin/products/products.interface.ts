/**
 * @file products.interface.ts
 * @path src/app/apps/shop/admin/products/products.interface.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Types of the products of the e-shop admin: a product with its prices, variants,
 *   images, categories and supplier, as the API answers them and the form sends them.
 * @dependencies None (plain types).
 */

import type { Translations } from '../shared/translations';

export interface ProductImage {
  [key: string]: any;
  id?: number;
  product_id?: number;
  variant_id?: number;
  image_path: string;
  alt_text: string;
  is_primary: boolean;
  sort_order: number;
  file?: File;
  url?: string;
  _delete?: boolean;
}

export interface Category {
  id: number;
  name: string;
  slug: string;
}

export interface Supplier {
  id: number;
  name: string;
}

export interface ProductPrices {
  id?: number;
  product_id?: number;
  variant_id?: number | null;
  vat_rate: number;

  price_eur_with_vat: number;
  price_eur_without_vat?: number;

  cost_price_eur?: number;
  /** Prices with VAT in the other currencies. */
  currency_prices?: Record<string, any>;
  /** Sale prices with VAT, their first and last day and the lowest price of the 30 days before the discount by currency. */
  sale_price_eur?: number | null;
  sale_currency_prices?: Record<string, any>;
  sale_from?: string | null;
  sale_to?: string | null;
  sale_reference?: Record<string, number>;
}

export interface Variant {
  id?: number;
  variant_name: string;
  /** Values of the attributes. */
  options?: { value_id: number; attribute_id: number; attribute: string | null; value: string | null }[];
  sku_variant?: string;
  /** Code of the package. */
  ean?: string | null;
  vat_rate: number;
  stock_quantity: number;
  /** Contents of the package, null = as the product. */
  unit_quantity?: number | null;
  /** Pieces at which the variant is reported, null = only when it is sold out. */
  stock_warning_level?: number | null;
  /** Texts in the other languages. */
  translations?: Translations;
  /** Code at the supplier, empty = the one of the product. */
  supplier_code?: string | null;
  images?: ProductImage[];
  _delete?: boolean;
  prices?: ProductPrices;
  price_with_vat_eur?: number;
  price_without_vat_eur?: number;
  cost_price_eur?: number;
  /** Prices with VAT in the other currencies. */
  currency_prices?: Record<string, any>;
}

export interface Product {
  id?: number;
  /** Unit the price is converted to (UnitPrice of the API), null = none; the contents of the package. */
  unit_code?: string | null;
  unit_quantity?: number | null;
  categories?: Category[];
  category_id: number;
  supplier_id?: number;
  /** Texts in the other languages. */
  translations?: Translations;
  /** What the supplier says about the goods: its code, the smallest quantity, the delivery time in days. */
  supplier_code?: string | null;
  supplier_min_quantity?: number | null;
  supplier_delivery_days?: number | null;
  /** Safety data shown with the goods. */
  manufacturer_id?: number | null;
  manufacturer?: { name: string } | null;
  model_type?: string | null;
  safety_info?: string | null;
  /** The EU rules on product safety do not apply to the goods. */
  gpsr_exempt?: boolean;
  name: string;
  slug: string;
  description?: string;
  short_description?: string;
  sku: string;
  /** Code of the package. */
  ean?: string | null;
  stock_quantity: number;
  stock_warning_level: number;
  is_active: boolean;
  is_featured: boolean;
  images?: ProductImage[];
  variants?: Variant[];
  category?: Category;
  supplier?: Supplier;
  created_at?: string;
  updated_at?: string;
  prices?: ProductPrices;
  price_eur?: number;
  cost_price_eur?: number;
  /** Prices with VAT in the other currencies. */
  currency_prices?: Record<string, any>;
}
