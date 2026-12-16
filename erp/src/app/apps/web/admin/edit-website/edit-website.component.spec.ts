/**
 * @file edit-website.component.spec.ts
 * @path src/app/apps/web/admin/edit-website/edit-website.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of EditWebsiteComponent – the translation editor of the public web
 *   (module 'web'). The page only configures BaseTranslationEditorComponent, so the tests check
 *   the configuration through the real editor behaviour: languages and translations of the
 *   'web' module, missing keys against the Czech reference, editing and saving, the
 *   'web-edit-website-update' permission, adding / deleting / toggling languages, JSON upload, the
 *   "Page titles" tab (PageTitlesEditorComponent of the web pages) and the FAQ / Jobs tabs
 *   (FaqEditorComponent, JobsEditorComponent - created on the first open, kept when hidden).
 * @dependencies
 * - src/testing/admin-test-helpers.ts (DataHandler spy, permission stub, alert spy, i18n stub),
 *   ResourceCacheService (real)
 */

import { ComponentFixture, TestBed, fakeAsync, flush, discardPeriodicTasks } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { By } from '@angular/platform-browser';
import { Router } from '@angular/router';
import { EmbedPlacementsEditorComponent } from '../../../../admin/components/embed-placements/embed-placements-editor.component';
import { MediaSlotsEditorComponent } from '../../../../admin/components/media-slots/media-slots-editor.component';
import { PageTitlesEditorComponent } from '../../../../admin/components/page-titles-editor/page-titles-editor.component';
import { EditWebsiteComponent } from './edit-website.component';
import { TranslationLanguagesComponent } from '../../../../admin/components/translation-editor/translation-languages/translation-languages.component';
import { FaqEditorComponent } from './content-editors/faq-editor/faq-editor.component';
import { JobsEditorComponent } from './content-editors/jobs-editor/jobs-editor.component';
import { ReferencesEditorComponent } from './content-editors/references-editor/references-editor.component';
import { KnowledgeBaseEditorComponent } from './content-editors/knowledge-base-editor/knowledge-base-editor.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';
import { switchCorePage, useAllCorePages } from '../../../../../testing/core-pages';

