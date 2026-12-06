/**
 * @file reservations.config.ts
 * @path src/app/apps/booking/admin/reservations/reservations.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration of the page Reservations (/admin/booking/reservations): the views
 *   (upcoming, today, all, cancelled), the row buttons (detail, edit, cancel), the toolbar, the
 *   edit form (contact, notes, attendance), the columns, the detail, the filters
 *   (BookingReservationController::filterFields() of the API) and the display values of a row.
 * @dependencies AdminLocalizationService, consentProofText, authorshipColumns, booking.models.ts.
 */

import * as Core from '../../../../shared/imports/core-providers';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { authorshipColumns, authorshipFilterColumns } from '../../../../admin/components/record-history/record-history';
import { consentProofText } from '../../../../admin/shared-date/consent-proof';
import { BookingEvent, BookingReservation, RESERVATION_TONES, formatWhen, isCancellable, isCancelled } from '../booking.models';

const SECTION = 'booking-reservations';

/**
 * Views of the list (the list preset of the API, `all` = none) with their default order;
 * `unresolved` = "K uzavření": confirmed reservations of the last 30 days that ended without a
 * result (Dorazil / Nedorazil) - the reminder of the calendar opens it.
 */
export const RESERVATION_VIEWS = ['upcoming', 'today', 'unresolved', 'all', 'cancelled'] as const;
export type ReservationView = typeof RESERVATION_VIEWS[number];

/** Order of a view: the coming ones from the nearest, the others from the newest. */
export const VIEW_SORT: Record<ReservationView, 'asc' | 'desc'> = { upcoming: 'asc', today: 'asc', unresolved: 'desc', all: 'desc', cancelled: 'desc' };

/** Permission of every change of a reservation. */
export const MANAGE_PERMISSION = 'booking-reservations-manage';

/**
 * @description Row buttons: the detail, the edit form (not of a cancelled one) and the
 *   cancellation (only an upcoming confirmed one - B5).
 * @param i18n Texts of the administration.
 */
export function createReservationButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  // nothing to correct of a cancelled one, nor of one whose personal data the retention erased
  const open = (item: any) => !isCancelled(item) && !item?.anonymized_at;
  const cancellable = (item: any) => isCancellable(item);
  return [
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_details`), isActive: true, type: 'info_button', action: 'details', icon: 'search' },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_edit`), isActive: true, type: 'neutral_button', action: 'edit', permission: MANAGE_PERMISSION, icon: 'edit', visibleWhen: open },
    { display_name: '', header_name: i18n.getValue(`${SECTION}.btn_cancel`), isActive: true, type: 'delete_button', action: 'generate_form', permission: MANAGE_PERMISSION, icon: 'x', visibleWhen: cancellable },
  ];
}

/**
 * @description Toolbar: a new reservation, cancelling a whole day, the filters, the export.
 * @param i18n Texts of the administration.
 * @param canManage The user may change reservations.
 */
export function createReservationToolbarButtons(i18n: AdminLocalizationService, canManage: boolean): Core.Button[] {
  return [
    { action: 'create', label: i18n.getValue(`${SECTION}.toolbar_create`), icon: '', class: 'btn-primary', showIf: canManage },
    { action: 'cancelDay', label: i18n.getValue(`${SECTION}.toolbar_cancel_day`), icon: '', class: 'btn-neutral', showIf: canManage },
    { action: 'toggleFilters', label: i18n.getValue(`${SECTION}.toolbar_filters`), icon: '', class: 'btn-filter', isActive: false },
    { action: 'exportActiveTable', label: i18n.getValue(`${SECTION}.toolbar_export`), icon: '', class: 'btn-export', showIf: true },
  ];
}

/**
 * @description The edit form of a reservation: the contact, the note of the visitor, the
 *   attendance and the internal note (the time is changed by a new reservation).
 * @param i18n Texts of the administration.
 */
