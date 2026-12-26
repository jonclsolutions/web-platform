/**
 * @file media-slot-card.component.ts
 * @path src/app/admin/components/media-slots/media-slot-card.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One medium of a public page in the admin (a media slot): a preview of what the page
 *   shows (the uploaded file or the default of the page), what to upload there (the shape of the
 *   place, formats, size), and the actions - upload / replace an image, a video and its poster, and
 *   go back to the default file (asks first). Every action is saved at once (the website shows it
 *   right away); the page keeps its layout - only the file changes.
 *   - The preview has the shape of the place and crops like the page (`object-fit: cover`, the
 *     crop of the slot), so the admin sees what the visitors will see.
 *   - Before an upload the image is read in the browser: over 64 MB / 64 Mpx or not an image →
 *     refused at once; smaller than the place or of another shape → the admin confirms (it would
 *     be blurred / cropped); larger than the page needs (photos, 4K / 8K wallpapers) → scaled down
 *     in the browser to the widest width of the slot, so the upload is small and fast.
 *   - The upload shows its progress (%); leaving the page during it asks first (MediaUploadTracker),
 *     leaving anyway aborts the request.
 * @usage `<app-media-slot-card module="web" labelSection="edit-website" [slot]="slot" [canUpdate]="…"
 *   (changed)="onChanged(slot.key, $event)" />` - the Media tab of the texts and the visual editor.
 * @dependencies DataHandler (uploadWithProgress / delete), AdminLocalizationService (section
 *   `media-slots`, the names of the slots and pages in `labelSection`), ConfirmDialogService,
 *   AlertDialogService, MediaUploadTracker.
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, DestroyRef, EventEmitter, Input, Output, inject } from '@angular/core';
import { Observable, Subscription, map } from 'rxjs';
import { DataHandler, UploadProgressEvent } from '../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { ConfirmDialogService } from '../../../core/services/confirm-dialog.service';
import { AlertDialogService } from '../../../core/services/alert-dialog.service';
import { MediaPayload, mediaUrl } from '../../../public/media/media.models';
import { AdminDatePipe } from '../../shared-date/admin-date.pipe';
import {
  MEDIA_POSTER_MAX_KB, MEDIA_SOURCE_MAX_MB, MEDIA_SOURCE_MAX_PIXELS, MediaSlotInfo, defaultMediaUrl, mediaFileProblem,
  mediaImageTooLarge, mediaImageWarnings, prepareMediaImage, readImageSize,
} from './media-slots.models';
import { MediaUploadTracker } from './media-upload-tracker.service';

@Component({
  selector: 'app-media-slot-card',
  standalone: true,
  imports: [AdminDatePipe],
  templateUrl: './media-slot-card.component.html',
  styleUrls: ['./media-slot-card.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class MediaSlotCardComponent {
  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly confirm = inject(ConfirmDialogService);
  private readonly alerts = inject(AlertDialogService);
  private readonly cd = inject(ChangeDetectorRef);
  private readonly tracker = inject(MediaUploadTracker);

  /** The running request (aborted when the card goes away - e.g. leaving the page). */
  private request: Subscription | null = null;
  /** Ends the registration of a running upload in MediaUploadTracker. */
  private endUpload: (() => void) | null = null;

  constructor() {
    inject(DestroyRef).onDestroy(() => this.stop());
  }

  /** Application of the slot (`web`). */
  @Input({ required: true }) module = '';
  /** Admin i18n section with the names of the slots / pages (`media_slot_<key>`, `media_page_<page>`). */
  @Input({ required: true }) labelSection = '';
  /** The slot with its stored medium. */
  @Input({ required: true }) slot!: MediaSlotInfo;
  /** The user may change the media. */
  @Input() canUpdate = false;
  /** Compact look (the panel of the visual editor). */
  @Input() compact = false;

  /** The stored medium changed (null = back to the default). */
  @Output() changed = new EventEmitter<MediaPayload | null>();

  /** An upload / reset is running. */
  busy = false;
  /** Progress of a running upload (0-100 %), null = no upload (a reset or nothing). */
  progress: number | null = null;

  /** @description Texts of the section `media-slots`. */
  get strings(): any {
    return this.i18n.getMergedSection('media-slots') ?? {};
  }

  /** @description Name of the slot ("Obrázek v úvodu"); the key when the text is missing. */
  get name(): string {
    return this.i18n.findValue(`${this.labelSection}.media_slot_${this.slot.key.replace(/\./g, '_')}`) || this.slot.key;
  }

  /** @description Address of the image shown in the preview (the poster of a video). */
  get previewUrl(): string | null {
    const media = this.slot.media;
    if (media) return media.type === 'video' ? (media.poster_path ? mediaUrl(media.poster_path) : null) : mediaUrl(media.path);
    return defaultMediaUrl(this.slot.default);
  }

  /** @description Shape of the place (CSS aspect-ratio of the preview frame). */
  get ratio(): string {
    return `${this.slot.width} / ${this.slot.height}`;
  }

  /** @description Which part of an image of another shape the page keeps (CSS object-position). */
  get cropPosition(): string {
    return this.slot.crop === 'top' ? 'center top' : 'center center';
  }

  /** @description A slot without a default file and without an upload (a video: the page shows its placeholder, an image: nothing). */
  get empty(): boolean {
    return !this.slot.media && !this.slot.default;
  }

  /** @description Text of the state badge: own file / default file / nothing (a slot without a default). */
  get stateText(): string {
    if (this.slot.media) return this.strings.status_custom;
    return this.empty ? (this.slot.type === 'video' ? this.strings.status_empty : this.strings.status_empty_image) : this.strings.status_default;
  }

  /** @description Text of the running action ("Nahrávám… 45 %"). */
  get busyText(): string {
    return this.progress === null ? this.strings.busy : `${this.strings.busy} ${this.progress} %`;
  }

  /** @description Address of the stored video (null = none). */
  get videoUrl(): string | null {
    return this.slot.type === 'video' && this.slot.media ? mediaUrl(this.slot.media.path) : null;
  }

  /** @description "Doporučený rozměr 1600 × 971 px". */
  get sizeText(): string {
    return String(this.strings.recommended ?? '').replace('{w}', String(this.slot.width)).replace('{h}', String(this.slot.height));
  }

  /** @description "JPG, PNG nebo WebP do 64 MB – větší obrázek se před nahráním zmenší" / "MP4 nebo WebM, nejvýš 20 MB". */
  get formatsText(): string {
    return this.slot.type === 'video'
      ? String(this.strings.formats_video ?? '').replace('{mb}', this.megabytes(this.slot.max_kb))
      : String(this.strings.formats_image ?? '').replace('{mb}', String(MEDIA_SOURCE_MAX_MB));
  }

  /** @description Accepted types of the file input. */
  get accept(): string {
    return this.slot.type === 'video' ? 'video/mp4,video/webm' : 'image/jpeg,image/png,image/webp';
  }

  /**
   * @description A file was chosen: checked (type, size) and uploaded at once.
   * @param event Change of the file input.
   * @param kind image | video | poster.
   */
  async onFile(event: Event, kind: 'image' | 'video' | 'poster'): Promise<void> {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file || !this.canUpdate || this.busy) return;
    // an image may be larger - it is scaled down before the upload; a video goes as it is
    const maxKb = kind === 'video' ? this.slot.max_kb : MEDIA_SOURCE_MAX_MB * 1024;
    const problem = mediaFileProblem(file, kind, maxKb);
    if (problem) {
      const message = problem === 'size'
        ? String(this.strings.error_size ?? '').replace('{mb}', this.megabytes(maxKb))
        : (kind === 'video' ? this.strings.error_type_video : this.strings.error_type_image);
      void this.alerts.open(this.strings.error_title, message, 'warning');
      return;
    }
    let upload: File | null = file;
    if (kind !== 'video') {
      upload = await this.preparedImage(file, kind);
      if (!upload) return;
    }
    const form = new FormData();
    form.append(kind === 'poster' ? 'poster' : 'file', upload);
    this.upload(form);
  }

  /** @description Back to the default file of the page (asks first). */
  async reset(): Promise<void> {
    if (!this.canUpdate || this.busy || !this.slot.media) return;
    const message = this.slot.default ? this.strings.reset_confirm_message : this.strings.reset_confirm_message_empty;
    const ok = await this.confirm.open(this.strings.reset_confirm_title, message, {
      confirm: this.strings.reset, cancel: this.strings.cancel,
    });
    if (!ok) return;
    this.run(this.dataHandler.delete<{ media: null }>(this.address));
  }

  /** @description API address of the slot. */
  private get address(): string {
    return `media/${this.module}/${this.slot.key}`;
  }

  /**
   * @description Reads a chosen image and prepares it: unreadable or over 64 MB / 64 Mpx → refused
   *   with the reason; smaller than the place or of another shape → the admin confirms; a larger
   *   one is scaled down to what the page needs (prepareMediaImage).
   * @param file Chosen image (an image of the slot or the poster of the video).
   * @param kind image | poster.
   * @returns The file to upload, null = nothing (refused / cancelled).
   */
  private async preparedImage(file: File, kind: 'image' | 'poster'): Promise<File | null> {
    const size = await readImageSize(file);
    if (!size) {
      void this.alerts.open(this.strings.error_title, this.strings.error_type_image, 'warning');
      return null;
    }
    if (mediaImageTooLarge(size)) {
      const message = String(this.strings.error_dimensions ?? '').replace('{mpx}', String(MEDIA_SOURCE_MAX_PIXELS / 1_000_000));
      void this.alerts.open(this.strings.error_title, message, 'warning');
      return null;
    }
    if (!(await this.shapeAccepted(size))) return null;
    const box = {
      width: this.slot.width,
      height: this.slot.height,
      maxWidth: kind === 'poster' ? this.slot.width : (this.slot.max_width ?? this.slot.width),
      lossless: kind !== 'poster' && this.slot.lossless === true,
    };
    const maxKb = kind === 'poster' ? MEDIA_POSTER_MAX_KB : this.slot.max_kb;
    this.busy = true;
    this.cd.markForCheck();
    const prepared = await prepareMediaImage(file, size, box, maxKb);
    this.busy = false;
    this.cd.markForCheck();
    if (!prepared) {
      void this.alerts.open(this.strings.error_title, String(this.strings.error_size ?? '').replace('{mb}', this.megabytes(maxKb)), 'warning');
    }
    return prepared;
  }

  /**
   * @description An image smaller than the place or of another shape: the admin confirms.
   * @param size Size of the chosen image.
   * @returns true = go on.
   */
  private async shapeAccepted(size: { width: number; height: number }): Promise<boolean> {
    const warnings = mediaImageWarnings(size, this.slot.width, this.slot.height);
    if (!warnings.length) return true;
    const values = (text: unknown) => String(text ?? '')
      .replace('{w}', String(size.width)).replace('{h}', String(size.height))
      .replace('{sw}', String(this.slot.width)).replace('{sh}', String(this.slot.height));
    const message = warnings.map(w => values(w === 'small' ? this.strings.warn_small : this.strings.warn_shape)).join(' ');
    return this.confirm.open(this.strings.warn_title, message, { confirm: this.strings.warn_confirm, cancel: this.strings.cancel });
  }

  /** @description Uploads a file with its progress; the answer is the new medium of the slot. */
  private upload(form: FormData): void {
    this.endUpload = this.tracker.start();
    this.progress = 0;
    this.run(this.dataHandler.uploadWithProgress<{ media: MediaPayload }>(this.address, form).pipe(
      map((event: UploadProgressEvent<{ media: MediaPayload }>) => {
        if (event.done === undefined) {
          this.progress = event.progress ?? 0;
          this.cd.markForCheck();
          return undefined;
        }
        return event.done;
      }),
    ));
  }

  /** @description Runs an upload / reset; the last value is the new medium of the slot. */
  private run(request$: Observable<{ media: MediaPayload | null } | null | undefined>): void {
    this.busy = true;
    this.cd.markForCheck();
    this.request = request$.subscribe({
      next: res => {
        if (res === undefined) return; // progress of an upload
        this.finish();
        this.changed.emit(res?.media ?? null);
      },
      // the reason (invalid file, permission) is shown by DataHandler
      error: () => this.finish(),
    });
  }

  /** @description The action ended (answered or failed). */
  private finish(): void {
    this.busy = false;
    this.progress = null;
    this.request = null;
    this.endUpload?.();
    this.endUpload = null;
    this.cd.markForCheck();
  }

  /** @description The card goes away: a running request is aborted (nothing half-done is stored). */
  private stop(): void {
    this.request?.unsubscribe();
    this.request = null;
    this.endUpload?.();
    this.endUpload = null;
  }

  /** @returns KB as MB for the texts ("10", "20"). */
  private megabytes(kb: number): string {
    return String(Math.round((kb / 1024) * 10) / 10);
  }
}
