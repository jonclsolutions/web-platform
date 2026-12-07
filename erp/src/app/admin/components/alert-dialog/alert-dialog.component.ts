/**
 * @file alert-dialog.component.ts
 * @path src/app/admin/components/alert-dialog/alert-dialog.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Toast stack of the administration (info, warning, danger, success): shows the
 *   messages of AlertDialogService, hides them after a while, runs the action of a clicked toast.
 * @dependencies AlertDialogService (opens the toasts), alert-dialog.component.html / .css.
 */

import { Component, EventEmitter, Output, OnDestroy, ChangeDetectorRef, inject } from '@angular/core';
import { CommonModule } from '@angular/common';

export type AlertType = 'info' | 'warning' | 'danger' | 'success';

export interface AlertToastItem {
  id: number;
  title: string;
  message: string;
  type: AlertType;
  leaving?: boolean;
  /** Runs when the user clicks the toast body (e.g. opens the page of a notification). */
  action?: () => void;
}

@Component({
  selector: 'app-alert-dialog',
  standalone: true,
  imports: [CommonModule],
  templateUrl: './alert-dialog.component.html',
  styleUrls: ['./alert-dialog.component.css']
})
export class AlertDialogComponent implements OnDestroy {
  toasts: AlertToastItem[] = [];

  @Output() toastClosed = new EventEmitter<number>();

  private autoHideTimeouts = new Map<number, any>();
  private cdr = inject(ChangeDetectorRef);

  private static readonly EXIT_ANIMATION_MS = 220;

  addToast(toast: AlertToastItem): void {
    // The new toast goes first (top)
    this.toasts = [toast, ...this.toasts];
    this.cdr.detectChanges(); // Force change detection for the dynamically mounted component

    if (toast.type === 'success' || toast.type === 'info') {
      const timeout = setTimeout(() => this.removeToast(toast.id), 5000);
      this.autoHideTimeouts.set(toast.id, timeout);
    }
  }

  /**
   * @description Click on the toast body: runs its action (if it has one) and closes it.
   * @param id Toast id.
   */
  ok(id: number): void {
    const toast = this.toasts.find(t => t.id === id);
    if (!toast || toast.leaving) return;
    toast.action?.();
    this.removeToast(id);
  }

  closeClick(id: number, event: Event): void {
    event.stopPropagation();
    this.removeToast(id);
  }

  private removeToast(id: number): void {
    const toast = this.toasts.find(t => t.id === id);
    if (!toast || toast.leaving) return;

    this.clearTimeoutFor(id);
    toast.leaving = true;
    this.toasts = [...this.toasts];
    this.toastClosed.emit(id);
    this.cdr.detectChanges();

    setTimeout(() => {
      this.toasts = this.toasts.filter(t => t.id !== id);
      this.cdr.detectChanges();
    }, AlertDialogComponent.EXIT_ANIMATION_MS);
  }

  private clearTimeoutFor(id: number): void {
    const timeout = this.autoHideTimeouts.get(id);
    if (timeout) {
      clearTimeout(timeout);
      this.autoHideTimeouts.delete(id);
    }
  }

  getDialogClass(type: AlertType): string {
    switch (type) {
      case 'warning': return 'warning-dialog';
      case 'danger': return 'danger-dialog';
      case 'success': return 'success-dialog';
      default: return 'info-dialog';
    }
  }

  ngOnDestroy(): void {
    this.autoHideTimeouts.forEach(timeout => clearTimeout(timeout));
    this.autoHideTimeouts.clear();
  }
}
