/**
 * @file category-node.ts
 * @path src/app/apps/shop/admin/components/interfaces/category-node.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A category of the e-shop as a node of the category tree of the admin, with the
 *   UI state of the tree (editing, expanded, loading) and the counts of products.
 * @dependencies None (plain types).
 */

import type { Translations } from '../../shared/translations';

export interface CategoryNode {
  id: number;
  name: string;
  slug: string;
  parent_id: number | null;
  is_active: boolean;
  sort_order: number;
  /** Address of the image (tiles of the catalogue). */
  image_url?: string | null;
  /** The version the form was opened with (RefusesStaleEdit of the API). */
  edit_version?: string;
  description?: string | null;
  /** Texts in the other languages. */
  translations?: Translations;
  children: CategoryNode[];
  products_count?: number;
  /** Goods in the trash - after a restoration they would have no category. */
  trashed_products_count?: number;
  isEditing?: boolean;
  isExpanded?: boolean;
  isLoading?: boolean;
  directChildrenCount?: number;
  totalRecursiveCount?: number;
}
