/**
 * @file calendar.component.ts
 * @path src/app/admin/core-pages/calendar/calendar.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Calendar of the admin (core/calendar) - read only. Shows the important dates the
 *   admin already holds (coupon start / end, project deadlines, follow-ups of sales leads, expiring
 *   order-form and activation links) in a month view or as a list, and the open work of the
 *   modules (new job applicants, new inquiries, e-shop orders to process …) in the panel
 *   "Waiting for you". Every item opens its record (events: `?record=ID`) or its list filtered
 *   to the waiting records (reminders: `?preset=…`). The API (GET core/agenda) returns only what
 *   the user's permissions allow; the page itself needs no permission.
 *   The page knows no kinds of the applications: an event brings its text keys (translated by
 *   its application) and a neutral icon key (ICON_KEYS); the modules come from the registry.
 *   Layout (2026-11-28): a slim toolbar - month arrows and name (a click on the name returns to
 *   today when another month is shown), one "Filter" button with the module menu (most users
 *   look at everything together), the view switch. Overdue keeps the module colour and gets a
 *   warning icon. Own overdue events of any month are listed in "Waiting for you".
 *   Personal events: every admin adds own reminders / notes (date, optional time, title, note,
 *   done) - visible only to the owner, like the personal external links (API core/calendar-events).
 * @note The dates of the modules are read only; no external calendar is connected.
 * @dependencies
 * - DataHandler (GET core/agenda, POST / PUT / DELETE core/calendar-events), AdminLocalizationService
 *   (section `calendar`, date locale), ConfirmDialogService (delete, closing an edited form),
 *   Router (opening an item).
 * - APPS (apps.registry): the applications - order of the filter and colour (manifest `color`).
 * - RowButtonBuilderComponent: the month / list view switch.
 * - AdminModalComponent: the frame of the personal event form.
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, ElementRef, HostListener, OnInit, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { Router, RouterLink } from '@angular/router';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { DataHandler } from '../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { ConfirmDialogService } from '../../../core/services/confirm-dialog.service';
import { PageHeaderComponent } from '../../components/page-header/page-header.component';
import { RowButtonBuilderComponent } from '../../components/builders/row-button-builder/row-button-builder.component';
import { AdminModalComponent } from '../../components/admin-modal/admin-modal.component';
import { RowButton, RowButtonItems } from '../../components/builders/row-button-builder/row-button';
import { APPS } from '../../../apps/apps.registry';

/** Module of an item (colour and filter): `personal` (own events of the admin), the id of an
 *  application or `core`. */
export type AgendaModule = string;

/** Own event of the admin (only in items of the module `personal`). */
export interface PersonalEventData {
  id: number;
  /** HH:MM or null (all day). */
  time: string | null;
  note: string | null;
  done: boolean;
}

/** Form of a personal event (new or edited). */
export interface PersonalEventForm {
  id: number | null;
  date: string;
  time: string;
  title: string;
  note: string;
  is_done: boolean;
}

/** One dated item of `core/agenda`. */
export interface AgendaEvent {
  id: string;
  /** coupon_start | coupon_end | project_deadline | lead_follow_up | lead_form_expiry | activation_expiry */
  type: string;
  module: AgendaModule;
  /** YYYY-MM-DD */
  date: string;
  /** Name of the record (coupon code, project, lead, e-mail of the account). */
  subject: string;
  /** Admin page of the item (`/admin/...`, optionally with a query); null for a personal event. */
  link: string | null;
  /** danger = overdue. */
  severity: 'info' | 'warning' | 'danger';
  /** Neutral icon of the kind (ICON_KEYS, sent by its source); unknown = clock. */
  icon?: string;
  /** Personal event: its data (editable in the calendar). */
  personal?: PersonalEventData;
}

/** One open-work counter of `core/agenda`. */
export interface AgendaReminder {
  type: string;
  module: AgendaModule;
  count: number;
  /** Date of the oldest item (YYYY-MM-DD) or null. */
  since: string | null;
  link: string;
}

/** One day of the month grid. */
export interface CalendarDay {
  date: string;
  day: number;
  inMonth: boolean;
  isToday: boolean;
  isWeekend: boolean;
  events: AgendaEvent[];
}

