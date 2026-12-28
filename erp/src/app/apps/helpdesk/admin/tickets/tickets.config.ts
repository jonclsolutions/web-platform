/**
 * @file tickets.config.ts
 * @path src/app/apps/helpdesk/admin/tickets/tickets.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Configuration of the page Hlášení (/admin/helpdesk/tickets): the views, the row button,
 *   the toolbar, the columns, the export, the filters (TicketController::filterFields() of the API)
 *   and the display values of a row.
 * @dependencies AdminLocalizationService, helpdesk.models.
 */

import * as Core from '../../../../shared/imports/core-providers';
import type { BadgeTones } from '../../../../admin/components/builders/badge-tones';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { HelpdeskTicket, TICKET_IMPACTS, TICKET_PRIORITIES, TICKET_STATUSES, TICKET_TYPES } from '../helpdesk.models';

const SECTION = 'helpdesk-tickets';

/** Views of the list (`preset` of the API; all = none). */
export const TICKET_VIEWS = ['open', 'resolved', 'all'] as const;
export type TicketView = typeof TICKET_VIEWS[number];

/** Colours of the states, the priorities and the impacts. */
export const STATUS_TONES: BadgeTones = { new: 'danger', in_progress: 'info', waiting: 'warning', resolved: 'success' };
export const IMPACT_TONES: BadgeTones = { blocked: 'danger', limited: 'warning', minor: 'neutral' };

/**
 * @description Row button: the detail.
 * @param i18n Texts of the administration.
 */
export function createTicketButtons(i18n: AdminLocalizationService): Core.TableButtons[] {
  return [{ display_name: '', header_name: i18n.getValue(`${SECTION}.btn_open`), isActive: true, type: 'info_button', action: 'details', icon: 'search' }];
}

/**
 * @description Toolbar: the filters and the export.
 * @param i18n Texts of the administration.
 */
export function createTicketToolbarButtons(i18n: AdminLocalizationService): Core.Button[] {
  return [
    { action: 'toggleFilters', label: i18n.getValue(`${SECTION}.toolbar_filters`), icon: '', class: 'btn-filter', isActive: false },
    { action: 'exportActiveTable', label: i18n.getValue(`${SECTION}.toolbar_export`), icon: '', class: 'btn-export', showIf: true },
  ];
}

/**
 * @description Columns of the list.
 * @param i18n Texts of the administration.
 */
export function createTicketColumns(i18n: AdminLocalizationService): Core.ColumnDefinition[] {
  const header = (key: string) => i18n.getValue(`${SECTION}.${key}`);
  return [
    { key: 'number', header: header('col_number'), type: 'text', width: 'fit' },
    { key: 'summary', header: header('col_summary'), type: 'text', primary: true },
    { key: 'project_label', header: header('col_project'), type: 'text' },
    { key: 'status_label', header: header('col_status'), type: 'text', tones: STATUS_TONES, toneKey: 'status' },
    { key: 'type_label', header: header('col_type'), type: 'text' },
    { key: 'impact_label', header: header('col_impact'), type: 'text', tones: IMPACT_TONES, toneKey: 'impact' },
    { key: 'priority_label', header: header('col_priority'), type: 'text' },
    { key: 'created_at', header: header('col_created'), type: 'date', format: 'short', mobile: 'meta' },
  ];
}

/**
 * @description Values of the export of the list.
 * @param i18n Texts of the administration.
 */
export function createTicketDetailsColumns(i18n: AdminLocalizationService): Core.ItemDetailsColumns[] {
  const column = (key: string, label: string, type = 'text', format?: string): Core.ItemDetailsColumns => ({ key, displayName: i18n.getValue(`${SECTION}.${label}`), type, format } as Core.ItemDetailsColumns);
  return [
    column('number', 'col_number'), column('project_label', 'col_project'), column('client', 'col_client'), column('status_label', 'col_status'), column('type_label', 'col_type'),
    column('impact_label', 'col_impact'), column('priority_label', 'col_priority'), column('summary', 'col_summary'), column('reporter_name', 'col_reporter'),
    column('reporter_email', 'col_email'), column('created_at', 'col_created', 'date', 'medium'), column('resolved_at', 'col_resolved', 'date', 'medium'),
  ];
}

/**
 * @description Fields of the filter builder.
 * @param i18n Texts of the administration.
 */
export function createTicketFilterColumns(i18n: AdminLocalizationService): Core.FilterColumns[] {
  const text = (key: string, label: string): Core.FilterColumns => ({ key, header: i18n.getValue(`${SECTION}.${label}`), type: 'text', placeholder: '', canSort: true });
  const select = (key: string, values: readonly string[]): Core.FilterColumns => ({
    key, header: i18n.getValue(`${SECTION}.col_${key}`), type: 'select', placeholder: '', canSort: true,
    options: values.map(value => ({ value, label: i18n.getValue(`${SECTION}.${key}_${value}`) })),
  });
  return [
    text('number', 'col_number'), select('status', TICKET_STATUSES), select('type', TICKET_TYPES), select('impact', TICKET_IMPACTS), select('priority', TICKET_PRIORITIES),
    text('reporter_name', 'col_reporter'), text('reporter_email', 'col_email'),
    { key: 'created_at', header: i18n.getValue(`${SECTION}.col_created`), type: 'date', placeholder: '', canSort: true },
  ];
}

/**
 * @description Display values of a row; a report without a project is a general question.
 * @param ticket Report of the API.
 * @param i18n Texts of the administration.
 */
export function withTicketLabels<T extends Partial<HelpdeskTicket>>(ticket: T, i18n: AdminLocalizationService): T & Record<'project_label' | 'status_label' | 'type_label' | 'impact_label' | 'priority_label', string> {
  const value = (key: string) => i18n.getValue(`${SECTION}.${key}`);
  return {
    ...ticket,
    project_label: ticket.project_name ?? value('general'),
    status_label: value(`status_${ticket.status}`),
    type_label: value(`type_${ticket.type}`),
    impact_label: ticket.impact ? value(`impact_${ticket.impact}`) : '',
    priority_label: value(`priority_${ticket.priority}`),
  };
}
