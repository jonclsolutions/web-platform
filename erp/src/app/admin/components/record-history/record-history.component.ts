/**
 * @file record-history.component.ts
 * @path src/app/admin/components/record-history/record-history.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The history of a record (issue #82) - a popup like the history of a work item in
 *   Azure DevOps: the changes newest first, each with its time, who did it, what happened (created,
 *   changed, deleted, restored, anonymised), which part of the record (a variant, an item, an
 *   attachment…) and the changed fields "old → new". The first values of a creation are folded,
 *   a long value is shortened with "Zobrazit celé"; an entry of a bulk action says how many
 *   records of its kind it changed and an entry links its rows of the audit log (`?request=…`, in a
 *   new tab - an unsaved form under it stays; `rel="opener"` so the tab gets the account of this
 *   tab - its sessionStorage slot, audit 2nd round #21) when that action wrote one and the user may
 *   open that log. Older entries load with "Načíst starší"; a failed load shows its own error with
 *   "Zkusit znovu" (no global dialog). A reference shows the name of the record (its id in the
 *   tooltip), a choice of a part its name (`value_<type>_<field>_<value>` of the section).
 * @note Audit 2026-12-03: #2 log link only with a log row, #4 new tab, #5 values of parts, #6 names
 *   of references, #7 quiet load, #14 numbers and sizes, #15 empty values, #16 screen readers.
 * @usage `<app-record-history [type]="'shop_order'" [recordId]="5" [fieldLabels]="…" (closed)="…" />`
 *   (RecordAuthorshipComponent opens it).
 * @note Opens over the popup of the record (level `prompt`). The API answers only what the user
 *   may see of the record (the rule of its detail).
 * @dependencies
 * - DataHandler: `GET core/record-history/{type}/{id}` (page + meta).
 * - AdminModulesService, apps.registry: the address of the audit log of the record's module.
 * - AdminModalComponent, RouterLink; record-history.ts (texts, values, names).
 */