export function createReservationFormFields(i18n: AdminLocalizationService): Core.InputDefinition[] {
  const field = (column: string, type: string, extra: Partial<Core.InputDefinition>): Core.InputDefinition => ({
    column_name: column, label: i18n.getValue(`${SECTION}.field_${column}`), type, required: false,
    editable: true, show_in_edit: true, show_in_create: false, ...extra,
  } as Core.InputDefinition);
  return [
    field('status', 'select', {
      required: true,
      options: ['confirmed', 'attended', 'no_show'].map(value => ({ value, label: i18n.getValue(`${SECTION}.status_${value}`) })),
    }),
    field('name', 'text', { required: true, max: 160, errorMessage: i18n.getValue(`${SECTION}.field_name_error`) }),
    field('email', 'email', { required: true, max: 190, pattern: '[^@\\s]+@[^@\\s]+\\.[^@\\s]+', errorMessage: i18n.getValue(`${SECTION}.field_email_error`) }),
    field('phone', 'tel', { max: 40 }),
    field('note', 'textarea', { max: 2000 }),
    field('admin_note', 'textarea', { max: 2000, placeholder: i18n.getValue(`${SECTION}.field_admin_note_placeholder`) }),
  ];
}

/**
 * @description Columns of the list (Osob only when an event counts persons).
 * @param i18n Texts of the administration.
 * @param events The events (loaded later - none: no Osob column).
 */
export function createReservationColumns(i18n: AdminLocalizationService, events: BookingEvent[] = []): Core.ColumnDefinition[] {
  // the persons only when an event counts them - else the column would be empty (audit C5)
  const persons = events.some(event => event.capacity_unit === 'persons');
  return [
    // the time is the key of a reservation: as wide as it needs, never cut (audit C3)
    { key: 'when_label', header: i18n.getValue(`${SECTION}.col_when`), type: 'text', primary: true, width: 'fit' },
    { key: 'event_name', header: i18n.getValue(`${SECTION}.col_event`), type: 'text' },
    { key: 'name', header: i18n.getValue(`${SECTION}.col_name`), type: 'text' },
    { key: 'contact_label', header: i18n.getValue(`${SECTION}.col_contact`), type: 'text' },
    { key: 'persons_label', header: i18n.getValue(`${SECTION}.col_persons`), type: 'text', width: 'fit', hidden: !persons },
    { key: 'status_label', header: i18n.getValue(`${SECTION}.col_status`), type: 'text', tones: RESERVATION_TONES, toneKey: 'status_tone' },
    { key: 'source_label', header: i18n.getValue(`${SECTION}.col_source`), type: 'text', width: 'fit' },
    ...authorshipColumns(i18n),
  ];
}

/**
 * @description Values of the detail (also the export - B3/B4): the reservation with the contact
 *   and the notes of the visitor (a reader without the edit permission sees them only here); the
 *   edit form shows the editable ones as its fields.
 * @param i18n Texts of the administration.
 */
export function createReservationDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  const column = (key: string, label: string, type = 'text'): Core.ItemDetailsColumns => ({ key, displayName: i18n.getValue(`${SECTION}.details_${label}`), type } as Core.ItemDetailsColumns);
  return [
    column('event_name', 'event'),
    column('when_label', 'when'),
    column('name', 'name'),
    column('email', 'email'),
    column('phone', 'phone'),
    column('note', 'note', 'lines'),
    column('admin_note', 'admin_note', 'lines'),
    // only where the event counts persons; "outside the times" only when it is (audit C5)
    { ...column('persons_label', 'persons'), hideEmpty: true },
    column('status_label', 'status'),
    { ...column('outside_label', 'outside'), hideEmpty: true },
    column('source_label', 'source'),
    // language of the visitor - his e-mails and the cancel link
    column('lang_label', 'lang'),
    column('cancelled_label', 'cancelled', 'lines'),
    column('consent_label', 'consent'),
    { key: 'created_at', displayName: i18n.getValue(`${SECTION}.details_created`), type: 'date', format: 'medium' } as Core.ItemDetailsColumns,
  ];
}

