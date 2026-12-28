/**
 * @file project-key.component.ts
 * @path src/app/apps/helpdesk/admin/project-key/project-key.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Window showing a new key of the button ONCE, with its copy button and where it
 *   belongs. Closed by "Hotovo"; Escape or ✕ first ask in the footer (a lost key = a new one), the
 *   second time closes.
 * @note The key lives only in this window (an input of the parent, dropped when it closes); it is
 *   never stored in the browser.
 * @dependencies AdminLocalizationService (section `helpdesk-project`), AdminModalComponent.
 */

import { ChangeDetectionStrategy, Component, inject, input, output, signal } from '@angular/core';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { AdminModalComponent } from '../../../../admin/components/admin-modal/admin-modal.component';
import { ProjectWithKey } from '../helpdesk.models';

@Component({
  selector: 'app-helpdesk-project-key',
  standalone: true,
  imports: [AdminModalComponent],
  templateUrl: './project-key.component.html',
  styleUrls: ['../../../../admin/shared-styles/modal.css', './project-key.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ProjectKeyComponent {
  private readonly i18n = inject(AdminLocalizationService);

  /** The project and its new key. */
  readonly result = input.required<ProjectWithKey>();
  /** The window was closed. */
  readonly closed = output<void>();

  /** The key was copied (null = not yet, false = the browser refused). */
  readonly copied = signal<boolean | null>(null);
  /** Escape / ✕ was pressed: the footer asks whether to close without the key. */
  readonly askingToClose = signal(false);

  /** @description Texts of the section `helpdesk-project`. */
  get strings(): any {
    return this.i18n.getMergedSection('helpdesk-project');
  }

  /** @description Escape or ✕: closes at once when the key was copied, else asks first. */
  requestClose(): void {
    if (this.askingToClose() || this.copied()) {
      this.closed.emit();
      return;
    }
    this.askingToClose.set(true);
  }

  /** @description Copies the key to the clipboard. */
  async copy(): Promise<void> {
    try {
      await navigator.clipboard.writeText(this.result().key);
      this.copied.set(true);
    } catch {
      this.copied.set(false);
    }
  }
}
