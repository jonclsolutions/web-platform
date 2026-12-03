/**
 * @file record-history.ts
 * @path src/app/admin/components/record-history/record-history.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The author and the history of a record (issue #82) - shared pieces of the admin:
 *   the readable name of who changed data (an admin by his e-mail, otherwise "Systém",
 *   "Veřejnost", "Neznámé"), the list columns "Vytvořil" / "Naposledy upravil" and the fields of the
 *   filter builder for them, the shape of a history entry of the API, the names of its fields and
 *   the readable form of its values.
 * @usage A list page adds `...authorshipColumns(i18n)` to its table columns and
 *   `...authorshipFilterColumns(i18n)` to its filter fields (when its API list takes the
 *   conditions - ListFilter). The detail shows RecordAuthorshipComponent by itself.
 * @note Texts: section `record-history` of the core; an application adds the names of its parts
 *   (`type_<type>`) and of their fields (`field_<field>`) to the same section in its own i18n file.
 * @dependencies AdminLocalizationService (texts, date format), admin-date-format.
 */
import { DatePipe } from '@angular/common';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { ColumnDefinition } from '../../../shared/interfaces/generic-form-column-definiton';
import { FilterColumns } from '../../../shared/interfaces/filter-columns';
import { InputDefinition } from '../../../shared/interfaces/input-definiton';
import { ItemDetailsColumns } from '../../../shared/interfaces/item-details-columns';
import { adminDateFormat } from '../../shared-date/admin-date-format';

/** Translation section of the author and the history of a record. */
export const RECORD_HISTORY_SECTION = 'record-history';

/** Who changed data: an admin, the system (scheduler, queue), the public, unknown (older records). */
export type ActorType = 'user' | 'system' | 'public' | 'unknown';

/** Every kind of an author (the filter select). */
export const ACTOR_TYPES: readonly ActorType[] = ['user', 'system', 'public', 'unknown'];

/**
 * Times the bar of the author shows (created, last changed) - the values of a record with an
 * author leave them out (audit 2026-12-03 #10, 2nd round #27).
 */
export const AUTHORSHIP_TIME_KEYS: readonly string[] = ['created_at', 'updated_at'];

/**
 * @description The record has an author (an admin answer of a model with one) - its bar shows who
 *   and when, so the values leave out AUTHORSHIP_TIME_KEYS.
 * @param item The record.
 */
export function hasAuthorship(item: unknown): boolean {
  return !!item && typeof (item as Record<string, unknown>)['created_by_type'] === 'string';
}

/** Values of a text longer than this are collapsed in the history ("Zobrazit celé"). */
export const LONG_VALUE_LENGTH = 200;

/** One changed field of a history entry (CoreRecordHistoryResource). */
export interface RecordHistoryChange {
  field: string;
  old?: unknown;
  new?: unknown;
  /** A secret / a value the reader may not see - only THAT it changed. */
  hidden?: boolean;
  /** A long value cut by the server. */
  truncated?: boolean;
  /** Name of the record a reference (`*_id`) pointed to / points to. */
  old_label?: string;
  new_label?: string;
}

/** One entry of the history of a record (CoreRecordHistoryResource). */
export interface RecordHistoryEntry {
  id: number;
  at: string;
  event: 'created' | 'updated' | 'deleted' | 'restored' | 'anonymized' | string;
  record: { type: string; id: number; label: string | null; own: boolean };
  actor: { type: ActorType | string; label: string };
  changes: RecordHistoryChange[];
  request_id: string | null;
  /** How many records of its kind the same action changed (a bulk action when above 1). */
  batch_size: number;
  /** The action wrote a row into the log of the record's application (the link to the log). */
  has_log?: boolean;
}

/** Meta of a page of the history. */
export interface RecordHistoryMeta {
  total: number;
  per_page: number;
  current_page: number;
  last_page: number;
  type: string;
  /** `core` or the id of the application whose audit log has the rows of the entries. */
  log_app: string | null;
}

/**
 * @description Text of the section `record-history`, or null when the section has no such key
 *   (an optional name - e.g. of a field).
 * @param i18n Admin localization service.
 * @param key Key in the section.
 */
export function historyText(i18n: AdminLocalizationService, key: string): string | null {
  const value = i18n.getMergedSection(RECORD_HISTORY_SECTION)?.[key];
  return typeof value === 'string' && value !== '' ? value : null;
}

/**
 * @description Readable name of who changed data: the e-mail of an admin, otherwise the name of
 *   the kind ("Systém", "Veřejnost", "Neznámé"); nothing known = "Neznámé".
 * @param type Kind of the author (`created_by_type`, `actor.type`).
 * @param label Its label (`created_by_label`, `actor.label`).
 * @param i18n Admin localization service.
 */
export function actorLabel(type: unknown, label: unknown, i18n: AdminLocalizationService): string {
  if (type === 'user' && typeof label === 'string' && label !== '') return label;
  const kind = typeof type === 'string' && ACTOR_TYPES.includes(type as ActorType) && type !== 'user' ? type : 'unknown';
  return i18n.getValue(`${RECORD_HISTORY_SECTION}.actor_${kind}`);
}

