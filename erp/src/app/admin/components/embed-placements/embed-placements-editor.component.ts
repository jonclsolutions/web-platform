/**
 * @file embed-placements-editor.component.ts
 * @path src/app/admin/components/embed-placements/embed-placements-editor.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Parts of other applications placed at the end of the pages of a host application
 *   (e.g. the reservation form on the home page of the website - EmbedRegistry of the API): for
 *   each page its parts in order (up / down / remove) and a choice of a part to add. Every change
 *   is saved at once (the whole list - PUT embeds/{module}); a failed save puts the last saved
 *   list back with a message. A part no longer offered (an event archived, an application off)
 *   is marked and may be removed - the page does not show it.
 * @usage <app-embed-placements-editor module="web" /> (a tab of the texts of the host)
 * @dependencies DataHandler, AdminLocalizationService (section `embed-placements`, the language of
 *   the labels)
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, Input, OnInit, inject } from '@angular/core';
import { DataHandler } from '../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { EmbedItemInfo, EmbedPageInfo, EmbedPlacement, EmbedPlacementsResponse } from './embed-placements.models';

/** Most parts on one page (API EmbedRegistry::MAX_PER_PAGE). */
export const EMBEDS_PER_PAGE = 10;

/** A placed part as shown in a page. */
export interface PlacedRow {
  embed: string;
  label: string;
  gone: boolean;
}

@Component({
  selector: 'app-embed-placements-editor',
  standalone: true,
  templateUrl: './embed-placements-editor.component.html',
  styleUrls: ['./embed-placements-editor.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class EmbedPlacementsEditorComponent implements OnInit {
  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly cd = inject(ChangeDetectorRef);

  /** Host application id (`web`). */
  @Input({ required: true }) module = '';

  pages: EmbedPageInfo[] | null = null;
  items: EmbedItemInfo[] = [];
  placements: EmbedPlacement[] = [];
  canUpdate = false;
  failed = false;
  saving = false;
  saveFailed = false;
  /** Chosen part to add, per page. */
  readonly choice: Record<string, string> = {};

  readonly perPage = EMBEDS_PER_PAGE;

  get strings(): any {
    return this.i18n.getMergedSection('embed-placements') ?? {};
  }

  ngOnInit(): void {
    this.load();
  }

  /** @description Loads the pages, the offered parts and the placements. */
  load(): void {
    this.failed = false;
    this.dataHandler.get<EmbedPlacementsResponse>(`embeds/${this.module}`).subscribe({
      next: res => {
        this.pages = res?.pages ?? [];
        this.items = res?.items ?? [];
        this.placements = res?.placements ?? [];
        this.canUpdate = !!res?.can_update;
        this.cd.markForCheck();
      },
      error: () => {
        this.pages = [];
        this.failed = true;
        this.cd.markForCheck();
      },
    });
  }

  /**
   * @description A label in the language of the admin (the Czech one, else the key).
   * @param labels Language code => text.
   * @param fallback When there is none.
   */
  label(labels: Record<string, string> | undefined, fallback: string): string {
    const language = this.i18n.getCurrentLanguage();
    return labels?.[language] || labels?.['cz'] || fallback;
  }

  /**
   * @description The parts of a page in order (a part no longer offered marked).
   * @param page Key of the page.
   */
  rows(page: string): PlacedRow[] {
    return this.placements.filter(p => p.page === page).map(p => {
      const item = this.items.find(i => i.key === p.embed);
      return { embed: p.embed, label: item ? this.label(item.label_i18n, item.key) : p.embed, gone: !item };
    });
  }

  /**
   * @description Parts that may still be added to a page (offered, not there yet).
   * @param page Key of the page.
   */
  available(page: string): EmbedItemInfo[] {
    const placed = new Set(this.placements.filter(p => p.page === page).map(p => p.embed));
    return this.items.filter(item => !placed.has(item.key));
  }

  /**
   * @description Adds the chosen part at the end of a page.
   * @param page Key of the page.
   */
  add(page: string): void {
    const embed = this.choice[page];
    if (!embed || this.rows(page).length >= this.perPage) return;
    this.choice[page] = '';
    this.save([...this.placements, { page, embed }]);
  }

  /**
   * @description Removes a part from a page.
   * @param page Key of the page.
   * @param embed Key of the part.
   */
  remove(page: string, embed: string): void {
    this.save(this.placements.filter(p => !(p.page === page && p.embed === embed)));
  }

  /**
   * @description Moves a part one place up (-1) / down (+1) on its page.
   * @param page Key of the page.
   * @param embed Key of the part.
   * @param step -1 | 1.
   */
  move(page: string, embed: string, step: -1 | 1): void {
    const onPage = this.placements.filter(p => p.page === page);
    const index = onPage.findIndex(p => p.embed === embed);
    const target = index + step;
    if (index < 0 || target < 0 || target >= onPage.length) return;
    [onPage[index], onPage[target]] = [onPage[target], onPage[index]];
    this.save([...this.placements.filter(p => p.page !== page), ...onPage]);
  }

  /**
   * @description Saves the whole list at once; a failure puts the last saved list back.
   * @param next The new list.
   */
  private save(next: EmbedPlacement[]): void {
    if (!this.canUpdate || this.saving) return;
    const previous = this.placements;
    this.placements = next;
    this.saving = true;
    this.saveFailed = false;
    this.cd.markForCheck();
    this.dataHandler.put<{ placements: EmbedPlacement[] }>(`embeds/${this.module}`, { placements: next }).subscribe({
      next: res => {
        this.placements = res?.placements ?? next;
        this.saving = false;
        this.cd.markForCheck();
      },
      error: () => {
        this.placements = previous;
        this.saving = false;
        this.saveFailed = true;
        this.cd.markForCheck();
      },
    });
  }
}
