/**
 * @file new-version-bar.component.ts
 * @path src/app/admin/components/releases/new-version-bar.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Minimal light red bar above the pages of the admin: "A new version of the
 *   administration is available - reload the page" with a Reload button, shown once
 *   NewVersionService detects a new release (version check or a failed navigation). Nothing is
 *   reloaded by itself, so a form being written is not lost.
 * @usage `<app-new-version-bar />` in the admin layout.
 * @dependencies NewVersionService, AdminLocalizationService (section `releases`).
 */

import { ChangeDetectionStrategy, Component, OnInit, inject } from '@angular/core';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { NewVersionService } from './new-version.service';

@Component({
  selector: 'app-new-version-bar',
  standalone: true,
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './new-version-bar.component.html',
  styleUrl: './new-version-bar.component.css',
})
export class NewVersionBarComponent implements OnInit {
  readonly version = inject(NewVersionService);
  private readonly i18n = inject(AdminLocalizationService);

  ngOnInit(): void {
    this.version.start();
  }

  /**
   * @description Text of the section `releases`.
   * @param key Key.
   */
  t(key: string): string {
    return this.i18n.getValue(`releases.${key}`);
  }
}
