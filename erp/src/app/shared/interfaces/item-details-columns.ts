/**
 * @file item-details-columns.ts
 * @path src/app/shared/interfaces/item-details-columns.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Column of the detail of a record (DetailsBuilderComponent) - its label, the type
 *   that decides how the value is shown, and whether the graph builder can chart it.
 * @dependencies none
 */
export interface ItemDetailsColumns {
  key: string;
  displayName: string;
  /**
   * 'avatar': the value is the signed URL of a profile photo (null = the default image);
   * 'lines': a text whose line breaks are kept (a note, "key: value" lines).
   */
  type: 'text' | 'file' | 'files' | 'currency' | 'date' | 'boolean' | 'image' | 'array' | 'object' | 'avatar' | 'lines';
  format?: string;
  importable?: boolean;
  chartable?: boolean;
  chartAggregation?: 'count' | 'sum' | 'avg';
  chartPossibleValues?: string[];
  /**
   * Leave the row out when the record has no value (null / '') - a value that says nothing for
   * this record (e.g. the persons of a reservation of an event counting reservations).
   */
  hideEmpty?: boolean;
  /** The value opens a record of another page (`?record=`): its page and the field with its id; without the id it stays a text. */
  record?: { route: string; idKey: string };
}
