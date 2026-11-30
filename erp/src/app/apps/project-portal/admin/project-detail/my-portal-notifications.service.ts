/**
 * @file my-portal-notifications.service.ts
 * @path src/app/apps/project-portal/admin/project-detail/my-portal-notifications.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The signed-in user's own e-mails about the clients' activity (audit of the public
 *   part 2026-11, VP-16) - `GET / PUT project-portal/my-notifications`: e-mails about new client
 *   messages and about approval decisions, each switched on / off for every project at once. Shown
 *   as switches on the Conversations and Approvals tabs of a project to the people who answer
 *   clients (project-portal-projects-update). A failed save puts the previous state back - also on
 *   the checkbox itself (toggle()). Provided by the project page (ProjectDetailComponent)
 *   - loaded once per visit of the page and shared by both tabs; never kept across a sign-out or
 *   another signed-in user.
 * @dependencies DataHandler (quiet variants + reportError)
 */
import { Injectable, inject, signal } from '@angular/core';
import { DataHandler } from '../../../../core/services/data-handler.service';

/** @description The switches of the user. */
export interface MyPortalNotifications {
  notify_client_messages: boolean;
  notify_approval_decisions: boolean;
}

/** @description Endpoint of the switches. */
export const MY_PORTAL_NOTIFICATIONS_URL = 'project-portal/my-notifications';

@Injectable()
export class MyPortalNotificationsService {
  private readonly dataHandler = inject(DataHandler);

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
   * @description Saves the switch of a checkbox the user just changed; a failure turns the checkbox
   *   back (the state alone would not redraw a checkbox whose binding did not change).
   * @param key The switch.
   * @param input The checkbox (its new `checked`).
   */
  toggle(key: keyof MyPortalNotifications, input: HTMLInputElement): void {
    const value = input.checked;
    this.set(key, value, () => { input.checked = !value; });
  }

  /**
   * @description Saves one switch; the answer replaces the state, a failure keeps the previous one.
   * @param key The switch.
   * @param value On / off.
   * @param onFailure Called when the save failed (e.g. to turn a checkbox back).
   */
  set(key: keyof MyPortalNotifications, value: boolean, onFailure?: () => void): void {
    const previous = this.state();
    if (!previous || this.saving()) { onFailure?.(); return; }
    this.state.set({ ...previous, [key]: value });
    this.saving.set(true);
    this.dataHandler.putQuietly<MyPortalNotifications>(MY_PORTAL_NOTIFICATIONS_URL, { [key]: value }).subscribe({
      next: (state) => { this.state.set(state); this.saving.set(false); },
      error: (err) => { this.state.set(previous); this.saving.set(false); onFailure?.(); this.dataHandler.reportError(err); },
    });
  }
}
