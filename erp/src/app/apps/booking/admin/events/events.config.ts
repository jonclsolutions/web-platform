/**
 * @file events.config.ts
 * @path src/app/apps/booking/admin/events/events.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration of the page Reservation events (/admin/booking/events): the row buttons
 *   (open the settings of the event; delete - only an event without an upcoming reservation, also
 *   several selected at once), the toolbar, the form of a new event (name and mode - the
 *   rest is set in the detail; a new event is private until published), the columns, the values
 *   of the export, the filters (BookingEventController::filterFields() of the API) and the display
 *   values of a row (state, visibility, mode, capacity).
 * @dependencies AdminLocalizationService, EVENT_TONES, authorshipColumns / authorshipFilterColumns.
 */

import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { authorshipColumns, authorshipFilterColumns } from '../../../../admin/components/record-history/record-history';
import { BookingEvent, EVENT_TONES, pluralText } from '../booking.models';

const SECTION = 'booking-events';

/**
 * @description Row buttons: the settings of the event (a page of its own) and its deletion - not
 *   offered while it has an upcoming reservation (the API refuses it - BOOKING_HAS_UPCOMING); the
 *   delete button also enables "Smazat vybrané" (POST booking/events/bulk-delete skips such events).
 * @param i18n Texts of the administration.
 */
