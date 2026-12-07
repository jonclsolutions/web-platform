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

export interface CategoryNode {
  id: number;
  name: string;
  slug: string;
  parent_id: number | null;
  is_active: boolean;
  sort_order: number;
  image_path?: string | null;
  description?: string | null;
  children: CategoryNode[];
  products_count?: number;
  isEditing?: boolean;
  isExpanded?: boolean;
  isLoading?: boolean;
  directChildrenCount?: number;
  totalRecursiveCount?: number;
}
