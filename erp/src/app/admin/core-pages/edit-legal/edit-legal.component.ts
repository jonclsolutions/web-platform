/**
 * @file edit-legal.component.ts
 * @path src/app/admin/core-pages/edit-legal/edit-legal.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Page "Legal documents" (/admin/core/edit-legal): the DRAFT of every legal document
 *   (privacy policy, terms, cookies …) per language and its PUBLISHED versions:
 *   - the sections of the draft in the order of the document - numbered automatically, moved by
 *     arrows (in every language at once, the translations stay paired), edited one at a time with
 *     a growing field and a hint of the formatting (paragraphs, "- " lists, [text](url) links),
 *     deleted in every language; a section changed meanwhile by somebody else asks "Overwrite /
 *     Don't save" (409); unsaved edits are guarded (switching the language / document, leaving,
 *     closing the tab);
 *   - the publishing panel: the version visitors see now, a version for a later day, whether the
 *     draft changed, the placeholders of the company profile without a value, "Publish a new
 *     version" from a chosen day (today or later), the preview of what would be published (the
 *     company profile filled in) and the archive of the versions with their full wording; every
 *     published version can be saved as a PDF (the annex of a contract), a draft cannot;
 *   - missing translations: positions of other languages missing in the open one - orange for a
 *     switched-on language, grey for one being prepared (the header counts the switched-on ones).
 *   `?lang=` opens a language (the link of the Languages window), `?tab=retention` the Data
 *   retention tab (GDPR periods, RetentionSettingsComponent).
 * @dependencies BaseDataComponent (permissions, texts), DataHandler (legal/document-sections,
 *   legal/documents/{type}/status|publish, legal/document-versions/{id}[/pdf]), ConfirmDialogService,
 *   AlertDialogService, ResourceCacheService, RowButtonBuilderComponent, LegalDocumentSectionsComponent
 *   (preview / archive), LegalTextComponent (formatted section text), unsavedTextsGuard.
 */

