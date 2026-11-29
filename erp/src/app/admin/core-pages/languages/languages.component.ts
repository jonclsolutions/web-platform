/**
 * @file languages.component.ts
 * @path src/app/admin/core-pages/languages/languages.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page "Jazyky" of the core (/admin/core/languages): the central languages of the
 *   installation. The public applications (web, e-shop …) only choose from them in their window
 *   "Jazyky" and switch them on there once their texts are complete; the content of the core
 *   (legal documents, company profile texts) exists in them. Each row shows where the language is
 *   offered - an application the user may open links to its window "Jazyky" (`?languages=open`).
 *   Adding (code, name, flag), renaming / the flag, and deleting a language from the whole
 *   installation (every application and the core content; the published legal versions stay).
 * @dependencies DataHandler (core/languages), AdminModulesService (permissions, links of the
 *   applications), APPS (manifests with `languagesPage`), AdminLocalizationService (texts
 *   `core-languages`), AlertDialogService, ResourceCacheService (`*:languages` lists of the
 *   pages), texts-broadcast (open public tabs reload their languages), AdminModalComponent,
 *   PageHeaderComponent.
 */

import { ChangeDetectionStrategy, ChangeDetectorRef, Component, OnInit, inject } from '@angular/core';
import { UpperCasePipe } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { Observable, concat, toArray } from 'rxjs';
import { DataHandler } from '../../../core/services/data-handler.service';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';
import { AlertDialogService } from '../../../core/services/alert-dialog.service';
import { ResourceCacheService } from '../../../core/services/resource-cache.service';
import { AdminModulesService } from '../../admin-modules.service';
import { APPS } from '../../../apps/apps.registry';
import { AppManifest } from '../../../apps/app-manifest';
import { announceTexts } from '../../../shared/utils/texts-broadcast';
import { PageHeaderComponent } from '../../components/page-header/page-header.component';
import { AdminModalComponent } from '../../components/admin-modal/admin-modal.component';

/** One central language as the API lists it. */
export interface CoreLanguage {
  code: string;
  name: string;
  isBuiltIn: boolean;
  iconUrl: string | null;
  /** Registered applications offering it (switched on = visitors see it there). */
  apps: { module: string; active: boolean }[];
}

/** Where a language stands in one application with its own languages. */
export interface LanguageAppState {
  id: string;
  label: string;
  /** on = visitors see it, off = offered but switched off, none = not offered. */
  state: 'on' | 'off' | 'none';
  /** Its window "Jazyky" when the user may open it, else null. */
  url: string | null;
}

/** Two lowercase letters (ISO 639-1) - also the language of the public URLs (/en/…). */
export const CENTRAL_LANGUAGE_CODE = /^[a-z]{2}$/;

/** Largest flag (bytes) - the same as the API. */
const MAX_ICON_BYTES = 512 * 1024;

