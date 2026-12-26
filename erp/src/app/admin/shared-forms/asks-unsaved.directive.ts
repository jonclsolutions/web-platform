/**
 * @file asks-unsaved.directive.ts
 * @path src/app/admin/shared-forms/asks-unsaved.directive.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A popup with a form of its own asks before it throws away what was typed or chosen in it (close button, Escape, backdrop and
 *   a cancel button that calls `requestClose()` of the popup).
 * @usage `<app-admin-modal asksUnsaved #frame (dismissed)="close()">` … `(click)="frame.requestClose()"`; `[asksUnsaved]="editing"` only at times.
 */

import { booleanAttribute, Directive, HostListener, inject, Input } from '@angular/core';
import { AdminLocalizationService } from '../../core/services/admin-localization.service';
import { ConfirmDialogService } from '../../core/services/confirm-dialog.service';
import { AdminModalComponent } from '../components/admin-modal/admin-modal.component';
import { mayDiscard } from './unsaved';

@Directive({ selector: 'app-admin-modal[asksUnsaved]', standalone: true })
export class AsksUnsavedDirective {
  /** Whether the popup holds a form just now. */
  @Input({ transform: booleanAttribute }) asksUnsaved = true;

  private readonly dialog = inject(ConfirmDialogService);
  private readonly i18n = inject(AdminLocalizationService);
  /** Something was typed or chosen since the form was opened. */
  private edited = false;

  constructor() {
    inject(AdminModalComponent).beforeClose = async () => {
      const close = await mayDiscard(this.asksUnsaved && this.edited, this.dialog, this.i18n);
      if (close) this.edited = false;
      return close;
    };
  }

  /** @description The user entered something (events of the fields bubble to the popup). */
  @HostListener('input')
  @HostListener('change')
  onEdited(): void {
    if (this.asksUnsaved) this.edited = true;
  }
}