import { ChangeDetectionStrategy, ChangeDetectorRef, Component, EventEmitter, Input, OnInit, Output, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { AdminModalComponent } from '../admin-modal/admin-modal.component';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { DataHandler } from '../../../core/services/data-handler.service';
import { AdminModulesService } from '../../admin-modules.service';
import { AdminModule } from '../../admin-navigation.config';
import { appById } from '../../../apps/apps.registry';
import {
  FieldOptions, LONG_VALUE_LENGTH, RECORD_HISTORY_SECTION, RecordHistoryChange, RecordHistoryEntry, RecordHistoryMeta,
  actorLabel, historyFieldLabel, historyText, historyTime, historyTypeLabel, historyValue, isEmptyHistoryValue,
} from './record-history';

/** Entries per page. */
const PER_PAGE = 50;

/** Query parameter of the audit log page with the id of a request (AuditLogPageComponent). */
export const LOG_REQUEST_PARAM = 'request';

@Component({
  selector: 'app-record-history',
  standalone: true,
  imports: [AdminModalComponent, RouterLink],
  templateUrl: './record-history.component.html',
  styleUrls: ['../../shared-styles/modal.css', './record-history.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class RecordHistoryComponent implements OnInit {
  /** History type of the record (`history_type` of its API answer). */
  @Input({ required: true }) type!: string;
  /** Id of the record. */
  @Input({ required: true }) recordId!: number | string;
  /** Name of the record under the title ('' = none). */
  @Input() subheading = '';
  /** Labels of the record's fields on its page (field → label). */
  @Input() fieldLabels: Record<string, string> = {};
  /** Choices of its select fields (field → options) - values by their labels. */
  @Input() fieldOptions: FieldOptions = {};
  /** The user closed the popup. */
  @Output() closed = new EventEmitter<void>();

  readonly i18n = inject(AdminLocalizationService);
  private readonly dataHandler = inject(DataHandler);
  private readonly modules = inject(AdminModulesService);
  private readonly cd = inject(ChangeDetectorRef);

  /** Loaded entries, newest first. */
  entries: RecordHistoryEntry[] = [];
  /** Meta of the last loaded page. */
  meta: RecordHistoryMeta | null = null;
  loading = false;
  failed = false;
  /** Page the last (failed) load asked for - "Zkusit znovu". */
  private requestedPage = 1;
  /** Entries whose first values (a creation) are unfolded. */
  readonly openEntries = new Set<number>();
  /** Long values shown whole (`<entry id>:<field>:<old|new>`). */
  readonly wholeValues = new Set<string>();

  ngOnInit(): void {
    this.load(1);
  }

  /**
   * @description Text of the section `record-history`.
   * @param key Key in the section.
   */
  text(key: string): string {
    return this.i18n.getValue(`${RECORD_HISTORY_SECTION}.${key}`);
  }

  /**
   * @description Loads a page of the history (page 1 replaces, a later one is added below).
   * @param page Page number.
   */
  load(page: number): void {
    this.loading = true;
    this.failed = false;
    this.requestedPage = page;
    this.cd.markForCheck();
    const url = `core/record-history/${encodeURIComponent(this.type)}/${encodeURIComponent(String(this.recordId))}?page=${page}&per_page=${PER_PAGE}`;
    this.dataHandler.getWithMetaQuietly<RecordHistoryEntry[], RecordHistoryMeta>(url).subscribe({
      next: answer => {
        const rows = Array.isArray(answer?.data) ? answer.data : [];
        this.entries = page === 1 ? rows : [...this.entries, ...rows];
        this.meta = answer?.meta ?? null;
        this.loading = false;
        this.cd.markForCheck();
      },
      error: () => {
        this.loading = false;
        this.failed = true;
        this.cd.markForCheck();
      },
    });
  }

  /** @description "Zkusit znovu" after a failed load - the same page again. */
  retry(): void {
    this.load(this.requestedPage);
  }

  /** @description More (older) entries to load. */
  get hasMore(): boolean {
    return !!this.meta && this.meta.current_page < this.meta.last_page;
  }

  /** @description "Načíst starší" - the next page. */
  loadMore(): void {
    if (this.meta && this.hasMore && !this.loading) this.load(this.meta.current_page + 1);
  }

  /**
   * @description Address of the audit log of the record's module when the user may open it.
   * @returns `/admin/<module>/<logs page>` or null.
   */
  get logUrl(): string | null {
    const module = this.meta?.log_app;
    if (!module) return null;
    const page = module === 'core' ? 'logs' : appById(module)?.logsPage;
    return page ? this.modules.pageUrl(module as AdminModule, page) : null;
  }

  /**
   * @description Query of the link of an entry to its rows of the log.
   * @param entry The entry.
   */
  logQuery(entry: RecordHistoryEntry): Record<string, string> {
    return { [LOG_REQUEST_PARAM]: entry.request_id ?? '' };
  }

  /** @description Time of an entry. */
  timeOf(entry: RecordHistoryEntry): string {
    return historyTime(entry.at, this.i18n);
  }

  /** @description Who made the change. */
  actorOf(entry: RecordHistoryEntry): string {
    return actorLabel(entry.actor?.type, entry.actor?.label, this.i18n);
  }

  /** @description What happened (created, changed …). */
  eventOf(entry: RecordHistoryEntry): string {
    return historyText(this.i18n, `event_${entry.event}`) ?? entry.event;
  }

  /**
   * @description The part of the record the entry is about ("Varianta: M"), null for the record
   *   itself.
   * @param entry The entry.
   */
  partOf(entry: RecordHistoryEntry): string | null {
    if (entry.record.own) return null;
    return `${historyTypeLabel(entry.record.type, this.i18n)}: ${entry.record.label || '#' + entry.record.id}`;
  }

  /**
   * @description Name of a changed field.
   * @param change The change.
   * @param entry Its entry (own fields of the record get the labels of the page).
   */
  fieldOf(change: RecordHistoryChange, entry: RecordHistoryEntry): string {
    return historyFieldLabel(change.field, this.i18n, entry.record.own ? this.fieldLabels : undefined);
  }

  /**
   * @description Readable old / new value of a change.
   * @param change The change.
   * @param side `old` | `new`.
   * @param entry Its entry (own fields: choices of the page).
   */
  valueOf(change: RecordHistoryChange, side: 'old' | 'new', entry: RecordHistoryEntry): string {
    const reference = change[`${side}_label`];
    if (reference) return reference;
    const value = change[side];
    if (!entry.record.own && (typeof value === 'string' || typeof value === 'number')) {
      const choice = historyText(this.i18n, `value_${entry.record.type}_${change.field}_${value}`);
      if (choice) return choice;
    }
    const options = entry.record.own ? this.fieldOptions[change.field] : undefined;
    return historyValue(value, this.i18n, options, change.field);
  }

  /**
   * @description Tooltip of a value: the id of the record a reference points to.
   * @param change The change.
   * @param side `old` | `new`.
   * @returns `#<id>` or null.
   */
  referenceOf(change: RecordHistoryChange, side: 'old' | 'new'): string | null {
    return change[`${side}_label`] ? `#${change[side]}` : null;
  }

  /**
   * @description The value is empty - "null" in italics, not crossed out (also a field left empty
   *   at the creation, 2026-12-03).
   * @param change The change.
   * @param side `old` | `new`.
   */
  isEmpty(change: RecordHistoryChange, side: 'old' | 'new'): boolean {
    return isEmptyHistoryValue(change[side]);
  }

  /** @description The value is long - shortened until "Zobrazit celé". */
  isLong(value: string): boolean {
    return value.length > LONG_VALUE_LENGTH;
  }

  /** @description Key of a value for "Zobrazit celé". */
  valueKey(entry: RecordHistoryEntry, change: RecordHistoryChange, side: 'old' | 'new'): string {
    return `${entry.id}:${change.field}:${side}`;
  }

  /**
   * @description The value as shown: shortened when long and not unfolded.
   * @param value Readable value.
   * @param key Its key (valueKey()).
   */
  shown(value: string, key: string): string {
    return this.isLong(value) && !this.wholeValues.has(key) ? value.slice(0, LONG_VALUE_LENGTH) + '…' : value;
  }

  /** @description "Zobrazit celé" / "Sbalit" of a long value. */
  toggleValue(key: string): void {
    if (this.wholeValues.has(key)) this.wholeValues.delete(key); else this.wholeValues.add(key);
    this.cd.markForCheck();
  }

  /** @description The first values of a creation are folded until opened. */
  isFolded(entry: RecordHistoryEntry): boolean {
    return entry.event === 'created' && entry.changes.length > 0 && !this.openEntries.has(entry.id);
  }

  /** @description Unfolds / folds the first values of a creation. */
  toggleEntry(entry: RecordHistoryEntry): void {
    if (this.openEntries.has(entry.id)) this.openEntries.delete(entry.id); else this.openEntries.add(entry.id);
    this.cd.markForCheck();
  }

  /**
   * @description Text "Hromadná akce: n záznamy / záznamů" - the plural form of the admin language
   *   (`batch_<few|other>`, audit 2026-12-03 2nd round #23).
   */
  batchOf(entry: RecordHistoryEntry): string {
    const form = new Intl.PluralRules(this.i18n.getDateLocale()).select(entry.batch_size);
    const text = historyText(this.i18n, `batch_${form}`) ?? this.text('batch_other');
    return text.replace('{count}', String(entry.batch_size));
  }

  /** @description Text "Počáteční hodnoty (n)". */
  initialValuesOf(entry: RecordHistoryEntry): string {
    return this.text('initial_values').replace('{count}', String(entry.changes.length));
  }
}