@Component({
  selector: 'app-languages',
  standalone: true,
  imports: [UpperCasePipe, FormsModule, RouterLink, PageHeaderComponent, AdminModalComponent],
  templateUrl: './languages.component.html',
  styleUrls: ['../../shared-styles/modal.css', './languages.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class LanguagesComponent implements OnInit {
  private readonly dataHandler = inject(DataHandler);
  readonly i18n = inject(AdminLocalizationService);
  private readonly alert = inject(AlertDialogService);
  private readonly cache = inject(ResourceCacheService);
  private readonly modules = inject(AdminModulesService);
  private readonly cd = inject(ChangeDetectorRef);

  /** Central languages (null while loading). */
  languages: CoreLanguage[] | null = null;
  /** The list could not be loaded. */
  loadFailed = false;
  /** A request of a window runs. */
  busy = false;

  /** Window of a new language. */
  addOpen = false;
  newCode = '';
  newName = '';
  newIcon: File | null = null;
  newIconPreview = '';
  formError = '';

  /** Language being edited (name / flag). */
  editing: CoreLanguage | null = null;
  editName = '';
  editIcon: File | null = null;
  editIconPreview = '';
  /** The flag is to be removed. */
  removeIcon = false;

  /** Language to delete (its window open). */
  deleting: CoreLanguage | null = null;

  /** Applications with their own languages (registry order). */
  readonly languageApps: AppManifest[] = APPS.filter(app => !!app.languagesPage);

  /**
   * @description Text of the page.
   * @param key Key of the section `core-languages`.
   */
  t(key: string): string {
    return this.i18n.getValue(`core-languages.${key}`);
  }

  get canCreate(): boolean { return this.modules.isSysadmin() || this.modules.hasAnyPermission(['core-languages-create']); }
  get canUpdate(): boolean { return this.modules.isSysadmin() || this.modules.hasAnyPermission(['core-languages-update']); }
  get canDelete(): boolean { return this.modules.isSysadmin() || this.modules.hasAnyPermission(['core-languages-delete']); }

  ngOnInit(): void {
    this.load();
  }

  /** @description Loads the list (again). */
  load(): void {
    this.loadFailed = false;
    this.dataHandler.getQuietly<CoreLanguage[]>('core/languages').subscribe({
      next: languages => {
        this.languages = Array.isArray(languages) ? languages : [];
        this.cd.markForCheck();
      },
      error: () => {
        this.loadFailed = true;
        this.cd.markForCheck();
      },
    });
  }

  /**
   * @description Where a language stands in each application with its own languages.
   * @param lang Language.
   */
  appsOf(lang: CoreLanguage): LanguageAppState[] {
    return this.languageApps.map(app => {
      const entry = lang.apps.find(a => a.module === app.id);
      const page = this.modules.pageUrl(app.id, app.languagesPage!);
      return {
        id: app.id,
        label: this.i18n.getValue(`admin-layout.${app.nameKey}`),
        state: !entry ? 'none' : entry.active ? 'on' : 'off',
        url: page,
      };
    });
  }

  /**
   * @description Text of the state of a language in an application ("Web: zapnuto").
   * @param app State.
   */
  stateText(app: LanguageAppState): string {
    return this.t(`state_${app.state}`).replace('{app}', app.label);
  }

  /**
   * @description Where a language is offered (names of the applications), for the delete window.
   * @param lang Language.
   */
  offeredIn(lang: CoreLanguage): string {
    return this.appsOf(lang).filter(app => app.state !== 'none').map(app => app.label).join(', ');
  }

  // ── New language ─────────────────────────────────────────────────

  /** @description Opens the window of a new language. */
  openAdd(): void {
    this.addOpen = true;
    this.newCode = this.newName = this.formError = '';
    this.setIcon('new', null);
    this.cd.markForCheck();
  }

  /** @description Closes the window of a new language. */
  closeAdd(): void {
    this.addOpen = false;
    this.setIcon('new', null);
    this.cd.markForCheck();
  }

  /**
   * @description The code field: only lowercase letters, at most 2 (diacritics, digits and spaces
   *   are dropped as typed / pasted).
   * @param event Input event.
   */
  onCodeInput(event: Event): void {
    const input = event.target as HTMLInputElement;
    const code = input.value.toLowerCase().replace(/[^a-z]/g, '').slice(0, 2);
    if (input.value !== code) input.value = code;
    this.newCode = code;
    this.formError = '';
  }

  /**
   * @description A chosen flag (raster image, at most 512 kB) with its preview.
   * @param target 'new' = the new language, 'edit' = the language being edited.
   * @param event Change event of the file input.
   */
  onIconSelected(target: 'new' | 'edit', event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;
    input.value = '';
    if (!file) return;
    if (!/^image\/(png|jpeg|webp)$/.test(file.type) || file.size > MAX_ICON_BYTES) {
      this.formError = this.t('icon_invalid_error');
      this.cd.markForCheck();
      return;
    }
    this.formError = '';
    this.setIcon(target, file);
    if (target === 'edit') this.removeIcon = false;
  }

  /**
   * @description Sets / clears the chosen flag and its preview (an object URL, released again).
   * @param target 'new' | 'edit'.
   * @param file File or null.
   */
  setIcon(target: 'new' | 'edit', file: File | null): void {
    const previous = target === 'new' ? this.newIconPreview : this.editIconPreview;
    if (previous) URL.revokeObjectURL(previous);
    const preview = file ? URL.createObjectURL(file) : '';
    if (target === 'new') {
      this.newIcon = file;
      this.newIconPreview = preview;
    } else {
      this.editIcon = file;
      this.editIconPreview = preview;
    }
    this.cd.markForCheck();
  }

  /** @description Adds the new language (code, name, flag). */
  submitAdd(): void {
    const code = this.newCode.trim();
    const name = this.newName.trim();
    if (!CENTRAL_LANGUAGE_CODE.test(code) || !name) {
      this.formError = this.t(!CENTRAL_LANGUAGE_CODE.test(code) ? 'code_format_error' : 'name_required_error');
      this.cd.markForCheck();
      return;
    }
    if (this.languages?.some(l => l.code === code)) {
      this.formError = this.t('code_exists_error').replace('{code}', code);
      this.cd.markForCheck();
      return;
    }
    const fd = new FormData();
    fd.append('code', code);
    fd.append('name', name);
    if (this.newIcon) fd.append('icon', this.newIcon);
    this.busy = true;
    this.dataHandler.postQuietly<CoreLanguage>('core/languages', fd).subscribe({
      next: () => {
        this.busy = false;
        this.closeAdd();
        this.changed(this.t('added_message').replace('{name}', name));
      },
      error: err => {
        this.busy = false;
        this.formError = err?.status === 422 ? this.firstError(err) : this.t('save_failed_error');
        this.cd.markForCheck();
      },
    });
  }

  // ── Edit ─────────────────────────────────────────────────────────

  /**
   * @description Opens the window of a language (name / flag).
   * @param lang Language.
   */
  openEdit(lang: CoreLanguage): void {
    this.editing = lang;
    this.editName = lang.name;
    this.removeIcon = false;
    this.formError = '';
    this.setIcon('edit', null);
  }

  /** @description Closes the window of a language. */
  closeEdit(): void {
    this.editing = null;
    this.setIcon('edit', null);
  }

  /** @description Saves the name and / or the flag of the language being edited. */
  submitEdit(): void {
    const lang = this.editing;
    if (!lang) return;
    const name = this.editName.trim();
    if (!name) {
      this.formError = this.t('name_required_error');
      this.cd.markForCheck();
      return;
    }
    const requests: Observable<unknown>[] = [];
    if (name !== lang.name) {
      requests.push(this.dataHandler.putQuietly(`core/languages/${lang.code}`, { name }));
    }
    if (this.editIcon || (this.removeIcon && lang.iconUrl)) {
      const fd = new FormData();
      if (this.editIcon) fd.append('icon', this.editIcon);
      requests.push(this.dataHandler.postQuietly(`core/languages/${lang.code}/icon`, fd));
    }
    if (!requests.length) {
      this.closeEdit();
      return;
    }
    this.busy = true;
    concat(...requests).pipe(toArray()).subscribe({
      next: () => {
        this.busy = false;
        this.closeEdit();
        this.changed(this.t('saved_message').replace('{name}', name));
      },
      error: err => {
        this.busy = false;
        this.formError = err?.status === 422 ? this.firstError(err) : this.t('save_failed_error');
        // part of the change may be saved - the list shows what is stored
        this.load();
        this.cd.markForCheck();
      },
    });
  }

  // ── Delete ───────────────────────────────────────────────────────

  /**
   * @description Opens the window of deleting a language.
   * @param lang Language (never Czech).
   */
  askDelete(lang: CoreLanguage): void {
    if (lang.isBuiltIn) return;
    this.deleting = lang;
    this.cd.markForCheck();
  }

  /** @description Closes the window of deleting. */
  cancelDelete(): void {
    this.deleting = null;
    this.cd.markForCheck();
  }

  /** @description Deletes the language from the whole installation. */
  confirmDelete(): void {
    const lang = this.deleting;
    if (!lang) return;
    this.busy = true;
    this.dataHandler.delete(`core/languages/${lang.code}`).subscribe({
      next: () => {
        this.busy = false;
        this.deleting = null;
        this.changed(this.t('deleted_message').replace('{name}', lang.name));
      },
      error: () => {
        // the global dialog of the DataHandler explains the error
        this.busy = false;
        this.deleting = null;
        this.cd.markForCheck();
      },
    });
  }

  // ── Helpers ──────────────────────────────────────────────────────

  /**
   * @description After a change: the cached language lists of the pages are dropped, open public
   *   tabs of the applications reload their languages, the list is loaded again; a short notice.
   * @param message Success text.
   */
  private changed(message: string): void {
    this.cache.invalidateEndingWith(':languages');
    for (const app of this.languageApps) announceTexts({ kind: 'languages', module: app.id });
    this.load();
    this.alert.open(this.i18n.getValue('shared.success'), message, 'success');
  }

  /**
   * @description Translated message of a 422 answer of the API by its field (the API answers in
   *   English): the code (format / already there), the name, the flag.
   * @param err Error answer.
   */
  private firstError(err: any): string {
    const errors = err?.error?.errors ?? {};
    if (errors.code) {
      const exists = String(errors.code[0] ?? '').includes('already exists');
      return exists ? this.t('code_exists_error').replace('{code}', this.newCode) : this.t('code_format_error');
    }
    if (errors.name) return this.t('name_required_error');
    if (errors.icon) return this.t('icon_invalid_error');
    return this.t('save_failed_error');
  }

  trackByCode(_: number, lang: CoreLanguage): string {
    return lang.code;
  }
}
