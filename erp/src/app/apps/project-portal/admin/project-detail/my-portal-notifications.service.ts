/**
 * @file my-portal-notifications.service.ts
 * @path src/app/apps/project-portal/admin/project-detail/my-portal-notifications.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The signed-in user's own e-mails about the clients' activity (audit of the public
 *   part 2026-11, VP-16) - `GET / PUT project-portal/my-notifications`: e-mails about new client
 *   messages and about approval decisions, each switched on / off for every project at once. Shown
 *   as a small envelope toggle at the edge of the head of the Conversations and Approvals tabs of
 *   a project to the people who answer clients (project-portal-projects-update) - set once, so it
 *   stays out of the way; after a change a short notice says what it does (flip()). A failed save
 *   puts the previous state back. Provided by the project page (ProjectDetailComponent) - loaded
 *   once per visit of the page and shared by both tabs; never kept across a sign-out or another
 *   signed-in user.
 * @dependencies DataHandler (quiet variants + reportError), AlertDialogService (the notice),
 *   AdminLocalizationService (projects.my_mail_*)
 */
import { Injectable, inject, signal } from '@angular/core';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../../core/services/alert-dialog.service';
import { DataHandler } from '../../../../core/services/data-handler.service';

/** @description The switches of the user. */
export interface MyPortalNotifications {
  notify_client_messages: boolean;
  notify_approval_decisions: boolean;
}

/** @description Endpoint of the switches. */
export const MY_PORTAL_NOTIFICATIONS_URL = 'project-portal/my-notifications';

/** @description Text of every switch (keys of `projects.*`) - the title of its notice. */
export const MY_PORTAL_NOTIFICATION_LABELS: Record<keyof MyPortalNotifications, string> = {
  notify_client_messages: 'my_mail_client_messages',
  notify_approval_decisions: 'my_mail_approval_decisions',
};

@Injectable()
export class MyPortalNotificationsService {
  private readonly dataHandler = inject(DataHandler);
  private readonly alert = inject(AlertDialogService);
  private readonly i18n = inject(AdminLocalizationService);

  /** The switches (null until loaded / when unavailable). */
  readonly state = signal<MyPortalNotifications | null>(null);
  /** A change is being saved. */
  readonly saving = signal(false);
  private requested = false;

  /** @description Loads the switches once (later calls keep the loaded state). */
  load(): void {
    if (this.requested) return;
    this.requested = true;
    this.dataHandler.getQuietly<MyPortalNotifications>(MY_PORTAL_NOTIFICATIONS_URL).subscribe({
      next: (state) => this.state.set(state),
      error: () => { this.requested = false; },
    });
  }

  /**
   * @description Turns a switch over (the envelope toggle) and, once saved, says in a short notice
   *   what it does now - the explanation is not on the page, it would be in the way every visit.
   *   Nothing before the load; a failure keeps the previous state (set()).
   * @param key The switch.
   */
  flip(key: keyof MyPortalNotifications): void {
    const current = this.state();
    if (!current) return;
    const on = !current[key];
    this.set(key, on, undefined, () => {
      const t = (name: string) => this.i18n.getValue(`projects.${name}`);
      this.alert.open(t(MY_PORTAL_NOTIFICATION_LABELS[key]), `${t(on ? 'my_mail_on' : 'my_mail_off')}. ${t('my_mail_hint')}`, on ? 'success' : 'info');
    });
  }

  /**
   * @description Saves one switch; the answer replaces the state, a failure keeps the previous one.
   * @param key The switch.
   * @param value On / off.
   * @param onFailure Called when the save was refused or failed.
   * @param onSaved Called after the API took the change.
   */
  set(key: keyof MyPortalNotifications, value: boolean, onFailure?: () => void, onSaved?: () => void): void {
    const previous = this.state();
    if (!previous || this.saving()) { onFailure?.(); return; }
    this.state.set({ ...previous, [key]: value });
    this.saving.set(true);
    this.dataHandler.putQuietly<MyPortalNotifications>(MY_PORTAL_NOTIFICATIONS_URL, { [key]: value }).subscribe({
      next: (state) => { this.state.set(state); this.saving.set(false); onSaved?.(); },
      error: (err) => { this.state.set(previous); this.saving.set(false); onFailure?.(); this.dataHandler.reportError(err); },
    });
  }
}