export function createEventButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_open`), isActive: true, type: 'neutral_button', action: 'generate_form', icon: 'edit' },
    {
      display_name: '', header_name: i18n.getValue(`${SECTION}.btn_delete`), isActive: true, type: 'delete_button', action: 'delete',
      permission: 'booking-events-manage', icon: 'delete', visibleWhen: (row: BookingEvent) => !row.upcoming_count,
    },
  ];
}

/**
 * @description Toolbar: a new event, the filters and the export.
 * @param i18n Texts of the administration.
 */
export function createEventToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'create', label: i18n.getValue(`${SECTION}.toolbar_create`), icon: '', class: 'btn-primary', showIf: true },
    { action: 'toggleFilters', label: i18n.getValue(`${SECTION}.toolbar_filters`), icon: '', class: 'btn-filter', isActive: false },
    { action: 'exportActiveTable', label: i18n.getValue(`${SECTION}.toolbar_export`), icon: '', class: 'btn-export', showIf: true },
  ];
}

/**
 * @description Form of a new event: its name and mode (the times and the rest in its detail).
 * @param i18n Texts of the administration.
 */
export function createEventFormFields(i18n: AdminLocalizationService): Core.InputDefinition[] {
  return [
    {
      column_name: 'name', label: i18n.getValue(`${SECTION}.field_name`), placeholder: i18n.getValue(`${SECTION}.field_name_placeholder`),
      type: 'text', required: true, max: 160, errorMessage: i18n.getValue(`${SECTION}.field_name_error`),
      hint: i18n.getValue(`${SECTION}.field_name_hint`),
      editable: true, show_in_edit: true, show_in_create: true,
    },
    {
      column_name: 'mode', label: i18n.getValue(`${SECTION}.field_mode`), type: 'select', required: true, defaultValue: 'slots',
      options: [
        { value: 'slots', label: i18n.getValue(`${SECTION}.mode_slots`), detail: i18n.getValue(`${SECTION}.mode_slots_hint`) },
        { value: 'duration', label: i18n.getValue(`${SECTION}.mode_duration`), detail: i18n.getValue(`${SECTION}.mode_duration_hint`) },
      ],
      editable: true, show_in_edit: true, show_in_create: true,
    },
  ];
}

/**
 * @description Columns of the list.
 * @param i18n Texts of the administration.
 */
export function createEventColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  return [
    { key: 'name', header: i18n.getValue(`${SECTION}.col_name`), type: 'text', primary: true },
    { key: 'status_label', header: i18n.getValue(`${SECTION}.col_status`), type: 'text', tones: EVENT_TONES, toneKey: 'status' },
    { key: 'visibility_label', header: i18n.getValue(`${SECTION}.col_visibility`), type: 'text' },
    { key: 'mode_label', header: i18n.getValue(`${SECTION}.col_mode`), type: 'text' },
    { key: 'capacity_label', header: i18n.getValue(`${SECTION}.col_capacity`), type: 'text', width: 'fit' },
    // a plain number (the red count is for things waiting - audit C6), also on the phone card (C15)
    { key: 'upcoming_count', header: i18n.getValue(`${SECTION}.col_upcoming`), type: 'number', width: 'fit', mobile: 'meta' },
    ...authorshipColumns(i18n),
  ];
}

/**
 * @description Values of the export of the list (the export takes the columns of the detail - B3).
 * @param i18n Texts of the administration.
 */
export function createEventDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  const column = (key: string, label: string, type = 'text'): Core.ItemDetailsColumns => ({ key, displayName: i18n.getValue(`${SECTION}.${label}`), type } as Core.ItemDetailsColumns);
  return [
    column('id', 'col_id'),
    column('name', 'col_name'),
    column('location', 'col_location'),
    column('status_label', 'col_status'),
    column('visibility_label', 'col_visibility'),
    column('mode_label', 'col_mode'),
    column('capacity_label', 'col_capacity'),
    column('upcoming_count', 'col_upcoming'),
    column('public_url', 'col_public_url'),
    { key: 'created_at', displayName: i18n.getValue(`${SECTION}.col_created`), type: 'date', format: 'medium' } as Core.ItemDetailsColumns,
  ];
}

/**
 * @description Fields of the filter builder.
 * @param i18n Texts of the administration.
 */
export function createEventFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  const option = (prefix: string, value: string) => ({ value, label: i18n.getValue(`${SECTION}.${prefix}_${value}`) });
  return [
    { key: 'name', header: i18n.getValue(`${SECTION}.col_name`), type: 'text', placeholder: '', canSort: true },
    { key: 'location', header: i18n.getValue(`${SECTION}.col_location`), type: 'text', placeholder: '', canSort: true },
    { key: 'status', header: i18n.getValue(`${SECTION}.col_status`), type: 'select', options: ['active', 'paused', 'archived'].map(v => option('status', v)), placeholder: '', canSort: true },
    { key: 'visibility', header: i18n.getValue(`${SECTION}.col_visibility`), type: 'select', options: ['public', 'link'].map(v => option('visibility', v)), placeholder: '', canSort: true },
    { key: 'mode', header: i18n.getValue(`${SECTION}.col_mode`), type: 'select', options: ['slots', 'duration'].map(v => option('mode', v)), placeholder: '', canSort: true },
    { key: 'created_at', header: i18n.getValue(`${SECTION}.col_created`), type: 'date', placeholder: '', canSort: true },
    ...authorshipFilterColumns(i18n),
  ];
}

/**
 * @description Display values of a row: state, visibility, mode and the capacity ("3 osob").
 * @param event Event of the API.
 * @param i18n Texts of the administration.
 */
export function withEventLabels<T extends Partial<BookingEvent>>(event: T, i18n: AdminLocalizationService):
  T & { status_label: string; visibility_label: string; mode_label: string; capacity_label: string } {
  const unit = event.capacity_unit === 'persons' ? 'capacity_persons' : 'capacity_reservations';
  return {
    ...event,
    status_label: i18n.getValue(`${SECTION}.status_${event.status}`),
    visibility_label: i18n.getValue(`${SECTION}.visibility_${event.visibility}`),
    mode_label: i18n.getValue(`${SECTION}.mode_${event.mode}`),
    // the word in the right form of the number ("1 rezervace", "5 rezervací" - audit C4)
    capacity_label: event.capacity == null ? '' : pluralText(i18n, `${SECTION}.${unit}`, event.capacity),
  };
}