/** Events of one day of the list view. */
export interface AgendaDayGroup {
  date: string;
  isToday: boolean;
  events: AgendaEvent[];
}

/** Modules in the order of the filter: own events, the applications, the core. */
export const AGENDA_MODULES: AgendaModule[] = ['personal', ...APPS.map(app => app.id), 'core'];

/** Colour of the items of each application (CSS variables `--mod` / `--mod-bg` of
 *  `[data-module]`; personal and core have theirs in the stylesheet). */
export const AGENDA_MODULE_STYLES: Record<string, Record<string, string>> = Object.fromEntries(
  APPS.map(app => [app.id, { '--mod': `var(--color-${app.color}-600)`, '--mod-bg': `var(--color-${app.color}-50)` }])
);

/** Chips shown in one day cell before "+N more". */
export const DAY_CELL_LIMIT = 3;

/** Icons the page draws (the same list as AgendaContext::ICONS of the API). */
export const ICON_KEYS = ['clock', 'tag', 'flag', 'phone', 'link', 'user', 'bell', 'cart', 'box', 'mail', 'shield'] as const;

/** Narrow layout - the day panel is under the grid, a chosen day scrolls to it. */
const NARROW_QUERY = '(max-width: 1100px)';

/**
 * @description Date as YYYY-MM-DD in local time (no UTC shift).
 * @param date The date.
 */
