/**
 * @file shop-image-files.service.ts
 * @path src/app/apps/shop/admin/shared/shop-image-files.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Image files chosen in the forms of the e-shop (product, variant, category): the type is checked and a file over the limit of the API is offered to
 *   be shrunk in the browser - only after the user agrees.
 * @dependencies shrinkImage, ConfirmDialogService, AlertDialogService, AdminLocalizationService (section shop-image)
 */

import { Injectable, inject } from '@angular/core';

import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import { shrinkImage } from '../../../../shared/utils/shrink-image';

/** Image types the API takes (`mimes:jpeg,png,jpg,webp`). */
export const SHOP_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

/** Largest image the API takes (`max:5120` kB). */
export const SHOP_IMAGE_MAX_BYTES = 5 * 1024 * 1024;

/** Largest file that is offered to be shrunk - protects the memory of the browser. */
export const SHOP_IMAGE_SOURCE_BYTES = 50 * 1024 * 1024;

@Injectable({ providedIn: 'root' })
export class ShopImageFilesService {
  private readonly i18n = inject(AdminLocalizationService);
  private readonly alert = inject(AlertDialogService);
  private readonly confirm = inject(ConfirmDialogService);

  /** An image is being shrunk - the form waits with saving. */
  busy = false;

  /**
   * @description The image to send: the chosen file, or its smaller copy when the user agrees. Whatever is not used is cleared from the input.
   * @param input File input after the choice.
   * @returns The file, or null (nothing chosen, a wrong type, not agreed or it cannot be shrunk).
   */
  async take(input: HTMLInputElement): Promise<File | null> {
    const file = input.files?.[0];
    if (!file) return null;
    const accepted = await this.accepted(file);
    if (!accepted) input.value = '';
    return accepted;
  }

  /** @description The file itself, its smaller copy, or null with the reason shown. */
  private async accepted(file: File): Promise<File | null> {
    if (!SHOP_IMAGE_TYPES.includes(file.type)) return this.refuse('type_title', 'type_message');
    if (file.size <= SHOP_IMAGE_MAX_BYTES) return file;
    if (file.size > SHOP_IMAGE_SOURCE_BYTES) return this.refuse('too_large_title', 'too_large_message', file);
    const agreed = await this.confirm.open(this.text('shrink_title'), this.text('shrink_message', file.size), { confirm: this.text('shrink_confirm'), cancel: this.text('shrink_cancel') });
    if (!agreed) return null;
    this.busy = true;
    const copy = await shrinkImage(file, SHOP_IMAGE_MAX_BYTES).finally(() => { this.busy = false; });
    if (!copy) return this.refuse('failed_title', 'failed_message');
    this.alert.open(this.text('shrunk_title'), this.text('shrunk_message', file.size, copy.size), 'success');
    return copy;
  }

  /** @description Shows why the file cannot be used. */
  private refuse(title: string, message: string, file?: File): null {
    this.alert.open(this.text(title), this.text(message, file?.size ?? 0), 'warning');
    return null;
  }

  /** @description Text with the sizes: {size} = of the file, {new_size} = of the copy. */
  private text(key: string, size = 0, newSize = 0): string {
    return this.i18n.getValue(`shop-image.${key}`).replace('{size}', this.size(size)).replace('{new_size}', this.size(newSize));
  }

  /** @description A size for people in the language of the admin, e.g. "8,2 MB" or "640 kB"; a file over the limit never looks as if it were within it. */
  private size(bytes: number): string {
    const megabytes = bytes / 1024 / 1024;
    if (megabytes < 1) return `${Math.max(1, Math.round(bytes / 1024))} kB`;
    return `${(Math.ceil(megabytes * 10) / 10).toLocaleString(this.i18n.getDateLocale(), { maximumFractionDigits: 1 })} MB`;
  }
}
