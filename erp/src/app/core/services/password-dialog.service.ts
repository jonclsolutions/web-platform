/**
 * @file password-dialog.service.ts
 * @path src/app/core/services/password-dialog.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Opens the shared password dialog of the administration (PasswordDialogComponent)
 *   the same way as ConfirmDialogService / AlertDialogService - no template needed. The caller
 *   passes the texts and `submit(password)`, which performs the operation: `null` = done (the
 *   dialog closes, the promise resolves `true`), a text = failed (the dialog stays open with the
 *   text under the field, '' = without a text). Cancel resolves `false`.
 * @note The password lives only in the dialog field and in the caller's one request - this
 *   service never stores or logs it (GDPR art. 32, data minimisation).
 * @note AdminLocalizationService is taken LAZILY from the Injector: the service is used by
 *   PasswordConfirmationService, a dependency of an HTTP interceptor (eager injection while
 *   HttpClient is being built = circular DI, NG0200).
 * @note The component is loaded with the first dialog: the service is a dependency of an interceptor, so a static import would
 *   put the window and the forms of Angular into the first load of the public web.
 * @dependencies
 * - PasswordDialogComponent: the prompt (created dynamically, attached to document.body).
 * - AdminLocalizationService: default texts of the admin section `password-dialog`.
 */

import { ApplicationRef, ComponentRef, EmbeddedViewRef, EnvironmentInjector, Injectable, Injector, createComponent, inject } from '@angular/core';
import type { PasswordDialogComponent } from '../../admin/components/password-dialog/password-dialog.component';
import { AlertDialogService } from './alert-dialog.service';
import { AdminLocalizationService } from './admin-localization.service';

/** @description What the dialog shows and does; only `title` and `submit` are required. */
export interface PasswordDialogOptions {
  /** Header of the dialog. */
  title: string;
  /** Description above the field. */
  message?: string;
  /** Highlighted value after the description (e.g. the target state). */
  highlight?: string;
  /** Colour of the highlighted value (default success = green). */
  highlightTone?: 'success' | 'warning' | 'danger';
  /** Amber warning box above the field. */
  warning?: string;
  /** Label of the field (default "Current password"). */
  label?: string;
  /** Text of the confirm button (default "Confirm"). */
  confirmLabel?: string;
  /** Text of the cancel button (default "Cancel"). */
  cancelLabel?: string;
  /** Optional text field above the password (e.g. the text of the maintenance page). */
  note?: PasswordDialogNote;
  /**
   * Performs the operation with the password (and the text of the note field, '' without one).
   * @returns null = done; a text = failed, shown under the field ('' = stay open without a text).
   */
  submit: (password: string, note: string) => Promise<string | null>;
}

/** @description Optional text field of the password dialog. */
export interface PasswordDialogNote {
  /** Label of the field. */
  label: string;
  /** Initial value. */
  value: string;
  /** Short explanation under the field. */
  hint?: string;
  /** Maximum length (default 500). */
  maxLength?: number;
}

/**
 * @description Global password dialog.
 * @usage `if (await passwordDialog.open({ title, message, submit: pw => … })) { … }`
 */
@Injectable({ providedIn: 'root' })
export class PasswordDialogService {
  private readonly injector = inject(Injector);
  private readonly environmentInjector = inject(EnvironmentInjector);
  private readonly appRef = inject(ApplicationRef);

  private componentRef?: ComponentRef<PasswordDialogComponent>;
  /** Resolver of the open (or opening) dialog - called with `false` when the dialog is replaced. */
  private openResolve?: (done: boolean) => void;

  /**
   * @description Opens the dialog; an already open one is replaced (it resolves `false`).
   * @param options Texts and the operation.
   * @returns Promise - `true` = the operation succeeded, `false` = cancelled / replaced.
   */
  open(options: PasswordDialogOptions): Promise<boolean> {
    this.close();
    return new Promise<boolean>(resolve => {
      this.openResolve = resolve;
      import('../../admin/components/password-dialog/password-dialog.component').then(
        ({ PasswordDialogComponent: component }) => {
          // Another dialog was asked for meanwhile - this one has resolved `false` already.
          if (this.openResolve === resolve) this.mount(component, options, resolve);
        },
        () => {
          if (this.openResolve !== resolve) return;
          this.openResolve = undefined;
          this.injector.get(AlertDialogService).open(options.title, this.t('failed'), 'danger');
          resolve(false);
        });
    });
  }

  /** @description Whether a dialog is open or being loaded. */
  get isOpen(): boolean {
    return !!this.openResolve;
  }

  /**
   * @description Creates the dialog and wires submit / cancel.
   * @param component The loaded component.
   * @param options Texts and the operation.
   * @param resolve Resolver of the open() promise.
   */
  private mount(component: typeof PasswordDialogComponent, options: PasswordDialogOptions, resolve: (done: boolean) => void): void {
    const ref = createComponent(component, { environmentInjector: this.environmentInjector });
    this.componentRef = ref;
    this.appRef.attachView(ref.hostView);
    document.body.appendChild((ref.hostView as EmbeddedViewRef<unknown>).rootNodes[0] as HTMLElement);
    ref.instance.setTexts({
      title: options.title,
      message: options.message ?? '',
      highlight: options.highlight ?? '',
      highlightTone: options.highlightTone ?? 'success',
      warning: options.warning ?? '',
      label: options.label || this.t('label'),
      confirm: options.confirmLabel || this.t('confirm'),
      cancel: options.cancelLabel || this.t('cancel'),
      noteLabel: options.note?.label ?? '',
      noteHint: options.note?.hint ?? '',
      noteMaxLength: options.note?.maxLength ?? 500,
    });
    ref.instance.note = options.note?.value ?? '';

    const cancelSub = ref.instance.cancelled.subscribe(() => {
      this.close(ref);
      resolve(false);
    });
    const submitSub = ref.instance.submitted.subscribe(async (password: string) => {
      let error: string | null;
      try {
        error = await options.submit(password, ref.instance.note);
      } catch {
        error = this.t('failed');
      }
      if (this.componentRef !== ref) return;     // closed meanwhile
      if (error === null) {
        this.close(ref);
        resolve(true);
      } else {
        ref.instance.showError(error);
      }
    });
    ref.onDestroy(() => {
      cancelSub.unsubscribe();
      submitSub.unsubscribe();
    });
  }

  /**
   * @description Destroys the open dialog (only `ref` when given); a replaced one resolves `false`, also while it is being loaded.
   * @param ref Dialog to close (undefined = the current one, replaced).
   */
  private close(ref?: ComponentRef<PasswordDialogComponent>): void {
    const current = this.componentRef;
    if (ref && ref !== current) return;
    this.componentRef = undefined;
    const replacedResolve = ref ? undefined : this.openResolve;
    this.openResolve = undefined;
    if (current) {
      this.appRef.detachView(current.hostView);
      current.destroy();
    }
    replacedResolve?.(false);
  }

  /**
   * @description Default text of the admin section `password-dialog`.
   * @param key Key inside the section.
   */
  private t(key: string): string {
    return this.injector.get(AdminLocalizationService).getValue(`password-dialog.${key}`);
  }
}
