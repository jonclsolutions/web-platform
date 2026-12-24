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
}

export interface Variant {
  id?: number;
  variant_name: string;
  attribute_1_name?: string;
  attribute_1_value?: string;
  attribute_2_name?: string;
  attribute_2_value?: string;
  sku_variant?: string;
  vat_rate: number;
  stock_quantity: number;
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
  categories?: Category[];
  category_id: number;
  supplier_id?: number;
  name: string;
  slug: string;
  description?: string;
  short_description?: string;
  sku: string;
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
