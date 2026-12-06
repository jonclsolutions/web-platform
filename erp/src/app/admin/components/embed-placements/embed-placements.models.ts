/**
 * @file embed-placements.models.ts
 * @path src/app/admin/components/embed-placements/embed-placements.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Shapes of the API embeds/{module} (CoreEmbedController): the pages of the host,
 *   the parts the other applications offer, the placements.
 * @dependencies none
 */

/** A page of the host where parts may be placed. */
export interface EmbedPageInfo {
  key: string;
  label_i18n: Record<string, string>;
}

/** A part offered by an application. */
export interface EmbedItemInfo {
  key: string;
  app: string;
  label_i18n: Record<string, string>;
}

/** A part placed on a page (order = order in the list). */
export interface EmbedPlacement {
  page: string;
  embed: string;
}

/** Answer of GET embeds/{module}. */
export interface EmbedPlacementsResponse {
  pages: EmbedPageInfo[];
  items: EmbedItemInfo[];
  placements: EmbedPlacement[];
  can_update: boolean;
}