import { Component, OnInit, ChangeDetectionStrategy, ChangeDetectorRef, HostListener, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { HttpClient } from '@angular/common/http';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { forkJoin, of, Observable } from 'rxjs';
import { catchError, finalize, map } from 'rxjs/operators';
import * as Core from '../../../shared/imports/core-providers';
import { BaseDataComponent } from '../../components/base-data/base-data.component';
import { ConfirmDialogService } from '../../../core/services/confirm-dialog.service';
import { AlertDialogService } from '../../../core/services/alert-dialog.service';
import { ResourceCacheService } from '../../../core/services/resource-cache.service';
import { PageHeaderComponent } from '../../components/page-header/page-header.component';
import { RowButtonBuilderComponent } from '../../components/builders/row-button-builder/row-button-builder.component';
import { RowButton, RowButtonItems, languageRowButtons } from '../../components/builders/row-button-builder/row-button';
import { RetentionSettingsComponent } from '../settings/retention-settings/retention-settings.component';
import { LegalDocumentSectionsComponent } from '../../../public/legal/legal-document-sections/legal-document-sections.component';
import { LegalTextComponent } from '../../../shared/components/legal-text/legal-text.component';
import { AdminIconComponent } from '../../components/admin-icon/admin-icon.component';
import { environment } from '../../../../environments/environment';
import { saveBlob } from '../../../shared/utils/save-blob';
import { LeaveConfirmable } from '../../components/translation-editor/unsaved-texts.guard';

/** Value of the Data retention tab in the row of the document types (the others are ids). */
export const RETENTION_TAB = 'retention';

/** One section of the draft. */
export interface DocumentSection {
  id: number;
  document_type_id: number;
  position: number;
  heading: string;
  content: string;
  lang?: string;
  /** Version of the section (the conflict check of a change). */
  updated_at?: string | null;
}

/** A legal document type (tab). */
interface DocumentTypeItem {
  id: number;
  slug: string;
  title: string;
}

/** Language of the page (all languages of the applications, switched off too). */
interface LegalLanguage {
  code: string;
  name?: string;
  active?: boolean;
  iconUrl?: string;
}

/** Short description of a published version. */
export interface VersionSummary {
  id: number;
  version: number;
  lang: string;
  effective_from: string;
  published_at: string;
  published_by: string | null;
  hash: string;
  auto_numbering: boolean;
}

/**
 * Placeholders of the texts (LegalPlaceholders of the API) => the key of their name in the texts of the
 * page and the field of the company profile that fills them (none = written straight into the text).
 */
const PLACEHOLDERS: Readonly<Record<string, { label: string; field?: string }>> = {
  'Company name': { label: 'placeholder_company_name', field: 'company_name' },
  'Registered office': { label: 'placeholder_address', field: 'address' },
  'Company ID': { label: 'placeholder_ico', field: 'ico' },
  'VAT ID': { label: 'placeholder_dic', field: 'dic' },
  'Contact e-mail': { label: 'placeholder_email', field: 'contact_email' },
  'Phone': { label: 'placeholder_phone', field: 'contact_phone' },
  'Commercial register entry': { label: 'placeholder_register', field: 'register_entry' },
  'Hosting provider': { label: 'placeholder_hosting' },
  'Accessibility check': { label: 'placeholder_accessibility_check' },
  'Known accessibility limitations': { label: 'placeholder_accessibility_limits' },
};

/** A detail without which the document cannot be published. */
export interface MissingData {
  /** Placeholder as written in the text. */
  name: string;
  /** Its name in the language of the administration. */
  label: string;
  /** Field of the company profile; undefined = it is written into the text of the document. */
  field?: string;
}

/** Publishing state of the open document and language. */
export interface PublishStatus {
  lang: string;
  /** Today of the installation - the first day a version may apply from (issue #86, audit U8). */
  today?: string;
  current: VersionSummary | null;
  upcoming: VersionSummary | null;
  draft_changed: boolean;
  sections_count: number;
  preview: { heading: string | null; content: string }[];
  unresolved: string[];
  versions: VersionSummary[];
}

/** An archived version opened with its wording. */
interface OpenVersion extends VersionSummary {
  sections: { heading: string | null; content: string }[];
}

@Component({
  selector: 'app-edit-legal',
  standalone: true,
  imports: [CommonModule, FormsModule, RouterLink, PageHeaderComponent, RowButtonBuilderComponent, RetentionSettingsComponent,
    LegalDocumentSectionsComponent, LegalTextComponent, AdminIconComponent],
  templateUrl: './edit-legal.component.html',
  styleUrl: './edit-legal.component.css',
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class EditLegalComponent extends BaseDataComponent<DocumentSection> implements OnInit, LeaveConfirmable {
  override apiEndpoint: string = 'legal/document-sections';
  override usesPaginatedList = false;
  protected override translationSection: string = 'edit-legal';
  private readonly META_TTL_MS = 10 * 60 * 1000;
  private readonly SECTIONS_TTL_MS = 2 * 60 * 1000;

  private resourceCache = inject(ResourceCacheService);
  private readonly route = inject(ActivatedRoute);
  private readonly http = inject(HttpClient);

  /** Document types (tabs). */
  documentTypes: DocumentTypeItem[] = [];
  /** Open document type (null until the types arrive). */
  activeTabId: number | null = null;
  /** Languages (switched off too - prepared before they are switched on). */
  languages: LegalLanguage[] = [];
  /** Open language. */
  activeLang = 'cz';
  /** The sections of the open document and language could not be loaded. */
  loadFailed = false;

  /** Position => languages that lack it (all languages). */
  missingSummary: Record<number, string[]> = {};

  /** Section being edited (one at a time) and its fields. */
  editingId: number | null = null;
  editHeading = '';
  editContent = '';
  private editOrigin = { heading: '', content: '' };

  /** Add form: open, its position (a translation of another language) and fields. */
  showAddForm = false;
  addForPosition: number | null = null;
  newHeading = '';
  newContent = '';
  saving = false;

  /** Data retention tab open instead of a document. */
  showRetention = false;

  /** Publishing state of the open document + language (null while loading / failed). */
  status: PublishStatus | null = null;
  /** Day from which a new version applies (Y-m-d). */
  effectiveFrom = EditLegalComponent.today();
  publishing = false;
  /** Placeholders refused by the last publishing attempt. */
  publishPlaceholders: string[] = [];
  /** The preview of the draft is shown instead of the sections. */
  showPreview = false;
  /** The archive of the versions is unfolded. */
  versionsOpen = false;
  /** Archived version shown with its wording. */
  openVersion: OpenVersion | null = null;
  /** Version whose PDF is being prepared. */
  pdfOf: number | null = null;

  constructor(
    protected override dataHandler: Core.DataHandler,
    protected override cd: ChangeDetectorRef,
    protected override genericTableService: Core.GenericTableService,
    private router: Core.Router,
    private confirmDialog: ConfirmDialogService,
    private alertDialog: AlertDialogService
  ) {
    super(dataHandler, cd, genericTableService);
    this.data = [];
  }

  /** @description Today as Y-m-d (local day). */
  static today(): string {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  }

  /** Whether the user may see the retention periods (the Data retention tab). */
  get canViewRetention(): boolean {
    return this.hasAnyPermission('core-legal-config-view');
  }

  /** Whether the user may change the draft and publish. */
  get canEdit(): boolean {
    return this.hasAnyPermission('core-legal-documents-update');
  }

  override ngOnInit(): void {
    this.initWithAuthCheck(this.router);
    const query = this.route.snapshot.queryParamMap;
    this.showRetention = this.canViewRetention && (query.get('tab') === RETENTION_TAB || !this.hasAnyPermission('core-legal-documents-view'));
    const lang = query.get('lang');
    if (lang && /^[a-z]{2}$/.test(lang)) this.activeLang = lang;
    this.loadDocumentTypes(query.get('doc'));
    this.loadLanguages();
  }

  // ── Unsaved edits ─────────────────────────────────────────────────

  /** @returns An edit or a new section would be lost. */
  get hasUnsavedChanges(): boolean {
    const editing = this.editingId !== null
      && (this.editHeading !== this.editOrigin.heading || this.editContent !== this.editOrigin.content);
    const adding = this.showAddForm && (this.newHeading.trim() !== '' || this.newContent.trim() !== '');
    return editing || adding;
  }

  /**
   * @description Asks before unsaved edits are lost (switching the document / language, another
   *   edit, leaving the page).
   * @returns true = go on (nothing unsaved, or the user agreed to discard).
   */
  async confirmDiscard(): Promise<boolean> {
    if (!this.hasUnsavedChanges) return true;
    return this.confirmDialog.open(this.strings.discard_title, this.strings.discard_message, {
      confirm: this.strings.discard_confirm,
      cancel: this.strings.discard_cancel,
    });
  }

  /** @description Leaving the page (unsavedTextsGuard). */
  confirmLeave(): boolean | Promise<boolean> {
    return this.hasUnsavedChanges ? this.confirmDiscard() : true;
  }

  /**
   * @description The browser asks before closing / reloading the tab with unsaved edits.
   * @param event beforeunload.
   */
  @HostListener('window:beforeunload', ['$event'])
  onBeforeUnload(event: BeforeUnloadEvent): void {
    if (this.hasUnsavedChanges) {
      event.preventDefault();
      event.returnValue = '';
    }
  }

  /** @description Drops the edit and the add form. */
  private resetForms(): void {
    this.editingId = null;
    this.editHeading = this.editContent = '';
    this.editOrigin = { heading: '', content: '' };
    this.showAddForm = false;
    this.addForPosition = null;
    this.newHeading = this.newContent = '';
  }

  // ── Loading ────────────────────────────────────────────────────────

  /**
   * @description Loads the document types (10 min cache) and opens the one of `?doc=` or the first.
   * @param slug Slug of `?doc=` (optional).
   */
  private loadDocumentTypes(slug: string | null): void {
    this.resourceCache.get('edit-legal:document-types', () => this.dataHandler.getCollection<DocumentTypeItem>('legal/document-types'), this.META_TTL_MS)
      .pipe(catchError(() => of([])))
      .subscribe(types => {
        this.documentTypes = types ?? [];
        if (this.documentTypes.length > 0 && this.activeTabId === null) {
          this.activeTabId = (this.documentTypes.find(t => t.slug === slug) ?? this.documentTypes[0]).id;
          this.refreshData();
        }
        this.cd.markForCheck();
      });
  }

  /** @description Loads the languages of all applications (10 min cache). */
  private loadLanguages(): void {
    this.resourceCache.get('edit-legal:languages', () => this.dataHandler.getCollection<any>('languages'), this.META_TTL_MS)
      .pipe(catchError(() => of([])))
      .subscribe((res: any) => {
        this.languages = (Array.isArray(res) ? res : []).map((l: any) => ({ ...l, active: l.active ?? l.is_active ?? true }));
        if (this.languages.length > 0 && !this.languages.some(l => l.code === this.activeLang)) {
          this.activeLang = this.languages[0].code;
        }
        this.refreshData();
        this.cd.markForCheck();
      });
  }

  /**
   * @description Sections of a document + language through the cache (shared by the list and
   *   the completeness check).
   */
  private fetchSections(documentTypeId: number, lang: string): Observable<DocumentSection[]> {
    return this.resourceCache.get(`edit-legal:sections:${documentTypeId}:${lang}`,
      () => this.loadAllData({ document_type_id: documentTypeId, lang }), this.SECTIONS_TTL_MS);
  }

  /** @description Invalidates the sections of the open document (every language - a move / delete changes all). */
  private invalidateSections(): void {
    if (this.activeTabId === null) return;
    for (const lang of this.languages.length ? this.languages.map(l => l.code) : [this.activeLang]) {
      this.resourceCache.invalidate(`edit-legal:sections:${this.activeTabId}:${lang}`);
    }
  }

  override refreshData(): void {
    if (this.activeTabId === null) return;
    this.fetchSections(this.activeTabId, this.activeLang).subscribe({
      next: res => {
        this.data = Array.isArray(res) ? res : [];
        this.loadFailed = false;
        this.checkCompleteness();
        this.cd.markForCheck();
      },
      error: () => {
        // a failure is not an empty document - the page offers to try again, never to add sections
        this.data = [];
        this.loadFailed = true;
        this.cd.markForCheck();
      }
    });
    this.loadStatus();
  }

  /** @description Header "Refresh" / periodic refresh: the sections and the status again. */
  override forceFullRefresh(_currentFilters: Core.FilterParams = this.defaultFilters): void {
    if (this.activeTabId === null) return;
    this.invalidateSections();
    this.refreshData();
  }

  /** @description Loads the publishing state of the open document + language. */
  loadStatus(): void {
    if (this.activeTabId === null) return;
    const typeId = this.activeTabId;
    const lang = this.activeLang;
    this.dataHandler.getQuietly<PublishStatus>(`legal/documents/${typeId}/status?lang=${lang}`).subscribe({
      next: status => {
        if (typeId !== this.activeTabId || lang !== this.activeLang) return;
        this.status = status;
        // the documents take effect by the days of the installation - an admin in another zone
        // never picks a day the server takes as past (audit 2026-12-03 U8)
        if (status.today && this.effectiveFrom < status.today) this.effectiveFrom = status.today;
        this.cd.markForCheck();
      },
      error: () => {
        this.status = null;
        this.cd.markForCheck();
      },
    });
  }

  /**
   * @description Positions of the open document missing in each language (all languages fetched
   *   through the shared cache).
   */
  private checkCompleteness(): void {
    if (this.languages.length <= 1 || this.activeTabId === null) {
      this.missingSummary = {};
      return;
    }
    const typeId = this.activeTabId;
    forkJoin(this.languages.map(lang => this.fetchSections(typeId, lang.code).pipe(
      map(res => ({ lang: lang.code, positions: new Set((Array.isArray(res) ? res : []).map(s => s.position)) })),
      catchError(() => of({ lang: lang.code, positions: new Set<number>() })),
    ))).subscribe(results => {
      const all = new Set<number>();
      results.forEach(r => r.positions.forEach(p => all.add(p)));
      const summary: Record<number, string[]> = {};
      all.forEach(pos => {
        const missing = results.filter(r => !r.positions.has(pos)).map(r => r.lang);
        if (missing.length) summary[pos] = missing;
      });
      this.missingSummary = summary;
      this.cd.markForCheck();
    });
  }

  // ── Tabs ────────────────────────────────────────────────────────────

  /**
   * @description Click on a tab of the top row: a document type (its id) or Data retention -
   *   after asking about unsaved edits.
   * @param value Value of the tab.
   */
  async selectTopTab(value: string): Promise<void> {
    if (!(await this.confirmDiscard())) { this.cd.markForCheck(); return; }
    this.resetForms();
    if (value === RETENTION_TAB) {
      this.showRetention = true;
      this.cd.markForCheck();
      return;
    }
    const wasRetention = this.showRetention;
    this.showRetention = false;
    if (+value === this.activeTabId && wasRetention) { this.cd.markForCheck(); return; }
    this.switchTab(+value);
  }

  /**
   * @description Opens another document type.
   * @param tabId Document type id.
   */
  switchTab(tabId: number): void {
    if (this.activeTabId === tabId) return;
    this.activeTabId = tabId;
    this.resetForms();
    this.closeExtras();
    this.refreshData();
  }

  /**
   * @description Opens another language - after asking about unsaved edits.
   * @param code Language code.
   */
  async switchLang(code: string): Promise<void> {
    if (this.activeLang === code) return;
    if (!(await this.confirmDiscard())) { this.cd.markForCheck(); return; }
    this.activeLang = code;
    this.resetForms();
    this.closeExtras();
    this.refreshData();
  }

  /** @description Closes the preview, the archive and the publishing messages. */
  private closeExtras(): void {
    this.status = null;
    this.showPreview = false;
    this.versionsOpen = false;
    this.openVersion = null;
    this.publishPlaceholders = [];
    this.effectiveFrom = EditLegalComponent.today();
  }

  /** Stable buttons of the document types and of the languages. */
  private readonly documentTypeButtons = new RowButtonItems();
  private readonly langButtons = new RowButtonItems();

  /** @description Tabs of the document types and Data retention last. */
  get documentTypeItems(): RowButton[] {
    const items: RowButton[] = this.documentTypes.map(type => ({ value: String(type.id), label: type.title, icon: 'file-text' as const }));
    if (this.canViewRetention) items.push({ value: RETENTION_TAB, label: this.strings.tab_retention, icon: 'clock' });
    return this.documentTypeButtons.update(items);
  }

  /** @description Active tab of the top row. */
  get activeTopTab(): string | null {
    if (this.showRetention) return RETENTION_TAB;
    return this.activeTabId === null ? null : String(this.activeTabId);
  }

  /** @description Language tabs: flag, name, number of missing sections (orange on, grey off). */
  get langItems(): RowButton[] {
    return this.langButtons.update(languageRowButtons(this.languages.map(l => ({ ...l, name: l.name ?? l.code })) as any, {
      showName: true,
      inactiveTitle: this.i18n.getValue('shared.inactive_language_title'),
      count: code => this.missingCount(code) || null,
      title: code => (this.missingCount(code) ? this.strings.lang_tab_warning_title : ''),
    }));
  }

  // ── Missing translations ───────────────────────────────────────────

  /**
   * @description Whether a language is switched on.
   * @param code Language code.
   */
  isActiveLang(code: string): boolean {
    return this.languages.find(l => l.code === code)?.active !== false;
  }

  /**
   * @description Number of sections a language lacks.
   * @param code Language code.
   */
  missingCount(code: string): number {
    return Object.values(this.missingSummary).filter(missing => missing.includes(code)).length;
  }

  /** Missing sections of the switched-on languages (the header badge). */
  get totalWarnings(): number {
    return this.languages.filter(l => l.active !== false).reduce((sum, l) => sum + this.missingCount(l.code), 0);
  }

  /** Positions the open language lacks. */
  get missingPositionsForCurrentLang(): number[] {
    return Object.keys(this.missingSummary).map(Number)
      .filter(pos => this.missingSummary[pos].includes(this.activeLang)).sort((a, b) => a - b);
  }

  /**
   * @description Switched-on / switched-off languages lacking a position.
   * @param position Position.
   */
  missingFor(position: number): { active: string[]; inactive: string[] } {
    const langs = this.missingSummary[position] ?? [];
    return { active: langs.filter(c => this.isActiveLang(c)), inactive: langs.filter(c => !this.isActiveLang(c)) };
  }

  /**
   * @description Name of a language.
   * @param code Language code.
   */
  getLangName(code: string): string {
    return this.languages.find(l => l.code === code)?.name ?? code.toUpperCase();
  }

  /**
   * @description Text with a count and the right form of a word (1 / 2-4 / 5+).
   * @param key Text with {count} and {word}.
   * @param count Number.
   * @param forms Keys of the forms [one, few, many].
   */
  plural(key: string, count: number, forms: [string, string, string]): string {
    const form = count === 1 ? forms[0] : count >= 2 && count <= 4 ? forms[1] : forms[2];
    return String(this.strings[key] ?? '').replace('{count}', String(count)).replace('{word}', this.strings[form] ?? '');
  }

  /** Text of the banner of the sections the open language lacks. */
  get missingBannerText(): string {
    return this.plural('missing_banner', this.missingPositionsForCurrentLang.length, ['section_one', 'section_few', 'section_many'])
      .replace('{lang}', this.getLangName(this.activeLang));
  }

  /** Text of the header badge. */
  get totalWarningsLabel(): string {
    return this.plural('warning_badge', this.totalWarnings, ['section_one', 'section_few', 'section_many']);
  }

  /**
   * @description Tooltip of the missing tag of a section.
   * @param position Position.
   */
  missingTagTitle(position: number): string {
    const { active, inactive } = this.missingFor(position);
    return this.strings.missing_tag_title.replace('{langs}', [...active, ...inactive].map(c => this.getLangName(c)).join(', '));
  }

  /** Subtitle of the header: only the Data retention tab explains itself (a document needs none). */
  get pageSubtitle(): string {
    return this.showRetention ? this.strings.retention_subtitle : '';
  }

  /** Name of the open document type. */
  get tabLabel(): string {
    return this.documentTypes.find(t => t.id === this.activeTabId)?.title ?? '';
  }

  // ── Editing ────────────────────────────────────────────────────────

  /**
   * @description Starts editing a section (another edit with changes asks first).
   * @param item Section.
   */
  async startEdit(item: DocumentSection): Promise<void> {
    if (this.editingId === item.id) return;
    if (!(await this.confirmDiscard())) { this.cd.markForCheck(); return; }
    this.resetForms();
    this.editingId = item.id;
    this.editHeading = item.heading ?? '';
    this.editContent = item.content ?? '';
    this.editOrigin = { heading: this.editHeading, content: this.editContent };
    this.cd.markForCheck();
  }

  /**
   * @description Details the document waits for, named in the language of the administration (after a refused
   *   publishing the ones the API returned).
   */
  get missingData(): MissingData[] {
    const names = this.status?.unresolved.length ? this.status.unresolved : this.publishPlaceholders;
    return names.map(name => {
      const known = PLACEHOLDERS[name];
      return { name, label: (known && this.strings[known.label]) || name, field: known?.field };
    });
  }

  /**
   * @description Opens the first section with a placeholder that is written straight into the text and selects it.
   * @param name Placeholder without the brackets.
   */
  async editPlaceholder(name: string): Promise<void> {
    const mark = `[${name}]`;
    const item = this.data.find(section => `${section.heading}\n${section.content}`.includes(mark));
    if (!item) return;
    this.showPreview = false;
    await this.startEdit(item);
    if (this.editingId !== item.id) return;
    setTimeout(() => {
      const area = document.getElementById(`legal-content-${item.id}`) as HTMLTextAreaElement | null;
      const start = area?.value.indexOf(mark) ?? -1;
      area?.scrollIntoView({ block: 'center' });
      area?.focus({ preventScroll: true });
      if (area && start >= 0) area.setSelectionRange(start, start + mark.length);
    });
  }

  /** @description Ends the edit without saving. */
  cancelEdit(): void {
    this.editingId = null;
    this.editOrigin = { heading: '', content: '' };
    this.cd.markForCheck();
  }

  /**
   * @description Saves the edited section; a section changed meanwhile by somebody else asks
   *   "Overwrite / Don't save".
   * @param item The edited section (its version for the conflict check).
   * @param overwrite Save without the conflict check.
   */
  saveEdit(item: DocumentSection, overwrite = false): void {
    if (!this.editHeading.trim() || !this.editContent.trim()) {
      this.alertDialog.open(this.t('shared.error'), this.strings.add_required_error, 'warning');
      return;
    }
    this.saving = true;
    const payload: Record<string, unknown> = { heading: this.editHeading, content: this.editContent };
    if (!overwrite && item.updated_at) payload['expected_updated_at'] = item.updated_at;
    this.dataHandler.putQuietly<DocumentSection>(`${this.apiEndpoint}/${item.id}`, payload).subscribe({
      next: () => {
        this.saving = false;
        this.cancelEdit();
        this.afterChange(this.strings.save_success);
      },
      error: async err => {
        this.saving = false;
        this.cd.markForCheck();
        if (err?.status === 409) {
          const overwriteIt = await this.confirmDialog.open(this.strings.conflict_title, this.strings.conflict_message, {
            confirm: this.strings.conflict_overwrite,
            cancel: this.strings.conflict_discard,
          });
          if (overwriteIt) {
            this.saveEdit(item, true);
          } else {
            this.cancelEdit();
            this.invalidateSections();
            this.refreshData();
          }
          return;
        }
        this.alertDialog.open(this.t('shared.error'), this.strings.save_error, 'danger');
      }
    });
  }

  /**
   * @description After a change of the draft: invalidates the cache, reloads the sections and the
   *   status and confirms with a short notice.
   * @param message Success text.
   */
  private afterChange(message: string): void {
    this.invalidateSections();
    this.refreshData();
    this.alertDialog.open(this.t('shared.success'), message, 'success');
  }

  /**
   * @description Moves a section one place up / down (in every language).
   * @param item Section.
   * @param direction up | down.
   */
  async move(item: DocumentSection, direction: 'up' | 'down'): Promise<void> {
    if (!(await this.confirmDiscard())) return;
    this.resetForms();
    this.dataHandler.post(`${this.apiEndpoint}/${item.id}/move`, { direction }).subscribe({
      next: () => {
        this.invalidateSections();
        this.refreshData();
      },
    });
  }

  /**
   * @description Opens the add form - at the end, or for a position another language has.
   * @param position Position to fill (a translation), optional.
   */
  async openAddForm(position?: number): Promise<void> {
    if (!(await this.confirmDiscard())) return;
    this.resetForms();
    this.showAddForm = true;
    this.addForPosition = position ?? null;
    this.cd.markForCheck();
    setTimeout(() => document.getElementById('add-form-anchor')?.scrollIntoView({ behavior: 'smooth', block: 'start' }), 50);
  }

  /** @description Closes the add form. */
  cancelAdd(): void {
    this.showAddForm = false;
    this.addForPosition = null;
    this.newHeading = this.newContent = '';
    this.cd.markForCheck();
  }

  /** @description Adds the new section (to the end unless filling a position). */
  submitAdd(): void {
    if (!this.newHeading.trim() || !this.newContent.trim()) {
      this.alertDialog.open(this.t('shared.error'), this.strings.add_required_error, 'warning');
      return;
    }
    if (this.activeTabId === null) return;
    this.saving = true;
    const payload: Record<string, unknown> = { document_type_id: this.activeTabId, heading: this.newHeading, content: this.newContent, lang: this.activeLang };
    if (this.addForPosition) payload['position'] = this.addForPosition;
    this.dataHandler.post(this.apiEndpoint, payload).subscribe({
      next: () => {
        this.saving = false;
        this.cancelAdd();
        this.afterChange(this.strings.add_success);
      },
      error: () => {
        this.saving = false;
        this.cd.markForCheck();
      }
    });
  }

  /**
   * @description Deletes a section in every language (after a confirmation naming them).
   * @param item Section.
   */
  async confirmDelete(item: DocumentSection): Promise<void> {
    const langs = this.languages.map(l => l.code).filter(code => !(this.missingSummary[item.position] ?? []).includes(code));
    const confirmed = await this.confirmDialog.open(this.strings.delete_confirm_title,
      this.strings.delete_confirm_message.replace('{heading}', item.heading).replace('{langs}', (langs.length ? langs : [this.activeLang]).map(c => this.getLangName(c)).join(', ')));
    if (!confirmed) return;
    this.dataHandler.delete(`${this.apiEndpoint}/${item.id}`).subscribe({
      next: () => {
        if (this.editingId === item.id) this.cancelEdit();
        this.afterChange(this.strings.delete_success);
      },
    });
  }

  /**
   * @description Number of rows of a text field (grows with the text, 4 to 24).
   * @param text Content.
   */
  rowsFor(text: string): number {
    return Math.min(24, Math.max(4, (text ?? '').split('\n').length + Math.ceil((text ?? '').length / 110)));
  }

  // ── Publishing ─────────────────────────────────────────────────────

  /** Today of the installation (minimum of the effective day); the local day until the status loads. */
  get minEffectiveFrom(): string {
    return this.status?.today ?? EditLegalComponent.today();
  }

  /** The draft can be published (sections, no placeholder without a value, a change or another day). */
  get canPublish(): boolean {
    const s = this.status;
    return !!s && s.sections_count > 0 && s.unresolved.length === 0 && !this.publishing && !!this.effectiveFrom
      && (s.draft_changed || !s.current || s.versions[0]?.effective_from !== this.effectiveFrom);
  }

  /**
   * @description Publishes the draft as a new version from the chosen day - after a confirmation.
   */
  async publish(): Promise<void> {
    if (!this.canPublish || this.activeTabId === null) return;
    if (!(await this.confirmDiscard())) return;
    const confirmed = await this.confirmDialog.open(this.strings.publish_confirm_title,
      this.strings.publish_confirm_message.replace('{doc}', this.tabLabel).replace('{lang}', this.getLangName(this.activeLang))
        .replace('{date}', this.formatDay(this.effectiveFrom)), { confirm: this.strings.publish_button, cancel: this.strings.cancel_button });
    if (!confirmed) return;
    this.publishing = true;
    this.publishPlaceholders = [];
    this.cd.markForCheck();
    this.dataHandler.postQuietly<VersionSummary>(`legal/documents/${this.activeTabId}/publish`, { lang: this.activeLang, effective_from: this.effectiveFrom }).subscribe({
      next: version => {
        this.publishing = false;
        this.loadStatus();
        this.alertDialog.open(this.t('shared.success'),
          this.strings.publish_success.replace('{version}', String(version.version)).replace('{date}', this.formatDay(version.effective_from)), 'success');
        this.cd.markForCheck();
      },
      error: err => {
        this.publishing = false;
        const code = err?.error?.code;
        if (code === 'placeholders') this.publishPlaceholders = err.error.placeholders ?? [];
        const text = String(this.strings['publish_error_' + code] ?? this.strings.publish_error).replace('{today}', this.formatDay(this.minEffectiveFrom));
        this.alertDialog.open(this.t('shared.error'), text, 'danger');
        this.loadStatus();
        this.cd.markForCheck();
      },
    });
  }

  /** @description Shows / hides the preview of what would be published. */
  async togglePreview(): Promise<void> {
    if (!this.showPreview && !(await this.confirmDiscard())) return;
    if (!this.showPreview) this.resetForms();
    this.showPreview = !this.showPreview;
    this.cd.markForCheck();
  }

  /**
   * @description Opens an archived version with its wording (again = closes it).
   * @param version Summary.
   */
  toggleVersion(version: VersionSummary): void {
    if (this.openVersion?.id === version.id) {
      this.openVersion = null;
      this.cd.markForCheck();
      return;
    }
    this.dataHandler.get<OpenVersion>(`legal/document-versions/${version.id}`).subscribe(full => {
      this.openVersion = full;
      this.cd.markForCheck();
    });
  }

  /**
   * @description Saves a published version as a PDF.
   * @param version Summary.
   */
  downloadPdf(version: VersionSummary): void {
    if (this.pdfOf !== null) return;
    this.pdfOf = version.id;
    const slug = this.documentTypes.find(t => t.id === this.activeTabId)?.slug ?? 'document';
    this.http.get(`${environment.base_api_url}/legal/document-versions/${version.id}/pdf`, { responseType: 'blob', observe: 'response' })
      .pipe(finalize(() => { this.pdfOf = null; this.cd.markForCheck(); }))
      .subscribe({
        next: res => saveBlob(res.body!, /filename="([^"]+)"/.exec(res.headers.get('Content-Disposition') ?? '')?.[1]
          ?? `${slug}-v${version.version}-${version.lang}.pdf`),
        error: () => this.alertDialog.open(this.t('shared.error'), this.strings.pdf_error, 'danger'),
      });
  }

  /**
   * @description d.m.yyyy of a Y-m-d day.
   * @param day Y-m-d.
   */
  formatDay(day: string | null | undefined): string {
    const [y, m, d] = String(day ?? '').split('-');
    return y && m && d ? `${+d}. ${+m}. ${y}` : '';
  }

  /** Sections of the preview as the public page draws them. */
  get previewSections(): { id: number; heading: string; content: string }[] {
    return (this.status?.preview ?? []).map((s, i) => ({ id: i + 1, heading: s.heading ?? '', content: s.content }));
  }

  /** Sections of the open archived version. */
  get openVersionSections(): { id: number; heading: string; content: string }[] {
    return (this.openVersion?.sections ?? []).map((s, i) => ({ id: i + 1, heading: s.heading ?? '', content: s.content }));
  }

  trackById(_: number, item: DocumentSection): number {
    return item.id;
  }
}
