/**
 * @file status-history-grid.component.ts
 * @path src/app/admin/components/status-history-grid/status-history-grid.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The history of a status page as a grid: one row per day (the oldest first, today
 *   last) × 24 local hours, the colour of a cell = the worst result of the hour, the legend under it.
 *   Hours with a run are buttons - a click (or Enter) selects the hour (`hourSelected`, the page
 *   lists its runs); the selected hour is outlined. Shared by Core → Stav systému and the servers
 *   of JS Servery.
 * @note Keyboard: one cell is in the tab order (roving focus - the cell the keyboard is on, else
 *   the selected hour, else the newest hour with a run); the arrows move between the hours with a
 *   run (left / right), to the same hour of the nearest day with a run (up / down), Home / End.
 * @note Texts of the section `system-status` of the admin i18n (history_day, history_cell,
 *   history_keys, legend, status_*). The grid follows the minute given in `now` (the page ticks).
 * @dependencies AdminLocalizationService, system-status.models (historyGrid, fillPlaceholders),
 *   admin/shared-styles/status.css.
 */

import { ChangeDetectionStrategy, Component, computed, inject, input, output, signal } from '@angular/core';
import { DatePipe } from '@angular/common';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { HistoryCell, HistoryDay, SystemHistoryHour, fillPlaceholders, historyGrid } from '../../core-pages/system-status/system-status.models';

/** Fallback of the i18n service for a missing text. */
const MISSING_TEXT = 'Cannot load text';

@Component({
  selector: 'app-status-history-grid',
  standalone: true,
  templateUrl: './status-history-grid.component.html',
  styleUrls: ['../../shared-styles/status.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class StatusHistoryGridComponent {
  /** Hours labelled above the grid. */
  static readonly HOUR_LABELS: readonly number[] = [0, 6, 12, 18];

  private readonly i18n = inject(AdminLocalizationService);

  /** Hours of the API (start in UTC, worst state, number of runs, the run opened by a click). */
  readonly history = input.required<readonly SystemHistoryHour[]>();
  /** Number of days (rows). */
  readonly days = input.required<number>();
  /** Current time (ms) - the page passes the end of the current minute. */
  readonly now = input<number>(Date.now());
  /** Start (ms) of the selected hour, null = none. */
  readonly selected = input<number | null>(null);
  /** Accessible caption of the table (the heading of the section). */
  readonly caption = input<string>('');
  /** An hour with a run was chosen (click, Enter, space). */
  readonly hourSelected = output<HistoryCell>();

  /** Hour (start in ms) of the cell the keyboard is on (null = the default cell). */
  readonly focusedHour = signal<number | null>(null);

  /** The grid (days × hours). */
  readonly grid = computed<HistoryDay[]>(() => historyGrid(this.history(), new Date(this.now()), this.days()));
  /** The one cell in the tab order (see the class note). */
  readonly activeHour = computed<number | null>(() => {
    const cells = this.grid().flatMap(day => day.cells).filter(cell => cell.runId !== null).map(cell => cell.start.getTime());
    for (const wanted of [this.focusedHour(), this.selected()]) {
      if (wanted !== null && cells.includes(wanted)) return wanted;
    }
    return cells.length ? cells[cells.length - 1] : null;
  });

  readonly hourLabels = StatusHistoryGridComponent.HOUR_LABELS;
  /** States of the legend - `silent` (no report although expected, JS Servery) only when the grid shows one. */
  readonly legend = computed<readonly HistoryCell['status'][]>(() => {
    const silent = this.grid().some(day => day.cells.some(cell => cell.status === 'silent'));
    return silent ? ['ok', 'warn', 'fail', 'silent', 'none'] : ['ok', 'warn', 'fail', 'none'];
  });
  readonly hours = Array.from({ length: 24 }, (_, hour) => hour);

  /**
   * @description A cell with a run was chosen.
   * @param cell The hour.
   */
  choose(cell: HistoryCell): void {
    this.focusedHour.set(cell.start.getTime());
    this.hourSelected.emit(cell);
  }

  /**
   * @description Arrow keys in the grid (see the class note). Enter and space open the hour (the
   *   cells are buttons).
   * @param event Key pressed on a cell.
   */
  onKey(event: KeyboardEvent): void {
    const from = Number((event.target as HTMLElement | null)?.dataset?.['hour']);
    const days = this.grid().map(day => day.cells.filter(cell => cell.runId !== null).map(cell => cell.start.getTime()));
    const all = days.flat();
    const index = all.indexOf(from);
    if (index < 0) return;

    let target: number | undefined;
    if (event.key === 'ArrowLeft') target = all[index - 1];
    else if (event.key === 'ArrowRight') target = all[index + 1];
    else if (event.key === 'Home') target = all[0];
    else if (event.key === 'End') target = all[all.length - 1];
    else if (event.key === 'ArrowUp' || event.key === 'ArrowDown') {
      const step = event.key === 'ArrowUp' ? -1 : 1;
      const hour = new Date(from).getHours();
      const row = days.findIndex(cells => cells.includes(from));
      for (let day = row + step; day >= 0 && day < days.length && target === undefined; day += step) {
        target = days[day].find(start => new Date(start).getHours() === hour);
      }
    } else {
      return;
    }
    event.preventDefault();
    if (target === undefined) return;
    this.focusedHour.set(target);
    (event.currentTarget as HTMLElement).querySelector<HTMLElement>(`[data-hour="${target}"]`)?.focus();
  }

  /**
   * @description Focus order of a cell with a run (see the class note).
   * @param cell Cell.
   */
  cellTabIndex(cell: HistoryCell): number {
    return cell.start.getTime() === this.activeHour() ? 0 : -1;
  }

  /**
   * @description The cell is the selected hour.
   * @param cell Cell.
   */
  isSelected(cell: HistoryCell): boolean {
    return this.selected() === cell.start.getTime();
  }

  /**
   * @description Accessible name / tooltip of a cell ("1. 12. 16:00–17:00: Chyba, kontrol: 3").
   * @param cell Cell.
   */
  cellLabel(cell: HistoryCell): string {
    const start = cell.hour ?? cell.start;
    const range = `${this.format(start, 'd. M. HH:mm')}–${this.format(new Date(start.getTime() + 3_600_000), 'HH:mm')}`;
    return fillPlaceholders(this.text('history_cell') ?? '', { time: range, status: this.statusLabel(cell.status), runs: cell.runs }, this.i18n.getDateLocale());
  }

  /**
   * @description Label of a day (short weekday and date).
   * @param date Midnight of the day.
   */
  dayLabel(date: Date): string {
    return this.format(date, 'EEE d. M.');
  }

  /**
   * @description Name of a state.
   * @param status State of a cell.
   */
  statusLabel(status: HistoryCell['status']): string {
    return this.text(`status_${status}`) ?? status;
  }

  /**
   * @description One text of the section `system-status`, null when it has none.
   * @param key Key inside the section.
   */
  text(key: string): string | null {
    const value = this.i18n.getValue(`system-status.${key}`);
    return value && value !== MISSING_TEXT ? value : null;
  }

  /**
   * @description A date in the locale of the admin language.
   * @param value Date.
   * @param pattern DatePipe pattern.
   */
  private format(value: Date, pattern: string): string {
    return String(new DatePipe(this.i18n.getDateLocale()).transform(value, pattern));
  }
}