/**
 * @description Readable value of an author column of a list (`created_by_label` /
 *   `updated_by_label`): an e-mail stays, a kind gets its name.
 * @param value Label of the column.
 * @param i18n Admin localization service.
 */
export function authorCellLabel(value: unknown, i18n: AdminLocalizationService): string {
  if (typeof value !== 'string' || value === '') return actorLabel(null, null, i18n);
  return ACTOR_TYPES.includes(value as ActorType) && value !== 'user' ? actorLabel(value, value, i18n) : value;
}

/**
 * @description List columns "Vytvořil" and "Naposledy upravil" (type `author`; not on the phone
 *   card - it has room for the main values only). "Vytvořil" is hidden in the table - two author
 *   columns made the lists narrow; it stays in the export, the filter and the bar of the detail
 *   (audit 2026-12-03 #11, decision 3rd round).
 * @param i18n Admin localization service.
 */
export function authorshipColumns(i18n: AdminLocalizationService): ColumnDefinition[] {
  return [
    { key: 'created_by_label', header: i18n.getValue(`${RECORD_HISTORY_SECTION}.created_by`), type: 'author', mobile: false, hidden: true },
    { key: 'updated_by_label', header: i18n.getValue(`${RECORD_HISTORY_SECTION}.updated_by`), type: 'author', mobile: false },
  ];
}

/**
 * @description Fields of the filter builder for the author (ListFilter of the API adds them to
 *   every list of a model with an author): who created / last changed it - the kind and the
 *   e-mail of the admin.
 * @param i18n Admin localization service.
 */
export function authorshipFilterColumns(i18n: AdminLocalizationService): FilterColumns[] {
  const kinds = ACTOR_TYPES.map(type => ({ value: type, label: i18n.getValue(`${RECORD_HISTORY_SECTION}.actor_type_${type}`) }));
  const text = (key: string) => i18n.getValue(`${RECORD_HISTORY_SECTION}.${key}`);
  return [
    { key: 'created_by_type', header: text('filter_created_by_type'), type: 'select', options: kinds, placeholder: '', canSort: false },
    { key: 'created_by_label', header: text('filter_created_by_label'), type: 'text', placeholder: text('filter_email_placeholder'), canSort: false },
    { key: 'updated_by_type', header: text('filter_updated_by_type'), type: 'select', options: kinds, placeholder: '', canSort: false },
    { key: 'updated_by_label', header: text('filter_updated_by_label'), type: 'text', placeholder: text('filter_email_placeholder'), canSort: false },
  ];
}

/**
 * @description Formats a time of the history in the admin date format and language.
 * @param value ISO time / `YYYY-MM-DD HH:MM:SS`.
 * @param i18n Admin localization service.
 * @param kind `datetime` (default) or `date`.
 * @returns The formatted time, the value itself when it is not a time, '' for none.
 */
export function historyTime(value: unknown, i18n: AdminLocalizationService, kind: 'date' | 'datetime' = 'datetime'): string {
  if (typeof value !== 'string' || value === '') return '';
  const date = new Date(value.includes('T') ? value : value.replace(' ', 'T'));
  if (isNaN(date.getTime())) return value;
  // a valid date always formats (the pipe answers null only for no date)
  return String(new DatePipe(i18n.getDateLocale()).transform(date, adminDateFormat(i18n, kind)));
}

/** A decimal number as the database keeps it (a price, a rate). */
const DB_DECIMAL = /^-?\d+\.\d+$/;

/**
 * @description The value is empty (shown as "(prázdné)", never crossed out).
 * @param value Stored value.
 */
export function isEmptyHistoryValue(value: unknown): boolean {
  return value === null || value === undefined || value === '' || (Array.isArray(value) && value.length === 0);
}

/**
 * @description A size in bytes as KB / MB.
 * @param bytes Size.
 */