describe('EditWebsiteComponent', () => {
  useAllCorePages();
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<EditWebsiteComponent>;
  let component: EditWebsiteComponent;
  /** The languages component of the page (window "Jazyky"). */
  const langs = (): TranslationLanguagesComponent => fixture.debugElement.query(By.directive(TranslationLanguagesComponent)).componentInstance;

  const languages = [{ code: 'cz', name: 'Čeština', active: true, isBuiltIn: true }, { code: 'en', name: 'English', active: true }];
  const cz = { home: { title: 'Domů', cta: 'Kontakt' }, footer: 'Patička' };
  const en = { home: { title: 'Home', cta: '' }, extra: 'Only EN' };

  /** DataHandler.get / getQuietly (the texts) answers: languages and translations per language of the 'web' module. */
  const answer = (overrides: Record<string, any> = {}) => {
    const route = (url: string) => {
      if (url in overrides) return overrides[url];
      if (url === 'languages/web') return of(JSON.parse(JSON.stringify(languages)));
      // the central languages (Core → Jazyky) the window of adding chooses from
      if (url === 'languages') return of([...JSON.parse(JSON.stringify(languages)), { code: 'sk', name: 'Slovenčina', active: false }]);
      if (url === 'translations/web/cz') return of(JSON.parse(JSON.stringify(cz)));
      if (url === 'translations/web/en') return of(JSON.parse(JSON.stringify(en)));
      if (url === 'embeds/web') return of({ can_update: true, pages: [{ key: 'home', label_i18n: { cz: 'Úvod' } }], items: [], placements: [] });
      if (url === 'media/web') return of({ can_update: true, slots: [
        { key: 'home.hero', type: 'image', page: 'home', width: 1600, height: 971, max_kb: 10240, default: 'assets/images/home/hero.webp', media: null },
        { key: 'services.main', type: 'image', page: 'services', width: 1600, height: 700, max_kb: 10240, default: 'assets/images/services/main.svg', media: null },
      ] });
      return throwError(() => ({ status: 404 }));
    };
    (ctx.dataHandler as any).get.and.callFake(route);
    (ctx.dataHandler as any).getQuietly.and.callFake(route);
  };

  const setup = async (granted: string[] | 'all' = 'all') => {
    localStorage.removeItem('jsw_languages');
    ctx = createAdminTestContext({ granted });
    answer();
    await TestBed.configureTestingModule({ imports: [EditWebsiteComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(EditWebsiteComponent);
    component = fixture.componentInstance;
  };

  beforeEach(async () => { await setup(); });
  afterEach(() => { fixture.destroy(); localStorage.removeItem('jsw_languages'); });

  /**
   * @description The page is configured for the 'web' module and the 'edit-website' texts.
   * @input  t('page_title'); ngOnInit()
   * @output 'edit-website.page_title'; get('languages/web'), getQuietly('translations/web/cz'); languages cz, en
   */
  it('loads the languages and translations of the web module', fakeAsync(() => {
    expect(component.t('page_title')).toBe('edit-website.page_title');
    component.ngOnInit();
    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('languages/web');
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledWith('translations/web/cz');
    expect(component.languages.map(l => l.code)).toEqual(['cz', 'en']);
    expect(component.currentLang).toBe('cz');
    expect(component.totalCount).toBe(3);
    expect(JSON.parse(localStorage.getItem('jsw_languages')!)[0].code).toBe('cz');
    flush();
  }));

  /**
   * @description Another language is compared with the Czech reference: empty values are missing, extra keys are kept.
   * @input  loadLang('en'): home.title 'Home', home.cta '', extra 'Only EN'; cz has home.title, home.cta, footer
   * @output 4 keys; missing home.cta and footer (missingCount 2); filledCount 2; filterMissing → 2 keys
   */
  it('marks keys missing against the Czech reference', fakeAsync(() => {
    component.ngOnInit();
    component.loadLang('en');
    expect(component.flattenedKeys.map(k => k.path)).toEqual(['home.title', 'home.cta', 'footer', 'extra']);
    expect(component.missingCount).toBe(2);
    expect(component.filledCount).toBe(2);
    component.filterMissing();
    expect(component.filteredKeys.map(k => k.path)).toEqual(['home.cta', 'footer']);
    expect(component.getCurrentLangMeta()?.name).toBe('English');
    flush();
  }));

  /**
   * @description Search matches key paths and values (case-insensitive); reset shows everything.
   * @input  searchQuery 'KONTAKT'; applyFilter(); resetFilter()
   * @output filtered ['home.cta']; after reset 3 keys
   */
  it('searches in keys and values', fakeAsync(() => {
    component.ngOnInit();
    component.searchQuery = 'KONTAKT';
    component.applyFilter();
    expect(component.filteredKeys.map(k => k.path)).toEqual(['home.cta']);
    component.resetFilter();
    expect(component.filteredKeys.length).toBe(3);
    flush();
  }));

  /**
   * @description Editing a value updates the nested translation object and marks the page dirty.
   * @input  updateValue('home.cta', ''), updateValue('new.deep.key', 'x')
   * @output home.cta missing; translations.new.deep.key 'x'; isDirty true
   */
  it('edits values in the nested translations', fakeAsync(() => {
    component.ngOnInit();
    component.updateValue('home.cta', '');
    component.updateValue('new.deep.key', 'x');
    expect(component.flattenedKeys.find(k => k.path === 'home.cta')!.missing).toBeTrue();
    expect(component.translations.new.deep.key).toBe('x');
    expect(component.isDirty).toBeTrue();
    flush();
  }));

  /**
   * @description Saving posts the changed texts to the web module and clears the dirty flag.
   * @input  updateValue('footer', 'Nová'); onSubmit()
   * @output postQuietly('save_translations/web', { lang: 'cz', changes: [{ path: 'footer', value: 'Nová', base: 'Patička' }] }); isDirty false; success alert
   */
  it('saves the translations of the current language', fakeAsync(() => {
    component.ngOnInit();
    component.updateValue('footer', 'Nová');
    component.onSubmit();
    expect((ctx.dataHandler as any).postQuietly).toHaveBeenCalledWith('save_translations/web',
      { lang: 'cz', changes: [{ path: 'footer', value: 'Nová', base: 'Patička' }] });
    expect(component.isDirty).toBeFalse();
    expect(ctx.alert.open).toHaveBeenCalledWith('edit-website.admin_title', 'edit-website.translations_saved_message', 'success');
    flush();
  }));

  /**
   * @description A failed save keeps the changes and reports the error once (the quiet POST - no
   *   second, general window).
   * @input  postQuietly fails; onSubmit()
   * @output one alert ('shared.error', 'edit-website.save_failed_message', 'danger'); isDirty still true
   */
  it('reports a failed save', fakeAsync(() => {
    component.ngOnInit();
    component.updateValue('footer', 'Nová');
    (ctx.dataHandler as any).postQuietly.and.returnValue(throwError(() => new Error('x')));
    component.onSubmit();
    expect(ctx.alert.open).toHaveBeenCalledOnceWith('shared.error', 'edit-website.save_failed_message', 'danger');
    expect(component.isDirty).toBeTrue();
    flush();
  }));

  /**
   * @description Without 'web-edit-website-update' nothing can be saved.
   * @input  granted ['web-edit-website-view']; onSubmit()
   * @output canUpdate false; post not called
   */
  it('requires the web-edit-website-update permission to save', fakeAsync(async () => {
    fixture.destroy();
    TestBed.resetTestingModule();
    await setup(['web-edit-website-view']);
    component.ngOnInit();
    component.onSubmit();
    expect(component.canUpdate).toBeFalse();
    expect((ctx.dataHandler as any).postQuietly).not.toHaveBeenCalled();
    flush();
  }));

  /**
   * @description A language without a translation file starts as an empty copy of the Czech keys.
   * @input  languages cz, de; translations/web/de → 404; loadLang('de')
   * @output 3 keys, all missing; info alert 'edit-website.translations_not_found_message'
   */
  it('starts an empty translation when the file does not exist', fakeAsync(() => {
    component.ngOnInit();
    component.loadLang('de');
    expect(component.totalCount).toBe(3);
    expect(component.missingCount).toBe(3);
    expect(ctx.alert.open).toHaveBeenCalledWith('edit-website.info_title', 'edit-website.translations_not_found_message', 'info');
    flush();
  }));

  /**
   * @description When the language list cannot be loaded, the last list from localStorage (or Czech only) is used.
   * @input  languages request fails; localStorage holds [{ code: 'sk' }]; then nothing stored
   * @output languages ['sk']; then ['cz'] (built-in)
   */
  it('falls back to the stored or built-in languages', fakeAsync(() => {
    answer({ 'languages/web': throwError(() => new Error('x')) });
    spyOn(console, 'error');
    localStorage.setItem('jsw_languages', JSON.stringify([{ code: 'sk', name: 'Slovenčina', active: true }]));
    component.ngOnInit();
    expect(component.languages.map(l => l.code)).toEqual(['sk']);
    localStorage.removeItem('jsw_languages');
    component.ngOnInit();
    expect(component.languages.map(l => l.code)).toEqual(['cz']);
    flush();
  }));

  /**
   * @description A new language is one of the central languages the web does not offer yet: no
   *   choice / a language already offered / an unknown one are refused in the window; a chosen
   *   one is offered switched off (codes and states only).
   * @input  confirmAddLang() with '' / 'en' / 'xx'; then 'sk'
   * @output choose_language_error ×3, no POST; then postQuietly('languages/web', FormData)
   *   [{cz on}, {en on}, {sk off}]; current 'sk'; the window closed
   */
  it('adds one of the central languages', fakeAsync(() => {
    component.ngOnInit();
    component.openAddForm();
    expect(component.catalogChoices.map(l => l.code)).toEqual(['sk']);
    for (const code of ['', 'en', 'xx']) {
      component.newLangCode = code;
      component.confirmAddLang();
      expect(component.addFormError).toBe('edit-website.choose_language_error');
    }
    expect((ctx.dataHandler as any).postQuietly).not.toHaveBeenCalled();
    component.newLangCode = 'sk';
    component.confirmAddLang();
    const [url, fd] = (ctx.dataHandler as any).postQuietly.calls.mostRecent().args;
    expect(url).toBe('languages/web');
    expect(JSON.parse((fd as FormData).get('languages') as string)).toEqual([{ code: 'cz', active: true }, { code: 'en', active: true }, { code: 'sk', active: false }]);
    expect(component.currentLang).toBe('sk');
    expect(component.showAddForm).toBeFalse();
    flush();
  }));

  /**
   * @description Deleting the current language switches back to Czech and reloads the list.
   * @input  loadLang('en'); askDeleteLang(en); confirmDeleteLang()
   * @output delete('languages/web/en'); currentLang 'cz'; langToDelete null
   */
  it('deletes a language', fakeAsync(() => {
    component.ngOnInit();
    component.loadLang('en');
    component.askDeleteLang(component.languages[1]);
    component.confirmDeleteLang();
    expect((ctx.dataHandler as any).delete).toHaveBeenCalledWith('languages/web/en');
    expect(component.currentLang).toBe('cz');
    expect(component.langToDelete).toBeNull();
    flush();
  }));

  /**
   * @description A failed toggle of the active flag is rolled back.
   * @input  the quiet POST fails; toggleLangActive(en)
   * @output en.active true again; alert 'edit-website.toggle_failed_error'
   */
  it('rolls back a failed language toggle', fakeAsync(() => {
    component.ngOnInit();
    (ctx.dataHandler as any).postQuietly.and.returnValue(throwError(() => new Error('x')));
    component.toggleLangActive(component.languages[1]);
    expect(component.languages[1].active).toBeTrue();
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'edit-website.toggle_failed_error', 'danger');
    flush();
  }));

  /**
   * @description The page renders the language tabs and the key statistics.
   * @input  detectChanges() after loading
   * @output text contains 'English' and 'edit-website.page_title'
   */
  it('renders the editor', fakeAsync(() => {
    fixture.detectChanges();
    flush();
    fixture.detectChanges();
    const text = fixture.nativeElement.textContent;
    expect(text).toContain('edit-website.page_title');
    expect(text).toContain('English');
    discardPeriodicTasks();
  }));

  /**
   * @description Calmer actions (`compactActions`, pilot on this page): the JSON download /
   *   upload are in the "⋯ Akce" menu of the page header, not in the sticky bar - it keeps only
   *   the save button, labelled with the count of the changed texts; the menu items run the
   *   download / upload; saving clears the count; the phone save bar exists only with changes.
   * @input  render; updateValue ×2 (two texts, one twice); onSubmit()
   * @output the "Jazyky" button in the header (no Akce menu), no JSON buttons in .ew-topbar; no .ew-savebar; label
   *   'edit-website.save_changes_count' (the page section first) with 2 changes; .ew-savebar present;
   *   after save 0 changes and no .ew-savebar
   */
  it('keeps the rare JSON actions in the menu and only the save button in the bar', fakeAsync(() => {
    fixture.detectChanges();
    flush();
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const view = fixture.debugElement.query(By.css('app-translation-editor-view')).componentInstance;
    expect(view.compactActions).toBeTrue();
    // On a phone the parts of the page are a drop-down.
    const tabs = fixture.debugElement.query(By.css('app-row-button-builder.ew-page-tabs')).componentInstance;
    expect(tabs.phoneSelect).toBeTrue();
    expect(tabs.othersHint).toBe('edit-website.tabs_others_waiting');
    expect(el.querySelector('app-page-header .ew-langs-btn')).not.toBeNull();
    expect(el.querySelector('app-page-header app-action-menu-builder')).toBeNull();
    expect(el.querySelectorAll('.ew-topbar-right .ew-btn--ghost').length).toBe(0);
    expect(el.querySelector('.ew-savebar')).toBeNull();

    component.updateValue('footer', 'Nová');
    component.updateValue('home.title', 'Úvod');
    component.updateValue('footer', 'Novější');
    fixture.detectChanges();
    expect(component.changedPaths.size).toBe(2);
    expect(view.saveLabel).toBe('edit-website.save_changes_count');
    expect(el.querySelector('.ew-savebar')).not.toBeNull();

    component.onSubmit();
    flush();
    fixture.detectChanges();
    expect(component.changedPaths.size).toBe(0);
    expect(el.querySelector('.ew-savebar')).toBeNull();
    discardPeriodicTasks();
  }));

  /**
   * @description Everything about the languages in one window behind the "Jazyky" button: the
   *   tabs only switch the language (no small action icons); a row per language with its state;
   *   the main language can only download / upload its JSON; download fetches the SAVED JSON of
   *   any language and the row of the open language with unsaved edits says so; turning on / off
   *   stays in the window; upload / delete / a new language open their own window above it and
   *   the window stays open.
   * @input  render; openManage(); edit a text; download CZ and EN; toggle EN; upload EN; reopen,
   *   delete EN; add
   * @output no .ew-lang-tab-actions, no letter stand-ins (codes CZ, EN), no "+ Přidat jazyk" tab;
   *   2 rows - CZ main with
   *   [download, upload], EN with 4 actions;
   *   note only in the CZ row after the edit; getQuietly('translations/web/cz') + ('translations/web/en')
   *   and 2 files; toggleLangActive(EN), openUploadModal('en'), askDeleteLang(EN), openAddForm() -
   *   the window open after each
   */
  it('manages the languages and their JSON in one window', fakeAsync(() => {
    fixture.detectChanges();
    flush();
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const view = fixture.debugElement.query(By.css('app-translation-editor-view')).componentInstance;
    expect(el.querySelectorAll('.ew-lang-tab').length).toBeGreaterThan(1);
    expect(el.querySelector('.ew-lang-tab-actions')).toBeNull();
    // A language without a flag shows only its code - no letter stand-in next to it.
    expect(el.querySelector('.ew-lang-tab .ew-lang-icon-placeholder')).toBeNull();
    expect(Array.from(el.querySelectorAll('.ew-lang-tab .ew-lang-tab-code')).map(c => c.textContent!.trim()).slice(0, 2)).toEqual(['CZ', 'EN']);
    expect(el.querySelector('.ew-lang-panel')!.classList).toContain('ew-lang-panel--compact');
    // The row only switches the language - adding one is in the window.
    expect(el.querySelector('.ew-lang-tab--add')).toBeNull();

    (el.querySelector('.ew-langs-btn:not(.ew-editor-btn)') as HTMLButtonElement).click();
    fixture.detectChanges();
    // The window lives in the document body (AdminModalComponent moves itself there).
    const rows = () => Array.from(document.querySelectorAll('.ew-manage-row')) as HTMLElement[];
    expect(rows().length).toBe(2);
    expect(rows()[0].querySelector('.ew-manage-state')!.textContent!.trim()).toBe('edit-website.built_in_label');
    expect(rows()[0].querySelectorAll('.ew-manage-actions button').length).toBe(2);
    expect(rows()[1].querySelectorAll('.ew-manage-actions button').length).toBe(4);
    expect(document.querySelector('.ew-manage-note')).toBeNull();
    expect(document.querySelector('.ew-manage-row .ew-lang-icon-placeholder')).toBeNull();

    component.updateValue('footer', 'Nová');
    (component as any).cd.markForCheck();
    fixture.detectChanges();
    expect(rows()[0].querySelector('.ew-manage-note')).not.toBeNull();
    expect(rows()[1].querySelector('.ew-manage-note')).toBeNull();

    const files: string[] = [];
    spyOn(HTMLAnchorElement.prototype, 'click').and.callFake(function (this: HTMLAnchorElement) { files.push(this.download); });
    (ctx.dataHandler as any).getQuietly.calls.reset();
    langs().manageDownload(component.languages[0]);
    langs().manageDownload(component.languages[1]);
    flush();
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledWith('translations/web/cz');
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledWith('translations/web/en');
    expect(files).toEqual(['cz.json', 'en.json']);

    const en = component.languages.find(l => l.code === 'en')!;
    spyOn(component, 'toggleLangActive');
    spyOn(component, 'openUploadModal');
    spyOn(component, 'askDeleteLang');
    spyOn(component, 'openAddForm');
    langs().manageToggle(en);
    expect(component.toggleLangActive).toHaveBeenCalledWith(en);
    expect(view.manageOpen).toBeTrue();
    langs().manageUpload(en);
    expect(component.openUploadModal).toHaveBeenCalledWith('en');
    expect(view.manageOpen).toBeTrue();
    langs().manageDelete(en);
    expect(component.askDeleteLang).toHaveBeenCalledWith(en);
    expect(view.manageOpen).toBeTrue();
    langs().manageAdd();
    expect(component.openAddForm).toHaveBeenCalled();
    expect(view.manageOpen).toBeTrue();
    discardPeriodicTasks();
  }));

  /**
   * @description A window opened from "Spravovat jazyky" lies above it (prompt level) and the
   *   window stays: a delete cancelled by mistake (Zrušit or Escape) and a closed "Přidat jazyk"
   *   come back to the list; Escape closes only the top window.
   * @input  render; open the window; delete EN → Zrušit; delete EN → Escape; add → close
   * @output the confirmation on the prompt level above the window; after each: the confirmation /
   *   form gone, the window and its 2 rows still there
   */
  it('keeps the languages window open under its own windows', fakeAsync(() => {
    fixture.detectChanges();
    flush();
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const view = fixture.debugElement.query(By.css('app-translation-editor-view')).componentInstance;
    const en = component.languages.find(l => l.code === 'en')!;
    const rows = () => document.querySelectorAll('.ew-manage-row').length;
    const overlays = () => Array.from(document.querySelectorAll('.am-overlay')) as HTMLElement[];
    (el.querySelector('.ew-langs-btn:not(.ew-editor-btn)') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(rows()).toBe(2);

    langs().manageDelete(en);
    (component as any).cd.markForCheck();
    fixture.detectChanges();
    expect(overlays().length).toBe(2);
    expect(overlays().some(o => o.getAttribute('data-level') === 'prompt')).toBeTrue();
    component.cancelDelete();
    (component as any).cd.markForCheck();
    fixture.detectChanges();
    expect(component.langToDelete).toBeNull();
    expect(view.manageOpen).toBeTrue();
    expect(rows()).toBe(2);

    langs().manageDelete(en);
    (component as any).cd.markForCheck();
    fixture.detectChanges();
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    (component as any).cd.markForCheck();
    fixture.detectChanges();
    expect(component.langToDelete).toBeNull();
    expect(view.manageOpen).toBeTrue();
    expect(overlays().length).toBe(1);

    langs().manageAdd();
    (component as any).cd.markForCheck();
    fixture.detectChanges();
    expect(component.showAddForm).toBeTrue();
    component.closeAddForm();
    (component as any).cd.markForCheck();
    fixture.detectChanges();
    expect(view.manageOpen).toBeTrue();
    expect(rows()).toBe(2);
    view.closeManage();
    fixture.detectChanges();
    discardPeriodicTasks();
  }));

  /**
   * @description The statistics of the whole language are one line (not narrowed by the search)
   *   and the search row has the "Chybí" toggle: only the missing texts, combined with the search;
   *   a text filled meanwhile stays in the list until the next filtering; the toggle stays while
   *   the filter is on even when nothing is missing any more; the empty list says nothing is missing.
   * @input  render; loadLang('en'); click the toggle; search 'foot'; fill footer; clear the search;
   *   fill home.cta; click the toggle; click the toggle again (nothing missing)
   * @output .ew-stats-line (no .ew-stats) 4 / 2 / 2; toggle count 2, aria-pressed false → true,
   *   ['home.cta', 'footer']; search → ['footer']; footer filled stays; reset → ['home.cta'];
   *   langMissing 0, toggle still shown, off → 4 texts; on again → empty list with no_missing_results
   */
  it('filters the missing texts with the toggle of the search row', fakeAsync(() => {
    fixture.detectChanges();
    flush();
    component.loadLang('en');
    flush();
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const toggle = () => el.querySelector('.ew-controls .ew-missing-toggle') as HTMLButtonElement | null;
    const paths = () => component.filteredKeys.map(k => k.path);

    expect(el.querySelector('.ew-lang-panel .ew-stats')).toBeNull();
    expect(el.querySelectorAll('.ew-stats-line strong').length).toBe(3);
    expect(Array.from(el.querySelectorAll('.ew-stats-line strong')).map(n => n.textContent!.trim())).toEqual(['4', '2', '2']);
    expect(toggle()!.querySelector('.ew-missing-toggle-count')!.textContent!.trim()).toBe('2');
    expect(toggle()!.getAttribute('aria-pressed')).toBe('false');

    toggle()!.click();
    fixture.detectChanges();
    expect(component.onlyMissing).toBeTrue();
    expect(toggle()!.getAttribute('aria-pressed')).toBe('true');
    expect(paths()).toEqual(['home.cta', 'footer']);

    component.searchQuery = 'foot';
    component.applyFilter();
    expect(paths()).toEqual(['footer']);
    // the statistics follow the whole language, not the narrowed list
    expect(component.langTotal).toBe(4);

    component.updateValue('footer', 'Footer');
    expect(paths()).toEqual(['footer']);
    component.resetFilter();
    expect(paths()).toEqual(['home.cta']);

    component.updateValue('home.cta', 'Contact');
    fixture.detectChanges();
    expect(component.langMissing).toBe(0);
    expect(toggle()).not.toBeNull();
    toggle()!.click();
    fixture.detectChanges();
    expect(component.onlyMissing).toBeFalse();
    expect(paths().length).toBe(4);
    expect(toggle()).toBeNull();

    component.toggleMissing();
    fixture.detectChanges();
    expect(paths().length).toBe(0);
    expect(el.querySelector('.ew-empty')!.textContent).toContain('edit-website.no_missing_results');
    flush();
    discardPeriodicTasks();
  }));

  /**
   * @description "Zrušit změny" next to the save button (the sticky bar and the phone bar) - only
   *   with unsaved changes; it asks first; keeping the changes leaves them; confirming loads the
   *   saved texts again (no changes, no bottom bar).
   * @input  render; updateValue('footer', 'Nová'); click the discard of the bottom bar; keep;
   *   ask again; confirm
   * @output no discard buttons at first; .ew-discard-btn and .ew-savebar-discard after the edit;
   *   the confirmation open; kept → isDirty; confirmed → isDirty false, 0 changes, footer 'Patička',
   *   no .ew-savebar
   */
  it('discards the unsaved changes after a confirmation', fakeAsync(() => {
    fixture.detectChanges();
    flush();
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const view = fixture.debugElement.query(By.css('app-translation-editor-view')).componentInstance;
    expect(el.querySelector('.ew-discard-btn')).toBeNull();
    expect(el.querySelector('.ew-savebar-discard')).toBeNull();

    component.updateValue('footer', 'Nová');
    fixture.detectChanges();
    expect(el.querySelector('.ew-topbar .ew-discard-btn')).not.toBeNull();
    (el.querySelector('.ew-savebar-discard') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(view.discardOpen).toBeTrue();
    expect(document.querySelector('.am-btn--danger')).not.toBeNull();

    view.closeDiscard();
    fixture.detectChanges();
    expect(component.isDirty).toBeTrue();
    expect(component.translations.footer).toBe('Nová');

    view.askDiscard();
    view.confirmDiscard();
    flush();
    fixture.detectChanges();
    expect(view.discardOpen).toBeFalse();
    expect(component.isDirty).toBeFalse();
    expect(component.changedPaths.size).toBe(0);
    expect(component.translations.footer).toBe('Patička');
    expect(component.flattenedKeys.find(k => k.path === 'footer')!.value).toBe('Patička');
    expect(el.querySelector('.ew-savebar')).toBeNull();
    discardPeriodicTasks();
  }));

  /**
   * @description ↺ of a changed row restores its saved text without a confirmation (the other
   *   edits stay); an unchanged row has none.
   * @input  render; type into the footer row, edit home.title; click the ↺ of the footer row
   * @output 2 ↺ buttons; after the click footer 'Patička', 1 change left (home.title), 1 button
   */
  it('restores the saved text of a changed row', fakeAsync(() => {
    fixture.detectChanges();
    flush();
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('.ew-revert-btn')).toBeNull();
    // typed into the field of the row (ngModel writes the flat list before updateValue runs)
    const footerRow = Array.from(el.querySelectorAll('.ew-row')).find(row => row.querySelector('.ew-key-text')!.textContent!.includes('footer'))!;
    const field = footerRow.querySelector('.ew-edit-input') as HTMLTextAreaElement;
    field.value = 'Nová';
    field.dispatchEvent(new Event('input'));
    component.updateValue('home.title', 'Jiný');
    fixture.detectChanges();
    expect(component.changedPaths.has('footer')).toBeTrue();
    expect(el.querySelectorAll('.ew-revert-btn').length).toBe(2);
    (footerRow.querySelector('.ew-revert-btn') as HTMLButtonElement).click();
    fixture.detectChanges();
    flush();
    expect(component.translations.footer).toBe('Patička');
    expect([...component.changedPaths]).toEqual(['home.title']);
    expect(el.querySelectorAll('.ew-revert-btn').length).toBe(1);
    expect(document.querySelector('.am-overlay')).toBeNull();
    discardPeriodicTasks();
  }));

  /**
   * @description Every row shows the readable path of its text above the exact key, and the search
   *   finds texts by it too.
   * @input labels {home: 'Hlavní stránka'}, words {title: 'Titulek'}; render; search 'hlavní'
   * @output the home.title row with 'Hlavní stránka › Titulek' and the key 'home.title'; the search
   *   keeps home.title and home.cta (not footer)
   */
  it('shows and finds the readable path of the keys', fakeAsync(() => {
    const merged = ctx.i18n.getMergedSection as jasmine.Spy;
    merged.and.callFake((section: string) => section === 'translation-editor'
      ? { editor_key_words: { title: 'Titulek' } }
      : section === 'edit-website' ? { editor_key_labels: { home: 'Hlavní stránka' } } : {});
    fixture.detectChanges();
    flush();
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const row = Array.from(el.querySelectorAll('.ew-row')).find(r => r.querySelector('.ew-key-text')!.textContent!.includes('home.title'))!;
    expect(row.querySelector('.ew-key-path')!.textContent).toBe('Hlavní stránka › Titulek');
    component.searchQuery = 'hlavní';
    component.applyFilter();
    expect(component.filteredKeys.map(k => k.path)).toEqual(['home.title', 'home.cta']);
    discardPeriodicTasks();
  }));

  /**
   * @description The list of texts (`compactActions`): every row is a .ew-row (on a phone a
   *   compact row - key above the text); a key gets a break chance (<wbr>) only after its dots,
   *   its text stays the same (copying a key copies it whole) and the whole key is its title.
   * @input  render; loadLang('en'); keySegments('a.b.c')
   * @output 4 rows .ew-row; ['a.', 'b.', 'c']; key home.title → 2 <wbr> and text 'home.title',
   *   title 'home.title'
   */
  it('lays out the keys of the list for wrapping at their dots', fakeAsync(() => {
    fixture.detectChanges();
    flush();
    component.loadLang('en');
    flush();
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const view = fixture.debugElement.query(By.css('app-translation-editor-view')).componentInstance;
    expect(el.querySelectorAll('.ew-table tbody tr.ew-row').length).toBe(4);
    expect(view.keySegments('a.b.c')).toEqual(['a.', 'b.', 'c']);
    expect(view.keySegments('a.b.c')).toBe(view.keySegments('a.b.c'));
    const key = el.querySelector('.ew-table tbody tr.ew-row .ew-key-text') as HTMLElement;
    expect(key.querySelectorAll('wbr').length).toBe(2);
    expect(key.textContent!.trim()).toBe('home.title');
    expect(key.getAttribute('title')).toBe('home.title');
    flush();
    discardPeriodicTasks();
  }));

  /**
   * @description "Otevřít editor" in the page header opens the visual text editor; on a phone a
   *   notice explains it is not supported and nothing opens.
   * @input render; click the editor button (desktop); matchMedia phone, click again; OK
   * @output navigateByUrl('/admin/web/edit-website/editor') once; then the notice open, no other
   *   navigation; closed by OK
   */
  it('opens the visual text editor, on a phone only a notice', fakeAsync(() => {
    fixture.detectChanges();
    flush();
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const view = fixture.debugElement.query(By.css('app-translation-editor-view')).componentInstance;
    const router = TestBed.inject(Router);
    spyOn(router, 'navigateByUrl').and.returnValue(Promise.resolve(true));
    const button = el.querySelector('.ew-editor-btn') as HTMLButtonElement;
    expect(button).not.toBeNull();

    const media = spyOn(window, 'matchMedia').and.returnValue({ matches: false } as MediaQueryList);
    button.click();
    expect(router.navigateByUrl).toHaveBeenCalledOnceWith('/admin/web/edit-website/editor');

    media.and.returnValue({ matches: true } as MediaQueryList);
    button.click();
    fixture.detectChanges();
    expect(view.editorPhoneOpen).toBeTrue();
    expect(router.navigateByUrl).toHaveBeenCalledTimes(1);
    (document.querySelector('.am-btn--primary') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(view.editorPhoneOpen).toBeFalse();
    discardPeriodicTasks();
  }));

  /**
   * @description Leaving the page (unsavedTextsGuard - "Otevřít editor", the menu, Back): at once
   *   without unsaved edits; with edits of any tab the window asks - stay or leave without saving.
   * @input confirmLeave() clean; edit a text → confirmLeave(), Zůstat; again, Odejít bez uložení;
   *   FAQ tab dirty only
   * @output true; a promise: window open, false; then true; the FAQ tab alone also asks
   */
  it('asks before leaving the page with unsaved edits', fakeAsync(() => {
    fixture.detectChanges();
    flush();
    fixture.detectChanges();
    expect(component.confirmLeave()).toBeTrue();

    component.updateValue('footer', 'Nová');
    fixture.detectChanges();
    let answer: boolean | undefined;
    (component.confirmLeave() as Promise<boolean>).then(a => (answer = a));
    fixture.detectChanges();
    const buttons = () => Array.from(document.querySelectorAll('.am-overlay[data-level="prompt"] .am-btn')) as HTMLButtonElement[];
    expect(buttons().length).toBe(2);
    buttons()[0].click();
    flush();
    fixture.detectChanges();
    expect(answer).toBeFalse();
    expect(buttons().length).toBe(0);

    (component.confirmLeave() as Promise<boolean>).then(a => (answer = a));
    fixture.detectChanges();
    buttons()[1].click();
    flush();
    expect(answer).toBeTrue();

    component.refreshTranslations();
    flush();
    component.setTabDirty('faq', true);
    expect(component.hasUnsavedChanges).toBeTrue();
    expect(component.confirmLeave()).not.toBeTrue();
    fixture.detectChanges();
    buttons()[0].click();
    flush();
    discardPeriodicTasks();
  }));

  /**
   * @description `?tab=faq` in the address opens that tab (the editor points to a part of the
   *   content); an unknown tab is ignored.
   * @input navigate to '/?tab=faq', render; a new page with '/?tab=nope'
   * @output activeTab 'faq'; then 'translations'
   */
  it('opens the tab named in the address', fakeAsync(() => {
    const router = TestBed.inject(Router);
    router.navigateByUrl('/?tab=faq');
    flush();
    fixture.detectChanges();
    flush();
    expect(component.activeTab).toBe('faq');

    router.navigateByUrl('/?tab=nope');
    flush();
    const other = TestBed.createComponent(EditWebsiteComponent);
    other.detectChanges();
    flush();
    expect(other.componentInstance.activeTab).toBe('translations');
    other.destroy();
    discardPeriodicTasks();
  }));

  /**
   * @description The page also manages the browser titles of its own pages: the "Page titles" tab
   *   creates PageTitlesEditorComponent for the 'web' area on the first open; the translations
   *   are hidden, not destroyed; the editor stays created when switching back; its unsaved state
   *   puts a dot on the tab.
   * @input render; click the second tab; dirtyChange(true); click the first tab.
   * @output no editor at first; editor area 'web', endpoint 'web/page-titles', permission
   *   'web-edit-website-update', labels 'edit-website'; .ew-root hidden; dot shown; translations visible, editor hidden.
   */
  it('manages the page titles of its module in a tab', fakeAsync(() => {
    fixture.detectChanges();
    flush();
    const el: HTMLElement = fixture.nativeElement;
    const tabs = () => el.querySelectorAll('.ew-page-tabs .rbb-btn') as NodeListOf<HTMLButtonElement>;
    expect(tabs().length).toBe(8);
    expect(el.querySelector('app-page-titles-editor')).toBeNull();

    tabs()[1].click();
    fixture.detectChanges();
    const debug = fixture.debugElement.query(By.css('app-page-titles-editor'));
    const editor = debug.componentInstance as PageTitlesEditorComponent;
    expect([editor.area, editor.endpoint, editor.updatePermission, editor.labelSection])
      .toEqual(['web', 'web/page-titles', 'web-edit-website-update', 'edit-website']);
    expect((el.querySelector('.ew-root') as HTMLElement).style.display).toBe('none');
    expect(tabs()[1].getAttribute('aria-selected')).toBe('true');

    editor.dirtyChange.emit(true);
    fixture.detectChanges();
    expect(tabs()[1].querySelector('.rbb-dot')).not.toBeNull();

    tabs()[0].click();
    fixture.detectChanges();
    expect((el.querySelector('.ew-root') as HTMLElement).style.display).toBe('');
    expect((el.querySelector('.ew-titles-wrap') as HTMLElement).style.display).toBe('none');
    expect(fixture.debugElement.query(By.css('app-page-titles-editor')).componentInstance).toBe(editor);
    discardPeriodicTasks();
  }));

  /**
   * @description The FAQ, Jobs and References tabs create their editor on the first open, keep
   *   it (hidden) when another tab is shown and show a dot for unsaved changes.
   * @input  click FAQ, Jobs, FAQ again; jobs editor reports unsaved changes; click References,
   *   its editor reports unsaved changes.
   * @output faq editor created once (with the languages of the page) and shown / hidden; jobs
   *   editor created; dot on the Jobs tab; references editor created with the languages of the
   *   page, dot on its tab; knowledge base editor created with the languages of the page, dot on
   *   its tab.
   */
  it('manages the FAQ, the jobs, the references and the knowledge base in tabs', fakeAsync(() => {
    answer({ 'web/faq': of([]), 'web/jobs': of([]), 'web/references': of([]), 'web/knowledge-base': of([]) });
    fixture.detectChanges();
    flush();
    const el: HTMLElement = fixture.nativeElement;
    const tabs = () => el.querySelectorAll('.ew-page-tabs .rbb-btn') as NodeListOf<HTMLButtonElement>;
    expect(el.querySelector('app-faq-editor')).toBeNull();
    expect(el.querySelector('app-jobs-editor')).toBeNull();

    tabs()[2].click();
    fixture.detectChanges();
    const faq = fixture.debugElement.query(By.directive(FaqEditorComponent)).componentInstance as FaqEditorComponent;
    expect(component.activeTab).toBe('faq');
    expect(faq.languages.map(l => l.code)).toEqual(['cz', 'en']);
    expect((el.querySelector('.ew-root') as HTMLElement).style.display).toBe('none');

    tabs()[3].click();
    fixture.detectChanges();
    const jobs = fixture.debugElement.query(By.directive(JobsEditorComponent)).componentInstance as JobsEditorComponent;
    jobs.dirtyChange.emit(true);
    fixture.detectChanges();
    expect(tabs()[3].querySelector('.rbb-dot')).not.toBeNull();
    expect(tabs()[2].querySelector('.rbb-dot')).toBeNull();

    tabs()[2].click();
    fixture.detectChanges();
    expect(fixture.debugElement.query(By.directive(FaqEditorComponent)).componentInstance).toBe(faq);
    expect((fixture.debugElement.query(By.directive(JobsEditorComponent)).nativeElement.parentElement as HTMLElement).style.display).toBe('none');

    expect(el.querySelector('app-references-editor')).toBeNull();
    tabs()[4].click();
    fixture.detectChanges();
    const references = fixture.debugElement.query(By.directive(ReferencesEditorComponent)).componentInstance as ReferencesEditorComponent;
    expect(component.activeTab).toBe('references');
    expect(references.languages.map(l => l.code)).toEqual(['cz', 'en']);
    references.dirtyChange.emit(true);
    fixture.detectChanges();
    expect(tabs()[4].querySelector('.rbb-dot')).not.toBeNull();

    expect(el.querySelector('app-knowledge-base-editor')).toBeNull();
    tabs()[5].click();
    fixture.detectChanges();
    const kb = fixture.debugElement.query(By.directive(KnowledgeBaseEditorComponent)).componentInstance as KnowledgeBaseEditorComponent;
    expect(component.activeTab).toBe('knowledge_base');
    expect(kb.languages.map(l => l.code)).toEqual(['cz', 'en']);
    kb.dirtyChange.emit(true);
    fixture.detectChanges();
    expect(tabs()[5].querySelector('.rbb-dot')).not.toBeNull();
    discardPeriodicTasks();
  }));

  /**
   * @description The tab "Media" (before the last) opens the media of the public pages of the
   *   'web' module (MediaSlotsEditorComponent) only on its first open; the slots are grouped by page.
   * @input render; click the tab before the last.
   * @output no editor at first; then module 'web', labelSection 'edit-website', get('media/web'),
   *   2 groups (home, services) with one card each; the texts hidden.
   */
  it('opens the media of the public pages in the tab before the last', fakeAsync(() => {
    fixture.detectChanges();
    flush();
    const el: HTMLElement = fixture.nativeElement;
    const tabs = () => el.querySelectorAll('.ew-page-tabs .rbb-btn') as NodeListOf<HTMLButtonElement>;
    expect(el.querySelector('app-media-slots-editor')).toBeNull();

    tabs()[tabs().length - 2].click();
    fixture.detectChanges();
    const editor = fixture.debugElement.query(By.css('app-media-slots-editor')).componentInstance as MediaSlotsEditorComponent;
    expect([editor.module, editor.labelSection]).toEqual(['web', 'edit-website']);
    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('media/web');
    expect(el.querySelectorAll('.ms-editor-group').length).toBe(2);
    expect(el.querySelectorAll('app-media-slot-card').length).toBe(2);
    expect((el.querySelector('.ew-root') as HTMLElement).style.display).toBe('none');
    discardPeriodicTasks();
  }));

  /**
   * @description The last tab "Vložené prvky" opens the parts of other applications at the end of
   *   the pages of the website (EmbedPlacementsEditorComponent, module 'web') on its first open.
   * @input render; click the last tab.
   * @output no editor at first; then module 'web', get('embeds/web'), the pages of the answer; the texts hidden.
   */
  it('opens the embedded parts of the pages in the last tab', fakeAsync(() => {
    fixture.detectChanges();
    flush();
    const el: HTMLElement = fixture.nativeElement;
    const tabs = () => el.querySelectorAll('.ew-page-tabs .rbb-btn') as NodeListOf<HTMLButtonElement>;
    expect(el.querySelector('app-embed-placements-editor')).toBeNull();

    tabs()[tabs().length - 1].click();
    fixture.detectChanges();
    const editor = fixture.debugElement.query(By.css('app-embed-placements-editor')).componentInstance as EmbedPlacementsEditorComponent;
    expect(editor.module).toBe('web');
    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('embeds/web');
    expect(el.querySelectorAll('.ep-page').length).toBe(1);
    expect((el.querySelector('.ew-root') as HTMLElement).style.display).toBe('none');
    discardPeriodicTasks();
  }));

  /**
   * @description Without the core page Jazyky the texts are edited only in Czech: no window of the
   *   languages (neither by its address) and no row of them; the completeness is not asked for.
   * @input languages off; the page opened again with the only language cz; openTabOfUrl ?languages=open.
   * @output No "Jazyky" button, no .ew-lang-tabs, languagesWindowRequested false; no GET of
   *   languages/web/completeness; the texts and their statistics stay.
   */
  it('has nothing to choose without the page of the languages', fakeAsync(() => {
    fixture.destroy();
    TestBed.resetTestingModule();
    switchCorePage('languages', false);
    setup();
    flush();
    fixture = TestBed.createComponent(EditWebsiteComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    flush();
    (component as any).openTabOfUrl(new Map([['languages', 'open']]));
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    expect(component.hasLanguages).toBeFalse();
    expect(component.languagesWindowRequested).toBeFalse();
    expect(el.querySelector('.ew-langs-btn:not(.ew-editor-btn)')).toBeNull();
    expect(el.querySelector('.ew-lang-tabs')).toBeNull();
    expect(el.querySelector('.ew-stats-line')).not.toBeNull();
    expect((ctx.dataHandler as any).getQuietly).not.toHaveBeenCalledWith('languages/web/completeness');
    discardPeriodicTasks();
  }));
});
