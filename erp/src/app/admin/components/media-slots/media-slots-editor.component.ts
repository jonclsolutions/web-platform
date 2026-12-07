/**
 * @file media-slots-editor.component.ts
 * @path src/app/admin/components/media-slots/media-slots-editor.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The Media tab of the texts of an application (Texts of the website, Texts of the
 *   e-shop): every image / video of its public pages the admin may change (API `media/{module}`,
 *   declared by the application - AppManifest::mediaSlots()), grouped by page, one card each
 *   (MediaSlotCardComponent). Changes are saved at once - the tab has no "Uložit". An application
 *   without media yet (the e-shop) shows a short note.
 * @usage `<app-media-slots-editor module="web" labelSection="edit-website" />`
 * @dependencies DataHandler, AdminLocalizationService (section `media-slots`, page names in
 *   `labelSection`: `media_page_<page>`), MediaSlotCardComponent
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, Input, OnInit, inject } from '@angular/core';
import { DataHandler } from '../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { MediaPayload } from '../../../public/media/media.models';
import { MediaSlotCardComponent } from './media-slot-card.component';
import { MediaSlotInfo, MediaSlotsResponse } from './media-slots.models';

/** Slots of one page. */
interface MediaPageGroup {
  page: string;
  label: string;
  slots: MediaSlotInfo[];
}

@Component({
  selector: 'app-media-slots-editor',
  standalone: true,
  imports: [MediaSlotCardComponent],
  templateUrl: './media-slots-editor.component.html',
  styleUrls: ['./media-slots-editor.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class MediaSlotsEditorComponent implements OnInit {
  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly cd = inject(ChangeDetectorRef);

  /** Application (`web`, `shop`). */
  @Input({ required: true }) module = '';
  /** Admin i18n section with the names of its slots / pages. */
  @Input({ required: true }) labelSection = '';

  /** Slots of the application (null = loading). */
  slots: MediaSlotInfo[] | null = null;
  /** The user may change the media. */
  canUpdate = false;
  /** Loading failed. */
  failed = false;

  /** @description Texts of the section `media-slots`. */
  get strings(): any {
    return this.i18n.getMergedSection('media-slots') ?? {};
  }

  ngOnInit(): void {
    this.load();
  }

  /** @description Loads the slots of the application with what is stored. */
  load(): void {
    this.failed = false;
    this.dataHandler.get<MediaSlotsResponse>(`media/${this.module}`).subscribe({
      next: res => {
        this.slots = res?.slots ?? [];
        this.canUpdate = !!res?.can_update;
        this.cd.markForCheck();
      },
      error: () => {
        this.slots = [];
        this.failed = true;
        this.cd.markForCheck();
      },
    });
  }

  /** @description The slots grouped by page (in the order the application declares them). */
  get groups(): MediaPageGroup[] {
    const groups: MediaPageGroup[] = [];
    for (const slot of this.slots ?? []) {
      let group = groups.find(g => g.page === slot.page);
      if (!group) {
        // the name of the page, its key when the text is missing (never 'Cannot load text')
        const label = this.i18n.findValue(`${this.labelSection}.media_page_${slot.page}`);
        group = { page: slot.page, label: label || slot.page, slots: [] };
        groups.push(group);
      }
      group.slots.push(slot);
    }
    return groups;
  }

  /**
   * @description A medium of a slot was saved / reset - the card shows it.
   * @param key Key of the slot.
   * @param media New medium (null = the default).
   */
  onChanged(key: string, media: MediaPayload | null): void {
    this.slots = (this.slots ?? []).map(slot => (slot.key === key ? { ...slot, media } : slot));
    this.cd.markForCheck();
  }

  /** @description Stable identity of a slot for `@for`. */
  trackSlot(_: number, slot: MediaSlotInfo): string {
    return slot.key;
  }
}