function fileSize(bytes: number): string {
  return bytes < 1024 * 1024 ? `${Math.max(1, Math.round(bytes / 1024))} KB` : `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

/** A plain date / date with a time as the database keeps it. */
const DB_DATE = /^\d{4}-\d{2}-\d{2}$/;
const DB_DATETIME = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/;

/**
 * @description Readable form of a value of a history entry: none "(prázdné)", yes / no, a choice by
 *   its label, a date / time in the admin format, a decimal number in the admin language, a size
 *   of a `*_bytes` field in KB / MB, the id of a `*_id` reference without a name as "#12", a list
 *   joined by commas, an object as JSON.
 * @param value Stored value.
 * @param i18n Admin localization service.
 * @param options Choices of the field (its select in the form of the page), if any.
 * @param field Name of the field (a size in bytes, a reference).
 */
export function historyValue(value: unknown, i18n: AdminLocalizationService, options?: { value: string; label: string }[], field = ''): string {
  if (value === null || value === undefined || value === '') return i18n.getValue(`${RECORD_HISTORY_SECTION}.value_empty`);
  if (typeof value === 'number' && field.endsWith('_bytes')) return fileSize(value);
  if (typeof value === 'boolean') return i18n.getValue(value ? 'shared.yes' : 'shared.no');
  if (Array.isArray(value)) {
    return value.every(item => item === null || typeof item !== 'object')
      ? (value.length ? value.map(item => historyValue(item, i18n, options)).join(', ') : i18n.getValue(`${RECORD_HISTORY_SECTION}.value_empty`))
      : JSON.stringify(value);
  }
  if (typeof value === 'object') return JSON.stringify(value);
  const option = options?.find(item => String(item.value) === String(value));
  if (option) return option.label;
  // a reference without a name (personal data are not copied - a customer of an order): its id
  if (field.endsWith('_id') && /^\d+$/.test(String(value))) return `#${value}`;
  if (typeof value === 'string' && DB_DATE.test(value)) return historyTime(value, i18n, 'date');
  if (typeof value === 'string' && DB_DATETIME.test(value)) return historyTime(value, i18n);
  if (typeof value === 'string' && DB_DECIMAL.test(value)) {
    const decimals = value.split('.')[1].length;
    return Number(value).toLocaleString(i18n.getDateLocale(), { minimumFractionDigits: Math.min(decimals, 2), maximumFractionDigits: decimals });
  }
  return String(value);
}

/**
 * @description Name of a field: the label of the page (its detail / form, own fields of the record
 *   only), else the name of the section `record-history` (`field_<field>`, also of the parts of
 *   the applications), else the field itself readable ("stock_quantity" → "Stock quantity").
 * @param field Field of the entry.
 * @param i18n Admin localization service.
 * @param pageLabels Labels of the page (field → label), for the record's own fields.
 */
export function historyFieldLabel(field: string, i18n: AdminLocalizationService, pageLabels?: Record<string, string>): string {
  const own = pageLabels?.[field];
  if (own) return own;
  const known = historyText(i18n, `field_${field}`);
  if (known) return known;
  const words = field.replace(/_id$/, '').replace(/_/g, ' ').trim();
  return words.charAt(0).toUpperCase() + words.slice(1);
}

/**
 * @description Name of the kind of a part of a record ("Varianta", "Příloha"…): the section
 *   `record-history` (`type_<type>`), else the type itself readable.
 * @param type History type of the part.
 * @param i18n Admin localization service.
 */
export function historyTypeLabel(type: string, i18n: AdminLocalizationService): string {
  return historyText(i18n, `type_${type}`) ?? historyFieldLabel(type, i18n);
}

/** Choices of a field of a page (its select). */
export type FieldOptions = Record<string, { value: string; label: string }[]>;

/**
 * @description Labels of the fields of a page for the history of its record: the form fields,
 *   then the detail columns (the detail wins - it names the value as the reader sees it).
 * @param detailColumns Detail columns of the page.
 * @param inputDefinitions Form fields of the page.
 */
export function pageFieldLabels(detailColumns: ItemDetailsColumns[] = [], inputDefinitions: InputDefinition[] = []): Record<string, string> {
  const labels: Record<string, string> = {};
  for (const input of inputDefinitions) if (input.label) labels[input.column_name] = input.label;
  for (const column of detailColumns) if (column.displayName) labels[column.key] = column.displayName;
  return labels;
}

/**
 * @description Choices of the select fields of a page (value → label in the history).
 * @param inputDefinitions Form fields of the page.
 */
export function pageFieldOptions(inputDefinitions: InputDefinition[] = []): FieldOptions {
  const options: FieldOptions = {};
  for (const input of inputDefinitions) if (input.options?.length) options[input.column_name] = input.options;
  return options;
}

/**
 * @description Labels and choices of the fields of a page for the history of its record, built
 *   again only when the page gives other definitions (a stable object for the inputs of the
 *   history between checks).
 * @usage `private readonly historyFields = new HistoryFieldsMemo();`
 *   `get historyLabels() { return this.historyFields.of(this.columns, this.inputs).labels; }`
 */
export class HistoryFieldsMemo {
  /** Labels of the last definitions. */
  labels: Record<string, string> = {};
  /** Choices of the last definitions. */
  options: FieldOptions = {};
  private columns: ItemDetailsColumns[] | null | undefined = null;
  private inputs: InputDefinition[] | null | undefined = null;

  /**
   * @description Takes the definitions of the page (builds the labels when they changed).
   * @param detailColumns Detail columns of the page.
   * @param inputDefinitions Form fields of the page.
   * @returns This memo with its labels and choices.
   */
  of(detailColumns: ItemDetailsColumns[] | undefined, inputDefinitions: InputDefinition[] | undefined): HistoryFieldsMemo {
    if (detailColumns !== this.columns || inputDefinitions !== this.inputs) {
      this.columns = detailColumns;
      this.inputs = inputDefinitions;
      this.labels = pageFieldLabels(detailColumns ?? [], inputDefinitions ?? []);
      this.options = pageFieldOptions(inputDefinitions ?? []);
    }
    return this;
  }
}