/**
 * @description Fields of the filter builder (the events as a choice once they are loaded).
 * @param i18n Texts of the administration.
 * @param events Events for the choice of the event (id, name).
 */
export function createReservationFilterColumns(i18n: AdminLocalizationService, events: { id: number; name: string }[]): Core.FilterColumns[] {
  const statuses = ['confirmed', 'attended', 'no_show', 'cancelled_client', 'cancelled_admin'];
  return [
    { key: 'event_id', header: i18n.getValue(`${SECTION}.col_event`), type: 'select', options: events.map(event => ({ value: String(event.id), label: event.name })), placeholder: '', canSort: false },
    { key: 'starts_at', header: i18n.getValue(`${SECTION}.col_when`), type: 'date', placeholder: '', canSort: true },
    { key: 'name', header: i18n.getValue(`${SECTION}.col_name`), type: 'text', placeholder: '', canSort: true },
    { key: 'email', header: i18n.getValue(`${SECTION}.field_email`), type: 'text', placeholder: '', canSort: true },
    { key: 'phone', header: i18n.getValue(`${SECTION}.field_phone`), type: 'text', placeholder: '', canSort: false },
    { key: 'persons', header: i18n.getValue(`${SECTION}.col_persons`), type: 'number', placeholder: '', canSort: true },
    { key: 'status', header: i18n.getValue(`${SECTION}.col_status`), type: 'select', options: statuses.map(value => ({ value, label: i18n.getValue(`${SECTION}.status_${value}`) })), placeholder: '', canSort: true },
    { key: 'source', header: i18n.getValue(`${SECTION}.col_source`), type: 'select', options: ['public', 'admin'].map(value => ({ value, label: i18n.getValue(`${SECTION}.source_${value}`) })), placeholder: '', canSort: true },
    { key: 'created_at', header: i18n.getValue(`${SECTION}.details_created`), type: 'date', placeholder: '', canSort: true },
    ...authorshipFilterColumns(i18n),
  ];
}

/**
 * @description Display values of a reservation: the name ("Anonymizováno" after the retention),
 *   the time, the event, the contact, the state
 *   (with the warning tone of a time outside the current schedule), the source, the cancellation
 *   and the proof of the consent.
 * @param row Reservation of the API.
 * @param i18n Texts of the administration.
 */
export function withReservationLabels(row: BookingReservation, i18n: AdminLocalizationService): Record<string, unknown> {
  const outside = !!row.outside_schedule && !isCancelled(row);
  const cancelled = isCancelled(row)
    ? [formatWhen(row.cancelled_at, null, i18n.getDateLocale()), row.cancel_reason ?? ''].filter(Boolean).join('\n')
    : '';
  return {
    ...row,
    // the retention erased the personal data: the name says so instead of an empty cell
    name: row.anonymized_at ? i18n.getValue(`${SECTION}.anonymized`) : row.name,
    when_label: formatWhen(row.starts_at, row.ends_at, i18n.getDateLocale()),
    event_name: row.event?.name ?? '',
    contact_label: [row.email, row.phone].filter(Boolean).join(' · '),
    // the persons only where the event counts them (else always 1 - B22)
    persons_label: row.event?.capacity_unit === 'persons' ? String(row.persons) : '',
    status_label: i18n.getValue(`${SECTION}.status_${row.status}`) + (outside ? ` · ${i18n.getValue(`${SECTION}.outside_short`)}` : ''),
    status_tone: outside && row.status === 'confirmed' ? 'confirmed_outside' : row.status,
    source_label: i18n.getValue(`${SECTION}.source_${row.source}`),
    lang_label: (row.lang || 'cz').toUpperCase(),
    outside_label: outside ? i18n.getValue(`${SECTION}.outside_yes`) : '',
    cancelled_label: cancelled,
    consent_label: consentProofText(row['consent_at'] as string | null, row['privacy_policy'] as any, i18n, 'shared.consent_version', 'shared.consent_not_recorded', row['created_by_type'] as string | null),
  };
}
