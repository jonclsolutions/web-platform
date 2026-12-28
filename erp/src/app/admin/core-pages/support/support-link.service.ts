/**
 * @file support-link.service.ts
 * @path src/app/admin/core-pages/support/support-link.service.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description "Nahlásit chybu" of the account menu: whether it is shown (a key of the support is stored
 *   and the account may use it) and the click - a new tab with the page of the support, with the
 *   project, the person and the page filled in when the connection works.
 * @note The tab is opened empty right in the click (a browser blocks a tab opened later) and gets its
 *   address with the answer; it has no access back to the administration (opener).
 * @dependencies DataHandler (`core/support`), PermissionService, AdminLocalizationService.
 */

import { DOCUMENT } from '@angular/common';
import { Injectable, inject, signal } from '@angular/core';
import { DataHandler } from '../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { PermissionService } from '../../../core/auth/services/permission.service';

/** Address of the support and whether the project is filled in there. */
export interface SupportAddress {
  url: string;
  is_direct: boolean;
}

@Injectable({ providedIn: 'root' })
export class SupportLinkService {
  private readonly dataHandler = inject(DataHandler);
  private readonly permissions = inject(PermissionService);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly document = inject(DOCUMENT);

  /** The item is shown. */
  readonly available = signal(false);
  /** A link is being asked for. */
  readonly opening = signal(false);

  /** @description Loads whether the support is connected (only for an account that may use it). */
  load(): void {
    if (!this.permissions.hasPermission('core-support-use')) return this.available.set(false);
    this.dataHandler.getQuietly<{ available: boolean }>('core/support').subscribe({
      next: state => this.available.set(state?.available === true),
      error: () => this.available.set(false),
    });
  }

  /**
   * @description Opens the page of the support in a new tab.
   * @param page Path of the page of the administration the account is on.
   */
  open(page: string): void {
    if (this.opening()) return;
    const view = this.document.defaultView;
    const tab = view?.open('', '_blank') ?? null;
    if (tab) tab.opener = null;
    this.opening.set(true);
    this.dataHandler.post<SupportAddress>('core/support/link', { page: page.split(/[?#]/)[0].slice(0, 300), lang: this.i18n.getCurrentLanguage() }).subscribe({
      next: address => {
        this.opening.set(false);
        // a blocked tab: the page opens here
        (tab ?? view)?.location.assign(address.url);
      },
      error: () => {
        this.opening.set(false);
        tab?.close();
      },
    });
  }
}
