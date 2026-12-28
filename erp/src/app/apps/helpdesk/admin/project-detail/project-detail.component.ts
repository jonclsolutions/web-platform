/**
 * @file project-detail.component.ts
 * @path src/app/apps/helpdesk/admin/project-detail/project-detail.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Detail of a project of the Helpdesk (/admin/helpdesk/projects/:id): the state, the
 *   client, the support code (copy, a new one), the key of the button (create, replace, remove -
 *   shown once), the contacts, the internal note, the author. The "⋯" menu: edit, close / open again,
 *   delete.
 * @note An account that only reads sees neither the support code nor the actions. Replacing or
 *   removing the key and deleting ask for the own password (the interceptor of the admin).
 * @dependencies DataHandler (`helpdesk/projects/{id}…`), AdminLocalizationService (sections
 *   `helpdesk-project`, `helpdesk-projects`), PermissionService, ConfirmDialogService, Router,
 *   ProjectFormComponent, ProjectKeyComponent, RecordAuthorshipComponent.
 */

import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { HttpErrorResponse } from '@angular/common/http';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Observable } from 'rxjs';
import { DataHandler } from '../../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../../core/services/admin-localization.service';
import { GenericTableService } from '../../../../core/services/generic-table.service';
import { ConfirmDialogService } from '../../../../core/services/confirm-dialog.service';
import { PermissionService } from '../../../../core/auth/services/permission.service';
import { PageHeaderComponent } from '../../../../admin/components/page-header/page-header.component';
import { ActionMenuBuilderComponent } from '../../../../admin/components/builders/action-menu-builder/action-menu-builder.component';
import { RecordAuthorshipComponent } from '../../../../admin/components/record-history/record-authorship.component';
import { AdminDatePipe } from '../../../../admin/shared-date/admin-date.pipe';
import { Button } from '../../../../shared/interfaces/button';
import { ProjectFormComponent } from '../project-form/project-form.component';
import { ProjectKeyComponent } from '../project-key/project-key.component';
import { HelpdeskProject, ProjectWithKey } from '../helpdesk.models';

