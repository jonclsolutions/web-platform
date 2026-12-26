/**
 * @file alert-dialog.service.ts
 * @path src/app/core/services/alert-dialog.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description Service for programmatically creating and managing dynamic AlertDialogComponent instances globally.
 * @note The component is not a part of the first load of the public web: preload() gets it once the page is ready (a message about a lost connection must not
 *   need the connection).
 * @dependencies
 * - AlertDialogComponent: The UI component to be dynamically rendered.
 * - ApplicationRef: Required to manually attach/detach component views to the application tree.
 * - EnvironmentInjector: Required for dependency injection within dynamically created components.
 */

import { Injectable, ComponentRef, ApplicationRef, EnvironmentInjector, createComponent, EmbeddedViewRef } from '@angular/core';
import type { AlertDialogComponent, AlertType } from '../../admin/components/alert-dialog/alert-dialog.component';

/**
 * @description Provides functionality to display global alert dialogs without needing to declare them in every template.
 * @usage Used across the application to trigger user alerts, confirmations, or notifications.
 * @note Manages a single persistent toast-queue component for the lifetime of the app
 * (no component created / destroyed per alert).
 */
@Injectable({
  providedIn: 'root'
})
export class AlertDialogService {
  private componentRef?: ComponentRef<AlertDialogComponent>;
  /** The container being created - only once. */
  private container?: Promise<ComponentRef<AlertDialogComponent>>;
  private nextId = 0;
  private pendingResolvers = new Map<number, () => void>();

  constructor(
    private environmentInjector: EnvironmentInjector,
    private appRef: ApplicationRef
  ) {}

  /**
   * @description Queues a new toast notification and returns a Promise that resolves when
   * THAT SPECIFIC toast is closed (by the user, or by its own auto-hide timer) - it no
   * longer waits for, or is affected by, any other toast currently in the queue.
   * @param title The dialog header text.
   * @param message The content body text.
   * @param type The alert classification (e.g., 'info', 'error').
   * @param action Optional action run when the user clicks the toast body (not the ✕), e.g.
   *   opening the page of a notification.
   * @returns {Promise<void>} Resolves when this toast is closed.
   */
  async open(title: string, message: string, type: AlertType = 'info', action?: () => void): Promise<void> {
    const container = await this.preload();
    const id = ++this.nextId;

    return new Promise<void>((resolve) => {
      this.pendingResolvers.set(id, resolve);
      container.instance.addToast({ id, title, message, type, action });
    });
  }

  /** @description Gets the container ready before the first message (AppComponent, when the page is stable). A failed load is tried again next time. */
  preload(): Promise<ComponentRef<AlertDialogComponent>> {
    this.container ??= import('../../admin/components/alert-dialog/alert-dialog.component').then(module => this.createContainer(module.AlertDialogComponent));
    this.container.catch(() => { this.container = undefined; });
    return this.container;
  }

  /**
   * @description Creates and mounts the single, long-lived toast-queue container.
   * @param component Its class.
   */
  private createContainer(component: typeof AlertDialogComponent): ComponentRef<AlertDialogComponent> {
    const ref = createComponent(component, {
      environmentInjector: this.environmentInjector
    });

    this.componentRef = ref;

    const domElem = (ref.hostView as EmbeddedViewRef<any>).rootNodes[0] as HTMLElement;
    this.appRef.attachView(ref.hostView);
    document.body.appendChild(domElem);

    ref.instance.toastClosed.subscribe((id: number) => {
      const resolve = this.pendingResolvers.get(id);
      if (resolve) {
        this.pendingResolvers.delete(id);
        resolve();
      }
    });
    return ref;
  }
}
