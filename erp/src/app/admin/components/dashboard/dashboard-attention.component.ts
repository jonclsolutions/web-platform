/**
 * @file dashboard-attention.component.ts
 * @path src/app/admin/components/dashboard/dashboard-attention.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description "Vyžaduje pozornost" of a module dashboard: the matters someone has to act on now
 *   (API core/dashboard/attention - security events to review, expiring activations, problems of
 *   the system status, applications with errors …), each a link to exactly those records; red /
 *   amber / grey by severity, the most serious first. On the dashboard it is one small button
 *   (coloured by the most serious item, with the number of items) that opens a popup with the
 *   items - the header stays short; a click on an item opens its list and closes the popup.
 *   Nothing to do = a calm "Vše v pořádku" instead of the button. The API returns only what the
 *   user may open, so nothing is filtered here.
 * @usage `<app-dashboard-attention module="core" section="core-dashboard" [reload]="reloadKey">`
 *   - the label of an item is `<section>.attention_<key>` (else `dashboard.attention_<key>`); a new `reload` loads the items again
 *   quietly (the shown ones stay until the answer, also in an open popup).
 * @dependencies DataHandler (getInBackground - a failure shows no dialog), AdminLocalizationService,
 *   RouterLink, AdminIconComponent, AdminModalComponent (the popup), dashboard.models.
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, Input, OnChanges, SimpleChanges, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { Subscription } from 'rxjs';

import { DataHandler } from '../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { AdminIconComponent } from '../admin-icon/admin-icon.component';
import { AdminModalComponent } from '../admin-modal/admin-modal.component';
import { AttentionItem, DASHBOARD_TEXTS, linkParts } from './dashboard.models';

/** @description Order of the severities (the most serious first). */
const SEVERITY_ORDER: Record<AttentionItem['severity'], number> = { danger: 0, warning: 1, info: 2 };

@Component({
  selector: 'app-dashboard-attention',
  standalone: true,
  imports: [RouterLink, AdminIconComponent, AdminModalComponent],
  templateUrl: './dashboard-attention.component.html',
  styleUrls: ['./dashboard-attention.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DashboardAttentionComponent implements OnChanges {
  /** Module of the dashboard ('core' or an application id). */
  @Input({ required: true }) module!: string;
  /** Translation section of the dashboard (`attention_<key>`). */
  @Input({ required: true }) section!: string;
  /** Change = load again (the refresh of the dashboard, its minute timer). */
  @Input() reload = 0;

  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly destroyRef = inject(DestroyRef);

  /** Items, the most serious first (null = not loaded yet). */
  items: AttentionItem[] | null = null;
  /** The last request failed (the old items stay shown). */
  failed = false;
  /** The popup with the items is open. */
  open = false;
  /** The request in flight (a newer one replaces it). */
  private request: Subscription | null = null;

  constructor() {
    this.i18n.translations$.pipe(takeUntilDestroyed()).subscribe(() => this.cd.markForCheck());
  }

  /**
   * @description Loads the items for the module and on every new `reload` (not for another
   *   label section).
   * @param changes Changed inputs.
   */
  ngOnChanges(changes: SimpleChanges): void {
    if (changes['module'] || changes['reload']) this.load();
  }

  /** @description Loads the items (quietly - a failure keeps the shown ones). */
  load(): void {
    this.request?.unsubscribe();
    this.request = this.dataHandler.getInBackground<{ items: AttentionItem[] }>(`core/dashboard/attention?module=${encodeURIComponent(this.module)}`)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: data => {
          this.items = [...(data?.items ?? [])].sort((a, b) => SEVERITY_ORDER[a.severity] - SEVERITY_ORDER[b.severity]);
          this.failed = false;
          this.cd.markForCheck();
        },
        error: () => {
          this.failed = true;
          this.cd.markForCheck();
        },
      });
  }

  /** @description The most serious severity of the items - the colour of the button (none = grey). */
  get topSeverity(): AttentionItem['severity'] | 'none' {
    return this.items?.[0]?.severity ?? 'none';
  }

  /** @description Name of the button for screen readers ("Vyžaduje pozornost: 2"). */
  get buttonLabel(): string {
    return this.items ? `${this.t('attention_title')}: ${this.items.length}` : this.t('attention_title');
  }

  /** @description Opens the popup with the items. */
  openPopup(): void {
    this.open = true;
    this.cd.markForCheck();
  }

  /** @description Closes the popup (the close button, Escape, the backdrop, a click on an item). */
  closePopup(): void {
    this.open = false;
    this.cd.markForCheck();
  }

  /** @description Text shared by the dashboards. */
  t(key: string): string {
    return this.i18n.getValue(`${DASHBOARD_TEXTS}.${key}`);
  }

  /**
   * @description Label of an item (`<section>.attention_<key>`, else the shared one - e.g. the
   *   errors of the log every application has).
   */
  label(item: AttentionItem): string {
    return this.i18n.findValue(`${this.section}.attention_${item.key}`) ?? this.i18n.getValue(`${DASHBOARD_TEXTS}.attention_${item.key}`);
  }

  /** @description Path of the link of an item. */
  path(item: AttentionItem): string {
    return linkParts(item.link).path;
  }

  /** @description Query of the link of an item (its list preset). */
  query(item: AttentionItem): Record<string, string> | null {
    return linkParts(item.link).query;
  }
}
