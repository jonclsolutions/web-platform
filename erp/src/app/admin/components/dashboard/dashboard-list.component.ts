/**
 * @file dashboard-list.component.ts
 * @path src/app/admin/components/dashboard/dashboard-list.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A card with a short list of records of a module dashboard (today's reservations,
 *   the latest orders …) in the look of the latest actions: the title with the link to the whole
 *   list, then the rows - an optional lead on the left (a time), the title, a text and a meta
 *   line, an optional badge (a state) and an aside on the right (an amount); every row opens its
 *   record. The columns of all rows are aligned (one grid for the whole list). Skeleton before the first answer, an empty and an error text.
 * @usage `<app-dashboard-list [title]="…" [rows]="rows" [emptyText]="…" [allLabel]="…" allLink="/admin/shop/orders">`
 *   - `rows` null = still loading; the module builds the rows (texts already translated).
 * @dependencies RouterLink.
 */

import { ChangeDetectionStrategy, Component, Input } from '@angular/core';
import { RouterLink } from '@angular/router';

/** @description One row of the list. */
export interface DashboardListRow {
  /** Identity of the row (track). */
  id: string | number;
  /** Left column, e.g. the time of a reservation (optional). */
  lead?: string;
  /** Main text of the row. */
  title: string;
  /** Second line (optional). */
  text?: string;
  /** Third, dimmed line (optional). */
  meta?: string;
  /** Right column, e.g. an amount (optional). */
  aside?: string;
  /** A state shown as a badge; `tone` colours it (optional). */
  badge?: { label: string; tone: 'neutral' | 'good' | 'warn' | 'bad' };
  /** Admin page the row opens. */
  link: string;
  /** Query of the link (e.g. `{ record: 12 }`). */
  query?: Record<string, string | number>;
  /** Tooltip of the row (optional). */
  tooltip?: string;
}

@Component({
  selector: 'app-dashboard-list',
  standalone: true,
  imports: [RouterLink],
  templateUrl: './dashboard-list.component.html',
  styleUrls: ['./dashboard-list.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DashboardListComponent {
  /** Title of the card. */
  @Input({ required: true }) title!: string;
  /** Rows (null = loading). */
  @Input() rows: DashboardListRow[] | null = null;
  /** Text without a row. */
  @Input() emptyText = '';
  /** The last load failed (an error text instead of the skeleton). */
  @Input() failed = false;
  /** Text of the error. */
  @Input() errorText = '';
  /** Label of the link to the whole list (none = no link). */
  @Input() allLabel: string | null = null;
  /** The whole list. */
  @Input() allLink: string | null = null;
  /** Query of the link to the whole list. */
  @Input() allQuery: Record<string, string> | null = null;

  /**
   * @description Some row has a lead - then every row gets the lead column and the columns of all
   *   rows line up (the times of different widths, e.g. "9:00 AM–10:00 AM" / "11:00 AM–12:00 PM").
   */
  get hasLead(): boolean {
    return !!this.rows?.some(row => row.lead);
  }
}
