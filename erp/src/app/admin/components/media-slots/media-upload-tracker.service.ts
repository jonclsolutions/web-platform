/**
 * @file media-upload-tracker.service.ts
 * @path src/app/admin/components/media-slots/media-upload-tracker.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Uploads of media in progress (MediaSlotCardComponent - the Media tab and the visual
 *   editor). Leaving the page during an upload would cancel it: the browser asks before closing /
 *   reloading the tab (beforeunload), a navigation in the admin asks in the confirm window
 *   (unsavedTextsGuard → confirmLeave()). Leaving anyway aborts the request - nothing half-done
 *   is stored.
 * @usage `const done = tracker.start(); … done();` around an upload; the guard calls `confirmLeave()`.
 * @dependencies ConfirmDialogService (loaded when asking), AdminLocalizationService (`media-slots.*`)
 */

import { Injectable, Injector, inject, signal } from '@angular/core';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';

@Injectable({ providedIn: 'root' })
export class MediaUploadTracker {
  /**
   * The dialog is loaded only when asking (the guard of the texts runs on every leave of a page and
   * is part of the first bundle of the admin - the dialog stays out of it).
   */
  private readonly injector = inject(Injector);

  /** Number of uploads in progress. */
  readonly active = signal(0);

  /** The browser asks before closing / reloading the tab while something uploads. */
  private readonly onBeforeUnload = (event: BeforeUnloadEvent): void => {
    event.preventDefault();
    event.returnValue = '';
  };

  /**
   * @description Registers an upload.
   * @returns Function ending it (safe to call more than once).
   */
  start(): () => void {
    if (this.active() === 0) {
      window.addEventListener('beforeunload', this.onBeforeUnload);
    }
    this.active.update(count => count + 1);
    let ended = false;
    return () => {
      if (ended) return;
      ended = true;
      this.active.update(count => Math.max(0, count - 1));
      if (this.active() === 0) {
        window.removeEventListener('beforeunload', this.onBeforeUnload);
      }
    };
  }

  /**
   * @description Leaving the page: nothing uploads → true; otherwise the user decides in the
   *   confirm window (leaving cancels the upload).
   * @returns true / a promise of the answer.
   */
  confirmLeave(): true | Promise<boolean> {
    if (this.active() === 0) return true;
    const i18n = this.injector.get(AdminLocalizationService);
    const t = (key: string) => i18n.getValue(`media-slots.${key}`);
    return import('../../../core/services/confirm-dialog.service').then(({ ConfirmDialogService }) =>
      this.injector.get(ConfirmDialogService).open(t('leave_title'), t('leave_message'), { confirm: t('leave_confirm'), cancel: t('leave_cancel') }));
  }
}
