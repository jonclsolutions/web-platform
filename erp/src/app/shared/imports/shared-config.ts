/**
 * @file shared-config.ts
 * @path src/app/shared/imports/shared-config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Barrel of the configuration types of the builders (table buttons, form inputs,
 *   columns, filters, details, buttons) and the shared date formats.
 * @dependencies the interfaces in shared/interfaces.
 */

export type { TableButtons } from '../interfaces/table-buttons';
export type { InputDefinition } from '../interfaces/input-definiton';
export type { ColumnDefinition } from '../interfaces/generic-form-column-definiton';
export type { FilterColumns } from '../interfaces/filter-columns';
export type { ItemDetailsColumns } from '../interfaces/item-details-columns';
export type { Button } from '../interfaces/button';
export const COMMON_DATE_FORMATS = {
  short: 'dd.MM.yyyy',
  full: 'dd.MM.yyyy HH:mm',
} as const;