export function isoDate(date: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

/**
 * @description Local date of a YYYY-MM-DD text.
 * @param iso YYYY-MM-DD.
 */
export function parseIsoDate(iso: string): Date {
  const [y, m, d] = iso.split('-').map(Number);
  return new Date(y, m - 1, d);
}

@Component({
  selector: 'app-calendar',
  standalone: true,
  imports: [CommonModule, FormsModule, RouterLink, PageHeaderComponent, RowButtonBuilderComponent, AdminModalComponent],
  templateUrl: './calendar.component.html',
  styleUrls: ['../../shared-styles/dashboard.css', '../../shared-styles/modal.css', './calendar.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CalendarComponent implements OnInit {
  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly router = inject(Router);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);
  private readonly confirmDialog = inject(ConfirmDialogService);
  private readonly host = inject(ElementRef<HTMLElement>);

  /**
   * Modules of the filter: only those the user may see (API `modules` - tab + page permissions);
   * before the first answer only the personal events.
   */
  modules: AgendaModule[] = ['personal'];
  readonly dayLimit = DAY_CELL_LIMIT;

  /** Shown view. */
  view: 'month' | 'list' = 'month';
  /** First day of the shown month. */
  month = new Date(new Date().getFullYear(), new Date().getMonth(), 1);
  /** Today (from the API once loaded - the server's date). */
  today = isoDate(new Date());
  /** Selected day (detail panel). */
  selectedDate = this.today;
  /** Modules switched off in the filter. */
  hidden = new Set<AgendaModule>();
  /** The module menu of the Filter button is open. */
  filterOpen = false;

  loading = true;
  loadError = false;
  events: AgendaEvent[] = [];
  reminders: AgendaReminder[] = [];
  /** Own unfinished events of past days (any month) - listed in "Waiting for you". */
  overdue: AgendaEvent[] = [];

  /** Month grid (6 weeks) and the list of the shown month. */
  weeks: CalendarDay[][] = [];
  groups: AgendaDayGroup[] = [];

  /** Request counter - an older answer never overwrites a newer month. */
  private request = 0;

  /** Personal event being added / edited (modal), null = closed. */
  form: PersonalEventForm | null = null;
  /** The form was sent once (shows the missing fields). */
  formSubmitted = false;
  /** Values of the form when it was opened (closing an edited form asks first). */
  private formOrigin = '';
  saving = false;

  ngOnInit(): void {
    // OnPush: the labels follow a switch of the admin language at once.
    this.i18n.translations$.pipe(takeUntilDestroyed(this.destroyRef)).subscribe(() => this.cd.markForCheck());
    this.load();
  }

  /** @description Text of the section `calendar`. */
  t(key: string): string {
    return this.i18n.getValue(`calendar.${key}`);
  }

  /** @description Locale of the dates (admin language). */
  private get locale(): string {
    return this.i18n.getDateLocale();
  }

  /** @description "listopad 2026" → "Listopad 2026". */
  get monthLabel(): string {
    const label = this.month.toLocaleDateString(this.locale, { month: 'long', year: 'numeric' });
    return label.charAt(0).toUpperCase() + label.slice(1);
  }

  /** @description Short weekday names, Monday first. */
  get weekdays(): string[] {
    return Array.from({ length: 7 }, (_, i) => new Date(2024, 0, 1 + i).toLocaleDateString(this.locale, { weekday: 'short' }));
  }

  /** @description Range of the month grid: Monday before the 1st … 6 weeks. */
  private get range(): { from: Date; to: Date } {
    const from = new Date(this.month);
    from.setDate(1 - ((from.getDay() + 6) % 7));
    const to = new Date(from);
    to.setDate(from.getDate() + 41);
    return { from, to };
  }

  /** @description Loads the agenda of the shown month. */
  load(): void {
    const { from, to } = this.range;
    const request = ++this.request;
    this.loading = true;
    this.loadError = false;
    this.cd.markForCheck();

    this.dataHandler.get<{ today: string; modules?: AgendaModule[]; events: AgendaEvent[]; reminders: AgendaReminder[]; overdue?: AgendaEvent[] }>(`core/agenda?from=${isoDate(from)}&to=${isoDate(to)}`).subscribe({
      next: res => {
        if (request !== this.request) return;
        if (res?.today && /^\d{4}-\d{2}-\d{2}$/.test(res.today)) this.today = res.today;
        // Known modules only, in the fixed order; events of another module are never shown.
        const allowed = Array.isArray(res?.modules) ? res.modules : ['personal'];
        this.modules = AGENDA_MODULES.filter(m => m === 'personal' || allowed.includes(m));
        this.events = Array.isArray(res?.events)
          ? res.events.filter(e => this.modules.includes(e.module) && (this.isPersonal(e) || this.isSafeLink(e.link))) : [];
        this.reminders = Array.isArray(res?.reminders)
          ? res.reminders.filter(r => this.modules.includes(r.module) && this.isSafeLink(r.link)) : [];
        this.overdue = Array.isArray(res?.overdue) ? res.overdue.filter(e => this.isPersonal(e)) : [];
        this.loading = false;
        this.build();
      },
      error: () => {
        if (request !== this.request) return;
        this.loading = false;
        this.loadError = true;
        this.events = [];
        this.build();
      },
    });
  }

  /** @description Own event of the admin (no link, editable). */
  isPersonal(event: AgendaEvent): boolean {
    return event.module === 'personal' && !!event.personal;
  }

  /** @description Only links into the admin are opened (never another site). */
  private isSafeLink(link: unknown): boolean {
    return typeof link === 'string' && link.startsWith('/admin/') && !link.includes('//');
  }

  /** @description Builds the grid and the list from the events and the filter. */
  private build(): void {
    const visible = this.visibleEvents;
    const byDate = new Map<string, AgendaEvent[]>();
    for (const event of visible) {
      byDate.set(event.date, [...(byDate.get(event.date) ?? []), event]);
    }

    const { from } = this.range;
    this.weeks = Array.from({ length: 6 }, (_, w) => Array.from({ length: 7 }, (_, d) => {
      const date = new Date(from);
      date.setDate(from.getDate() + w * 7 + d);
      const iso = isoDate(date);
      return {
        date: iso, day: date.getDate(), inMonth: date.getMonth() === this.month.getMonth(),
        isToday: iso === this.today, isWeekend: d >= 5, events: byDate.get(iso) ?? [],
      };
    }));

    const monthPrefix = isoDate(this.month).slice(0, 7);
    this.groups = [...byDate.entries()]
      .filter(([date]) => date.startsWith(monthPrefix))
      .sort(([a], [b]) => a.localeCompare(b))
      .map(([date, events]) => ({ date, isToday: date === this.today, events }));
    this.cd.markForCheck();
  }

  /** @description Events of the switched-on modules. */
  get visibleEvents(): AgendaEvent[] {
    return this.events.filter(e => !this.hidden.has(e.module));
  }

  /** @description Reminders of the switched-on modules. */
  get visibleReminders(): AgendaReminder[] {
    return this.reminders.filter(r => !this.hidden.has(r.module));
  }

  /** @description Open items in total (count of the "Waiting for you" panel). */
  get reminderTotal(): number {
    return this.visibleReminders.reduce((sum, r) => sum + r.count, 0) + this.visibleOverdue.length;
  }

  /** @description Own overdue events, unless the personal module is switched off. */
  get visibleOverdue(): AgendaEvent[] {
    return this.hidden.has('personal') ? [] : this.overdue;
  }

  /** @description Number of modules switched off (badge of the Filter button). */
  get hiddenCount(): number {
    return this.modules.filter(m => this.hidden.has(m)).length;
  }

  /** @description The shown month is the month of today (otherwise the month name returns to today). */
  get isCurrentMonth(): boolean {
    const today = parseIsoDate(this.today);
    return today.getFullYear() === this.month.getFullYear() && today.getMonth() === this.month.getMonth();
  }

  /**
   * @description Icon key of an event to draw (a key the page knows, else the clock).
   * @param event The event.
   */
  iconOf(event: AgendaEvent): string {
    return (ICON_KEYS as readonly string[]).includes(event.icon ?? '') ? event.icon! : 'clock';
  }

  /** @description Events of the selected day. */
  get selectedEvents(): AgendaEvent[] {
    return this.visibleEvents.filter(e => e.date === this.selectedDate);
  }

  /** @description Switches a module of the filter on / off. */
  toggleModule(module: AgendaModule): void {
    if (this.hidden.has(module)) this.hidden.delete(module);
    else this.hidden.add(module);
    this.build();
  }

  /** @description Shows every module again (Filter menu). */
  showAllModules(): void {
    this.hidden.clear();
    this.build();
  }

  /** @description Opens / closes the module menu of the Filter button. */
  toggleFilterMenu(): void {
    this.filterOpen = !this.filterOpen;
    this.cd.markForCheck();
  }

  /**
   * @description Closes the Filter menu on a click outside it (composedPath - the clicked
   *   element may have been re-rendered meanwhile).
   * @param event Click of the document.
   */
  @HostListener('document:click', ['$event'])
  onDocumentClick(event: MouseEvent): void {
    if (!this.filterOpen) return;
    const wrap = this.host.nativeElement.querySelector('.cal-filter-wrap');
    const path = typeof event.composedPath === 'function' ? event.composedPath() : [];
    if (wrap && !path.includes(wrap) && !wrap.contains(event.target as Node)) {
      this.filterOpen = false;
      this.cd.markForCheck();
    }
  }

  /** @description Esc closes the Filter menu. */
  @HostListener('document:keydown.escape')
  onEscape(): void {
    if (this.filterOpen) {
      this.filterOpen = false;
      this.cd.markForCheck();
    }
  }

  /** @description Previous / next month. */
  shiftMonth(delta: number): void {
    this.month = new Date(this.month.getFullYear(), this.month.getMonth() + delta, 1);
    this.load();
  }

  /** @description Back to the month of today, today selected. */
  goToday(): void {
    const today = parseIsoDate(this.today);
    this.selectedDate = this.today;
    if (today.getFullYear() !== this.month.getFullYear() || today.getMonth() !== this.month.getMonth()) {
      this.month = new Date(today.getFullYear(), today.getMonth(), 1);
      this.load();
      return;
    }
    this.cd.markForCheck();
  }

  /** Stable buttons of the view switch. */
  private readonly viewButtons = new RowButtonItems();

  /** @description View switch: month / list. */
  get viewItems(): RowButton[] {
    return this.viewButtons.update([
      { value: 'month', label: this.t('view_month'), icon: 'calendar' },
      { value: 'list', label: this.t('view_list'), icon: 'list' },
    ]);
  }

  /** @description Month / list view. */
  setView(view: 'month' | 'list'): void {
    this.view = view;
    this.cd.markForCheck();
  }

  /**
   * @description Selects a day (detail panel). In the narrow layout the panel is under the grid -
   *   the page scrolls to it, so the tap shows its result.
   * @param day Day of the grid.
   */
  selectDay(day: CalendarDay): void {
    this.selectedDate = day.date;
    this.cd.markForCheck();
    if (typeof window !== 'undefined' && window.matchMedia?.(NARROW_QUERY).matches) {
      setTimeout(() => this.host.nativeElement.querySelector('.cal-panel--day')?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
    }
  }

  /**
   * @description "+N more" of a day: selects the day and shows its panel (scrolls to it when it is
   *   out of view).
   * @param day Day of the grid.
   */
  showDay(day: CalendarDay): void {
    this.selectedDate = day.date;
    this.cd.markForCheck();
    setTimeout(() => {
      const panel = this.host.nativeElement.querySelector('.cal-panel--day') as HTMLElement | null;
      const rect = panel?.getBoundingClientRect();
      if (panel && rect && (rect.top < 0 || rect.bottom > window.innerHeight)) panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
  }

  /** @description Text of an event: e.g. "Coupon XMAS ends"; a personal event = its title. */
  eventTitle(event: AgendaEvent): string {
    return this.isPersonal(event) ? event.subject : this.t(`event_${event.type}`).replace('{subject}', event.subject);
  }

  /**
   * @description Explanation of an event (detail panel / list); a personal event: time (or "all
   *   day") and its note.
   */
  eventHint(event: AgendaEvent): string {
    if (!this.isPersonal(event)) return this.t(`hint_${event.type}`);
    const when = event.personal!.time ?? this.t('all_day');
    return event.personal!.note ? `${when} · ${event.personal!.note}` : when;
  }

  /** @description Opens the form of a new personal event on a day (default: the selected day). */
  openNewEvent(date: string = this.selectedDate): void {
    this.form = { id: null, date, time: '', title: '', note: '', is_done: false };
    this.formOrigin = JSON.stringify(this.form);
    this.formSubmitted = false;
    this.cd.markForCheck();
  }

  /** @description Opens the form of an own event. */
  openEditEvent(event: AgendaEvent): void {
    if (!this.isPersonal(event)) return;
    const p = event.personal!;
    this.form = { id: p.id, date: event.date, time: p.time ?? '', title: event.subject, note: p.note ?? '', is_done: p.done };
    this.formOrigin = JSON.stringify(this.form);
    this.formSubmitted = false;
    this.cd.markForCheck();
  }

  /** @description The open form differs from its values when it was opened. */
  get formDirty(): boolean {
    return !!this.form && JSON.stringify(this.form) !== this.formOrigin;
  }

  /**
   * @description Closes the form (not while saving); with unsaved changes (Esc, a click beside the
   *   window, Cancel) asks first.
   * @returns Promise settled after the (optional) question.
   */
  async closeForm(): Promise<void> {
    if (this.saving || !this.form) return;
    if (this.formDirty) {
      const leave = await this.confirmDialog.open(this.t('discard_title'), this.t('discard_message'), { confirm: this.t('discard'), cancel: this.t('keep_editing') });
      if (!leave) return;
    }
    this.form = null;
    this.cd.markForCheck();
  }

  /** @description The form has a title and a valid date. */
  get formValid(): boolean {
    return !!this.form && this.form.title.trim() !== '' && /^\d{4}-\d{2}-\d{2}$/.test(this.form.date);
  }

  /** @description Saves the form (create / update), reloads the calendar and shows the day. */
  saveForm(): void {
    this.formSubmitted = true;
    if (!this.form || !this.formValid || this.saving) {
      this.cd.markForCheck();
      return;
    }
    const form = this.form;
    const body = { date: form.date, time: form.time || null, title: form.title.trim(), note: form.note.trim() || null, is_done: form.is_done };
    const request$ = form.id === null
      ? this.dataHandler.post<AgendaEvent>('core/calendar-events', body)
      : this.dataHandler.put<AgendaEvent>(`core/calendar-events/${form.id}`, body);
    this.saving = true;
    this.cd.markForCheck();
    request$.subscribe({
      next: () => {
        this.saving = false;
        this.form = null;
        this.selectedDate = form.date;
        this.showMonthOf(form.date);
      },
      error: () => {
        // The reason is shown by DataHandler.handleError().
        this.saving = false;
        this.cd.markForCheck();
      },
    });
  }

  /**
   * @description Marks an own event done / not done straight from the list - at once in the page
   *   (no reload of the month); a failed save puts it back (DataHandler shows the reason).
   * @param event Own event.
   */
  toggleDone(event: AgendaEvent): void {
    if (!this.isPersonal(event)) return;
    const done = !event.personal!.done;
    const apply = (value: boolean) => {
      const update = (e: AgendaEvent): AgendaEvent => e.id !== event.id ? e : {
        ...e,
        personal: { ...e.personal!, done: value },
        severity: !value && e.date < this.today ? 'danger' : 'info',
      };
      this.events = this.events.map(update);
      // done → leaves "waiting for you"; reopened in the past → comes back
      const updated = update(event);
      this.overdue = value ? this.overdue.filter(e => e.id !== event.id)
        : this.overdue.some(e => e.id === event.id) ? this.overdue.map(update)
          : updated.date < this.today ? [...this.overdue, updated].sort((a, b) => a.date.localeCompare(b.date)) : this.overdue;
      this.build();
    };
    apply(done);
    this.dataHandler.put<AgendaEvent>(`core/calendar-events/${event.personal!.id}`, { is_done: done }).subscribe({
      error: () => apply(!done),
    });
  }

  /** @description Deletes the edited event after a confirmation. */
  async deleteForm(): Promise<void> {
    if (!this.form || this.form.id === null || this.saving) return;
    const id = this.form.id;
    const confirmed = await this.confirmDialog.open(this.t('delete_title'), this.t('delete_message'), { confirm: this.t('delete'), cancel: this.t('cancel') });
    if (!confirmed) return;
    this.saving = true;
    this.cd.markForCheck();
    this.dataHandler.delete(`core/calendar-events/${id}`).subscribe({
      next: () => {
        this.saving = false;
        this.form = null;
        this.load();
      },
      error: () => {
        this.saving = false;
        this.cd.markForCheck();
      },
    });
  }

  /** @description Shows the month of a date (reloads). */
  private showMonthOf(iso: string): void {
    const date = parseIsoDate(iso);
    this.month = new Date(date.getFullYear(), date.getMonth(), 1);
    this.load();
  }

  /**
   * @description Colour variables of an application module (none for personal / core).
   * @param module Module of the item.
   */
  moduleStyle(module: AgendaModule): Record<string, string> | null {
    return AGENDA_MODULE_STYLES[module] ?? null;
  }

  /** @description Name of a module. */
  moduleLabel(module: AgendaModule): string {
    return this.t(`module_${module}`);
  }

  /** @description Long date of a day: "středa 11. listopadu". */
  dayLabel(iso: string): string {
    return parseIsoDate(iso).toLocaleDateString(this.locale, { weekday: 'long', day: 'numeric', month: 'long' });
  }

  /** @description Short date: "11. 11. 2026". */
  shortDate(iso: string): string {
    return parseIsoDate(iso).toLocaleDateString(this.locale, { day: 'numeric', month: 'numeric', year: 'numeric' });
  }

  /** @description Days since a date (0 = today). */
  daysSince(iso: string | null): number {
    if (!iso) return 0;
    return Math.max(0, Math.round((parseIsoDate(this.today).getTime() - parseIsoDate(iso).getTime()) / 86_400_000));
  }

  /** @description "oldest today" / "oldest yesterday" / "oldest 3 days ago". */
  sinceLabel(reminder: AgendaReminder): string {
    if (!reminder.since) return '';
    const days = this.daysSince(reminder.since);
    if (days === 0) return this.t('since_today');
    if (days === 1) return this.t('since_yesterday');
    return this.t('since_days').replace('{days}', String(days));
  }

  /**
   * @description Path and query of an item link for routerLink.
   * @param link `/admin/...?...`
   */
  linkPath(link: string): string {
    return link.split('?')[0];
  }

  /** @description Query of an item link (`open_project=5` → { open_project: '5' }). */
  linkQuery(link: string): Record<string, string> | null {
    const query = link.split('?')[1];
    return query ? Object.fromEntries(new URLSearchParams(query).entries()) : null;
  }

  /** @description Back to the month of today when another month is shown (click on the month name). */
  monthNameClick(): void {
    if (!this.isCurrentMonth) this.goToday();
  }

  /** @description Opens the admin page of an item. */
  open(link: string): void {
    if (this.isSafeLink(link)) this.router.navigateByUrl(link);
  }
}