@Component({
  selector: 'app-helpdesk-project-detail',
  standalone: true,
  imports: [RouterLink, PageHeaderComponent, ActionMenuBuilderComponent, RecordAuthorshipComponent, AdminDatePipe, ProjectFormComponent, ProjectKeyComponent],
  templateUrl: './project-detail.component.html',
  styleUrls: ['../../../../admin/shared-styles/welcome-links.css', '../../../../admin/shared-styles/status.css', '../../../../admin/shared-styles/badge.css', './project-detail.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ProjectDetailComponent implements OnInit {
  /** How long "Zkopírováno" stays (ms). */
  static readonly COPIED_MS = 3_000;

  private readonly dataHandler = inject(DataHandler);
  private readonly i18n = inject(AdminLocalizationService);
  private readonly confirm = inject(ConfirmDialogService);
  private readonly permissions = inject(PermissionService);
  private readonly router = inject(Router);
  private readonly table = inject(GenericTableService);
  private readonly destroyRef = inject(DestroyRef);

  /** Id of the project (route). */
  readonly id = String(inject(ActivatedRoute).snapshot.paramMap.get('id'));
  readonly project = signal<HelpdeskProject | null>(null);
  /** The project does not exist (404). */
  readonly notFound = signal(false);
  readonly loadFailed = signal(false);
  /** The window of editing is open. */
  readonly editing = signal(false);
  /** The new key, shown once. */
  readonly newKey = signal<ProjectWithKey | null>(null);
  /** An action is running. */
  readonly busy = signal(false);
  /** The support code was copied (null = not yet, false = the browser refused). */
  readonly copied = signal<boolean | null>(null);

  ngOnInit(): void {
    this.load();
  }

  /** @description Loads the project. */
  load(): void {
    this.dataHandler.getQuietly<HelpdeskProject>(`helpdesk/projects/${this.id}`).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: project => {
        this.project.set(project);
        this.loadFailed.set(false);
      },
      error: (error: HttpErrorResponse) => (error.status === 404 ? this.notFound : this.loadFailed).set(true),
    });
  }

  /** Whether the user manages the projects. */
  get canManage(): boolean {
    return this.permissions.hasPermission('helpdesk-projects-manage');
  }

  /** @description Items of the "⋯" menu. */
  get actions(): Button[] {
    return [
      { action: 'edit', label: this.strings.action_edit, class: '' },
      { action: 'close', label: this.project()?.is_closed ? this.strings.action_reopen : this.strings.action_close, class: '' },
      { action: 'delete', label: this.strings.action_delete, class: 'danger' },
    ];
  }

  /**
   * @description An item of the "⋯" menu was chosen.
   * @param action edit | close | delete (anything else is ignored).
   */
  async onAction(action: string): Promise<void> {
    const project = this.project();
    if (!project || this.busy()) return;
    if (action === 'edit') this.editing.set(true);
    if (action === 'close') {
      const key = project.is_closed ? 'reopen' : 'close';
      if (await this.asks(key)) this.run(this.dataHandler.put<HelpdeskProject>(`helpdesk/projects/${project.id}/closed`, { closed: !project.is_closed }), saved => this.project.set(saved));
    }
    if (action === 'delete' && await this.asks('delete')) {
      this.run(this.dataHandler.delete(`helpdesk/projects/${project.id}`), () => this.router.navigate(['/admin/helpdesk/projects']));
    }
  }

  /** @description A new support code (after a confirmation - the old one stops working). */
  async renewCode(): Promise<void> {
    if (this.busy() || !await this.asks('code')) return;
    this.run(this.dataHandler.post<HelpdeskProject>(`helpdesk/projects/${this.id}/code`, {}), saved => this.project.set(saved));
  }

  /** @description The first key at once, a new one after a confirmation; shown once. */
  async renewKey(): Promise<void> {
    if (this.busy() || (this.project()?.connection === 'button' && !await this.asks('key'))) return;
    this.run(this.dataHandler.post<ProjectWithKey>(`helpdesk/projects/${this.id}/key`, {}), result => {
      this.project.set(result.project);
      this.newKey.set(result);
    });
  }

  /** @description Removes the key (after a confirmation). */
  async removeKey(): Promise<void> {
    if (this.busy() || !await this.asks('key_remove')) return;
    this.run(this.dataHandler.delete<HelpdeskProject>(`helpdesk/projects/${this.id}/key`), saved => this.project.set(saved));
  }

  /** @description Copies the support code. */
  async copyCode(): Promise<void> {
    try {
      await navigator.clipboard.writeText(this.project()?.support_code ?? '');
      this.copied.set(true);
    } catch {
      this.copied.set(false);
    }
    setTimeout(() => this.copied.set(null), ProjectDetailComponent.COPIED_MS);
  }

  /**
   * @description The edited project was saved.
   * @param project The project.
   */
  onSaved(project: HelpdeskProject): void {
    this.editing.set(false);
    this.changed();
    this.project.set(project);
  }

  /** @description Texts of the section `helpdesk-project`. */
  get strings(): any {
    return this.i18n.getMergedSection('helpdesk-project');
  }

  /**
   * @description Name of a value (state, kind) of the project.
   * @param key Key in `helpdesk-projects`.
   */
  label(key: string): string {
    return this.i18n.getValue(`helpdesk-projects.${key}`);
  }

  /** @description The list drops its cached pages - going back shows the change. */
  private changed(): void {
    this.table.invalidateEndpoint('helpdesk/projects');
  }

  /**
   * @description Asks before an action (texts `ask_<what>_title` / `_text` / `_confirm`).
   * @param what Action.
   */
  private async asks(what: string): Promise<boolean> {
    return this.confirm.open(this.strings[`ask_${what}_title`], this.strings[`ask_${what}_text`], { confirm: this.strings[`ask_${what}_confirm`] });
  }

  /**
   * @description Runs a request of an action (a failure is shown by the data handler).
   * @param request Request.
   * @param done What to do with its answer.
   */
  private run<T>(request: Observable<T>, done: (answer: T) => void): void {
    this.busy.set(true);
    request.pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: answer => {
        this.busy.set(false);
        this.changed();
        done(answer);
      },
      error: () => this.busy.set(false),
    });
  }
}
