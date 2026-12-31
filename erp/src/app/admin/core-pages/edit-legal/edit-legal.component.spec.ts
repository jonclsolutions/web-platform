/**
 * @file edit-legal.component.spec.ts
 * @path src/app/admin/core-pages/edit-legal/edit-legal.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of EditLegalComponent - the draft of the legal documents per language
 *   and their published versions: tabs, languages (switched-off ones grey), missing sections,
 *   one edit at a time with the conflict question (409), the unsaved-edit guard, moving, adding,
 *   deleting in every language, publishing from a day (422 codes), the preview, the version
 *   archive, the load error and the Data retention tab.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (DataHandler spy, confirm/alert spies, i18n stub),
 *   ResourceCacheService (real)
 */

import { HttpTestingController } from '@angular/common/http/testing';
import { ComponentFixture, TestBed, fakeAsync, flush, flushMicrotasks, discardPeriodicTasks, tick } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { EditLegalComponent, PublishStatus } from './edit-legal.component';
import { ActivatedRoute, convertToParamMap } from '@angular/router';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('EditLegalComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<EditLegalComponent>;
  let component: EditLegalComponent;

  const types = [{ id: 1, slug: 'tos', title: 'Terms' }, { id: 2, slug: 'gdpr', title: 'Privacy' }];
  const languages = [{ code: 'cz', name: 'Čeština', active: true }, { code: 'en', name: 'English', active: true }, { code: 'de', name: 'Deutsch', active: false }];
  /** sections[typeId][lang] */
  let sections: Record<number, Record<string, any[]>>;
  let status: PublishStatus;

  const version = (id: number, n: number, day: string) => ({
    id, version: n, lang: 'cz', effective_from: day, published_at: '2026-11-01T10:00:00Z', published_by: 'Admin', hash: 'h' + id, auto_numbering: true,
  });

  beforeEach(async () => {
    sections = {
      1: {
        cz: [
          { id: 11, document_type_id: 1, position: 1, heading: 'Úvod', content: 'a', updated_at: '2026-11-01T10:00:00Z' },
          { id: 12, document_type_id: 1, position: 2, heading: 'Platby', content: 'b', updated_at: '2026-11-01T10:00:00Z' },
        ],
        en: [{ id: 21, document_type_id: 1, position: 1, heading: 'Intro', content: 'a' }]
      },
      2: { cz: [], en: [] }
    };
    status = {
      lang: 'cz', current: version(5, 1, '2026-10-01'), upcoming: null, draft_changed: true, sections_count: 2,
      preview: [{ heading: 'Úvod', content: 'ACME s.r.o.' }], unresolved: [], versions: [version(5, 1, '2026-10-01')],
    };
    ctx = createAdminTestContext();
    // texts the test does not name read as their key (the template replaces {…} in them)
    const named: Record<string, string> = {
      warning_badge: '{count} {word} missing', section_one: 'section', section_few: 'sections', section_many: 'sections!',
      missing_banner: '{lang}: {count} {word}', empty_no_sections: 'No sections in {lang}',
      missing_tag_title: 'Missing in {langs}', tab_retention: 'Retention', retention_subtitle: 'How long data are kept',
      delete_confirm_title: 'Delete', delete_confirm_message: '{heading} in {langs}', add_required_error: 'required',
      save_success: 'saved', add_success: 'added', delete_success: 'deleted', save_error: 'save failed',
      conflict_title: 'Conflict', conflict_message: 'Overwrite?', conflict_overwrite: 'Overwrite', conflict_discard: 'Keep',
      discard_title: 'Unsaved', discard_message: 'Discard?', discard_confirm: 'Discard', discard_cancel: 'Back',
      publish_confirm_title: 'Publish', publish_confirm_message: '{doc} {lang} {date}', publish_button: 'Publish', cancel_button: 'Cancel',
      publish_success: 'v{version} from {date}', publish_error: 'failed', publish_error_placeholders: 'fill profile',
      publish_error_past: 'past, today {today}',
      load_error: 'Load failed', retry_button: 'Retry',
    };
    ctx.i18n.getMergedSection.and.returnValue(new Proxy(named, { get: (target, key) => target[String(key)] ?? String(key) }));
    (ctx.dataHandler as any).getCollection.and.callFake((url: string) => {
      if (url === 'legal/document-types') return of(types);
      if (url === 'languages') return of(languages);
      const m = /document_type_id=(\d+)&lang=(\w+)/.exec(url);
      return of(m ? (sections[+m[1]]?.[m[2]] ?? []) : []);
    });
    (ctx.dataHandler as any).getQuietly.and.callFake(() => of(status));
    await TestBed.configureTestingModule({ imports: [EditLegalComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(EditLegalComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => fixture.destroy());

  const init = () => { component.ngOnInit(); };

  /**
   * @description A published version is saved as a PDF under the name given by the API; one at a time; a failure is said.
   * @input  downloadPdf(version 1) twice, the answer with a name; then a 500
   * @output one request to .../7/pdf, a download named tos-v1-cz.pdf; the error dialog
   */
  it('downloads a published version as a PDF', () => {
    const http = TestBed.inject(HttpTestingController);
    const names: string[] = [];
    spyOn(HTMLAnchorElement.prototype, 'click').and.callFake(function (this: HTMLAnchorElement) { names.push(this.download); });
    const version = { id: 7, version: 1, lang: 'cz' } as any;
    component.downloadPdf(version);
    component.downloadPdf(version);
    http.expectOne(r => r.url.endsWith('/legal/document-versions/7/pdf'))
      .flush(new Blob(['x']), { headers: { 'Content-Disposition': 'attachment; filename="tos-v1-cz.pdf"' } });
    expect(names).toEqual(['tos-v1-cz.pdf']);
    expect(component.pdfOf).toBeNull();

    component.downloadPdf(version);
    http.expectOne(r => r.url.endsWith('/7/pdf')).flush(new Blob(), { status: 500, statusText: 'Error' });
    expect(ctx.alert.open).toHaveBeenCalled();
    expect(component.pdfOf).toBeNull();
  });

  /**
   * @description Init loads the document types, all languages (switched-off too), the sections and
   *   the publishing state of the open document + language.
   * @input  ngOnInit()
   * @output activeTabId 1; languages cz, en, de (de muted); data 11, 12; status url with ?lang=cz
   */
  it('loads types, languages, sections and the publishing state', fakeAsync(() => {
    init();
    expect(component.activeTabId).toBe(1);
    expect(component.languages.map(l => l.code)).toEqual(['cz', 'en', 'de']);
    expect(component.langItems.map(item => !!item.muted)).toEqual([false, false, true]);
    expect(component.data.map(s => s.id)).toEqual([11, 12]);
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledWith('legal/documents/1/status?lang=cz');
    expect(component.status?.current?.version).toBe(1);
    discardPeriodicTasks();
  }));

  /**
   * @description `?lang=` opens that language (the link of the Languages window).
   * @input  query lang=en
   * @output activeLang 'en'; data [21]
   */
  it('opens the language of ?lang=', fakeAsync(() => {
    (component as any).route = { snapshot: { queryParamMap: convertToParamMap({ lang: 'en' }) } } as ActivatedRoute;
    init();
    expect(component.activeLang).toBe('en');
    expect(component.data.map(s => s.id)).toEqual([21]);
    discardPeriodicTasks();
  }));

  /**
   * @description Missing sections: the badge counts the switched-on languages only; a switched-off
   *   language has a grey (neutral) count; the banner uses the right word form.
   * @input  cz [1, 2], en [1], de (off) none
   * @output missingSummary {1: [de], 2: [en, de]}; totalWarnings 1 ('1 section missing'); counts
   *   en 1 attention, de 2 neutral; in en: missing [2], banner 'English: 1 section'
   */
  it('counts missing sections of switched-on languages', fakeAsync(async () => {
    init();
    expect(component.missingSummary).toEqual({ 1: ['de'], 2: ['en', 'de'] });
    expect(component.totalWarnings).toBe(1);
    expect(component.totalWarningsLabel).toBe('1 section missing');
    const [, en, de] = component.langItems;
    expect([en.count, en.countTone]).toEqual([1, 'attention']);
    expect([de.count, de.countTone]).toEqual([2, 'neutral']);
    expect(component.missingFor(2)).toEqual({ active: ['en'], inactive: ['de'] });
    expect(component.missingTagTitle(2)).toBe('Missing in English, Deutsch');
    await component.switchLang('en');
    expect(component.missingPositionsForCurrentLang).toEqual([2]);
    expect(component.missingBannerText).toBe('English: 1 section');
    expect(component.plural('warning_badge', 5, ['section_one', 'section_few', 'section_many'])).toBe('5 sections! missing');
    flush();
    discardPeriodicTasks();
  }));

  /**
   * @description One edit at a time; saving sends heading, content and the version of the section.
   * @input  startEdit(11); startEdit(12) without changes; change content; saveEdit(12)
   * @output editingId 12; putQuietly('legal/document-sections/12', {heading, content: 'new',
   *   expected_updated_at}); edit closed; success alert
   */
  it('edits one section at a time and saves it with its version', fakeAsync(async () => {
    init();
    await component.startEdit(component.data[0]);
    await component.startEdit(component.data[1]);
    expect(component.editingId).toBe(12);
    component.editContent = 'new';
    component.saveEdit(component.data[1]);
    expect((ctx.dataHandler as any).putQuietly).toHaveBeenCalledWith('legal/document-sections/12',
      { heading: 'Platby', content: 'new', expected_updated_at: '2026-11-01T10:00:00Z' });
    expect(component.editingId).toBeNull();
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'saved', 'success');
    flush();
    discardPeriodicTasks();
  }));

  /**
   * @description A section changed meanwhile (409): "Overwrite" saves again without the version
   *   check; "Don't save" closes the edit and reloads.
   * @input  putQuietly → 409 then ok; answer true; then 409 again with answer false
   * @output confirm Conflict / Overwrite?; second put without expected_updated_at; then edit closed
   */
  it('asks before overwriting a section changed meanwhile', fakeAsync(async () => {
    init();
    const put = (ctx.dataHandler as any).putQuietly;
    put.and.returnValues(throwError(() => ({ status: 409 })), of({}));
    await component.startEdit(component.data[0]);
    component.editContent = 'mine';
    component.saveEdit(component.data[0]);
    flush();
    expect(ctx.confirm.open).toHaveBeenCalledWith('Conflict', 'Overwrite?', { confirm: 'Overwrite', cancel: 'Keep' });
    expect(put.calls.mostRecent().args).toEqual(['legal/document-sections/11', { heading: 'Úvod', content: 'mine' }]);

    put.and.returnValue(throwError(() => ({ status: 409 })));
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await component.startEdit(component.data[0]);
    component.editContent = 'again';
    component.saveEdit(component.data[0]);
    flush();
    expect(component.editingId).toBeNull();
    discardPeriodicTasks();
  }));

  /**
   * @description Heading and content are required; another error is reported.
   * @input  heading ''; saveEdit; then put error 500
   * @output alert 'required' (no put); alert 'save failed'
   */
  it('requires heading and content and reports a failed save', fakeAsync(async () => {
    init();
    await component.startEdit(component.data[0]);
    component.editHeading = ' ';
    component.saveEdit(component.data[0]);
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'required', 'warning');
    expect((ctx.dataHandler as any).putQuietly).not.toHaveBeenCalled();
    component.editHeading = 'H';
    (ctx.dataHandler as any).putQuietly.and.returnValue(throwError(() => ({ status: 500 })));
    component.saveEdit(component.data[0]);
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'save failed', 'danger');
    expect(component.saving).toBeFalse();
    flush();
    discardPeriodicTasks();
  }));

  /**
   * @description Unsaved edits are guarded: switching the language asks (no = stays), leaving the
   *   page asks, closing the tab is prevented.
   * @input  edit with a change; confirm false → switchLang('en'); confirmLeave(); beforeunload
   * @output activeLang 'cz', edit kept; confirmLeave a promise of false; preventDefault called;
   *   without changes confirmLeave() true
   */
  it('guards unsaved edits', fakeAsync(async () => {
    init();
    await component.startEdit(component.data[0]);
    expect(component.hasUnsavedChanges).toBeFalse();
    expect(component.confirmLeave()).toBeTrue();
    component.editContent = 'changed';
    expect(component.hasUnsavedChanges).toBeTrue();
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    await component.switchLang('en');
    expect(component.activeLang).toBe('cz');
    expect(component.editingId).toBe(11);
    expect(ctx.confirm.open).toHaveBeenCalledWith('Unsaved', 'Discard?', { confirm: 'Discard', cancel: 'Back' });
    expect(await component.confirmLeave()).toBeFalse();
    const event = { preventDefault: jasmine.createSpy('preventDefault'), returnValue: undefined } as any;
    component.onBeforeUnload(event);
    expect(event.preventDefault).toHaveBeenCalled();

    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    await component.switchLang('en');
    expect(component.activeLang).toBe('en');
    expect(component.editingId).toBeNull();
    flush();
    discardPeriodicTasks();
  }));

  /**
   * @description Moving sends the direction; adding goes to the end, or fills a missing position.
   * @input  move(11, 'down'); openAddForm(); submitAdd(); openAddForm(2) in en; submitAdd()
   * @output post move {direction: down}; post without position; post with position 2 and lang en
   */
  it('moves and adds sections', fakeAsync(async () => {
    init();
    const post = (ctx.dataHandler as any).post;
    post.and.returnValue(of({}));
    await component.move(component.data[0], 'down');
    expect(post).toHaveBeenCalledWith('legal/document-sections/11/move', { direction: 'down' });

    await component.openAddForm();
    component.newHeading = 'H';
    component.newContent = 'C';
    component.submitAdd();
    expect(post).toHaveBeenCalledWith('legal/document-sections', { document_type_id: 1, heading: 'H', content: 'C', lang: 'cz' });
    expect(component.showAddForm).toBeFalse();
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'added', 'success');

    await component.switchLang('en');
    await component.openAddForm(2);
    component.newHeading = 'Payments';
    component.newContent = 'C';
    component.submitAdd();
    expect(post).toHaveBeenCalledWith('legal/document-sections', { document_type_id: 1, heading: 'Payments', content: 'C', lang: 'en', position: 2 });

    await component.openAddForm();
    component.newHeading = '';
    component.submitAdd();
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'required', 'warning');
    flush();
    discardPeriodicTasks();
  }));

  /**
   * @description Deleting names every language the section is deleted in.
   * @input  confirmDelete(section 11 at position 1, missing in de)
   * @output confirm 'Úvod in Čeština, English'; delete('legal/document-sections/11'); success alert
   */
  it('deletes a section in every language after confirmation', fakeAsync(async () => {
    init();
    (ctx.dataHandler as any).delete.and.returnValue(of({}));
    await component.confirmDelete(component.data[0]);
    expect(ctx.confirm.open).toHaveBeenCalledWith('Delete', 'Úvod in Čeština, English');
    expect((ctx.dataHandler as any).delete).toHaveBeenCalledWith('legal/document-sections/11');
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'deleted', 'success');
    flush();
    discardPeriodicTasks();
  }));

  /**
   * @description The preview takes the colours of the administration (readable in the dark look too) and its global
   *   stylesheet does not reach the section cards of the page.
   * @input  preview open; the look of the administration dark
   * @output heading, text and line of the preview = the zinc tokens of the dark look; no .legal-sections outside the preview
   */
  it('draws the preview in the colours of the administration', fakeAsync(() => {
    document.body.appendChild(fixture.nativeElement);
    fixture.detectChanges();
    tick();
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.legal-section-cards')).not.toBeNull();
    expect(fixture.nativeElement.querySelector('.legal-sections')).toBeNull();
    ([...fixture.nativeElement.querySelectorAll('.publish-actions button')] as HTMLButtonElement[])
      .find(button => button.textContent?.trim() === 'preview_button')!.click();
    tick();
    fixture.detectChanges();
    const preview = fixture.nativeElement.querySelector('.legal-preview') as HTMLElement;
    preview.style.setProperty('--color-zinc-900', 'rgb(250, 250, 250)');
    preview.style.setProperty('--color-zinc-700', 'rgb(200, 200, 200)');
    const heading = preview.querySelector('.legal-sections h2') as HTMLElement;
    // the properties of the host are resolved on the host - the look changes the tokens there
    expect(getComputedStyle(preview).getPropertyValue('--legal-heading').trim()).toBe('rgb(250, 250, 250)');
    expect(getComputedStyle(preview).getPropertyValue('--legal-body').trim()).toBe('rgb(200, 200, 200)');
    expect(getComputedStyle(heading).color).toBe('rgb(250, 250, 250)');
    flush();
    discardPeriodicTasks();
  }));

  /**
   * @description What the document waits for: named by the texts of the administration, a detail of the company
   *   profile links to its field, one written into the text opens the section and selects the placeholder.
   * @input  unresolved Commercial register entry, Hosting provider, Other; section 12 with [Hosting provider]
   * @output labels 'Zápis', the key, 'Other'; fields register_entry, none, none; editPlaceholder: section 12 edited,
   *   '[Hosting provider]' selected; an unknown placeholder opens nothing
   */
  it('names the missing data and leads to them', fakeAsync(async () => {
    sections[1]['cz'][1].content = 'Hosting: [Hosting provider].';
    status = { ...status, unresolved: ['Commercial register entry', 'Hosting provider', 'Other'] };
    ctx.i18n.getMergedSection.and.returnValue(new Proxy({ placeholder_register: 'Zápis' } as Record<string, string>,
      { get: (target, key) => target[String(key)] ?? String(key) }));
    document.body.appendChild(fixture.nativeElement);
    fixture.detectChanges();
    tick();
    fixture.detectChanges();
    expect(component.missingData.map(item => [item.label, item.field])).toEqual([
      ['Zápis', 'register_entry'], ['placeholder_hosting', undefined], ['Other', undefined],
    ]);
    const link = fixture.nativeElement.querySelector('.publish-missing a') as HTMLAnchorElement;
    expect(link.getAttribute('href')).toContain('/admin/core/settings?field=register_entry');

    await component.editPlaceholder('Nothing');
    expect(component.editingId).toBeNull();
    component.editPlaceholder('Hosting provider');
    flushMicrotasks();
    expect(component.editingId).toBe(12);
    fixture.detectChanges();
    tick();
    fixture.detectChanges();
    const area = document.getElementById('legal-content-12') as HTMLTextAreaElement;
    expect(area).not.toBeNull();
    flush();
    discardPeriodicTasks();
  }));

  /**
   * @description Publishing: only a changed draft without unfilled placeholders; the chosen day is
   *   sent; a 422 with placeholders lists them.
   * @input  draft_changed true; publish(); then 422 {code: placeholders, placeholders: [Company ID]};
   *   then unresolved ['VAT ID'] / no change + same day
   * @output postQuietly publish {lang cz, effective_from today}; success 'v2 from …'; then
   *   publishPlaceholders ['Company ID'], alert 'fill profile'; canPublish false for unresolved /
   *   unchanged; with the today of the installation 2099-02-03 the minimum and the chosen day
   *   follow it (a later day stays), a 'past' 422 names it (issue #86, U8)
   */
  it('publishes a new version from a day', fakeAsync(async () => {
    init();
    const postQuietly = (ctx.dataHandler as any).postQuietly;
    postQuietly.and.returnValue(of(version(6, 2, EditLegalComponent.today())));
    expect(component.canPublish).toBeTrue();
    await component.publish();
    expect(ctx.confirm.open).toHaveBeenCalledWith('Publish', jasmine.stringMatching(/^Terms Čeština /), { confirm: 'Publish', cancel: 'Cancel' });
    expect(postQuietly).toHaveBeenCalledWith('legal/documents/1/publish', { lang: 'cz', effective_from: EditLegalComponent.today() });
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', jasmine.stringMatching(/^v2 from /), 'success');

    postQuietly.and.returnValue(throwError(() => ({ status: 422, error: { code: 'placeholders', placeholders: ['Company ID'] } })));
    await component.publish();
    expect(component.publishPlaceholders).toEqual(['Company ID']);
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'fill profile', 'danger');

    component.status = { ...status, unresolved: ['VAT ID'] };
    expect(component.canPublish).toBeFalse();
    component.status = { ...status, draft_changed: false };
    component.effectiveFrom = '2026-10-01';
    expect(component.canPublish).toBeFalse();
    component.effectiveFrom = '2099-01-01';
    expect(component.canPublish).toBeTrue();
    expect(component.formatDay('2026-10-01')).toBe('1. 10. 2026');

    // the day of the installation (U8): the minimum, a past chosen day moved to it, the error with it
    (ctx.dataHandler as any).getQuietly.and.callFake(() => of({ ...status, today: '2099-02-03' }));
    component.effectiveFrom = '2099-01-01';
    component.loadStatus();
    expect([component.minEffectiveFrom, component.effectiveFrom]).toEqual(['2099-02-03', '2099-02-03']);
    component.effectiveFrom = '2099-03-01';
    component.loadStatus();
    expect(component.effectiveFrom).toBe('2099-03-01');
    postQuietly.and.returnValue(throwError(() => ({ status: 422, error: { code: 'past' } })));
    await component.publish();
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'past, today 3. 2. 2099', 'danger');
    // an error without its own text: the general one
    ctx.i18n.getMergedSection.and.returnValue({ publish_error: 'failed', publish_confirm_title: 'Publish', publish_confirm_message: '', publish_button: 'Publish', cancel_button: 'Cancel' } as any);
    postQuietly.and.returnValue(throwError(() => ({ status: 422, error: { code: 'other' } })));
    await component.publish();
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.error', 'failed', 'danger');
    flush();
    discardPeriodicTasks();
  }));

  /**
   * @description The preview draws the filled-in draft; an archived version opens with its wording.
   * @input  togglePreview(); toggleVersion(v1) twice
   * @output showPreview true, previewSections [{heading Úvod, content ACME s.r.o.}];
   *   get('legal/document-versions/5'); openVersion then null
   */
  it('shows the preview and archived versions', fakeAsync(async () => {
    init();
    await component.togglePreview();
    expect(component.showPreview).toBeTrue();
    expect(component.previewSections).toEqual([{ id: 1, heading: 'Úvod', content: 'ACME s.r.o.' }]);
    (ctx.dataHandler as any).get.and.returnValue(of({ ...version(5, 1, '2026-10-01'), sections: [{ heading: 'Old', content: 'x' }] }));
    component.toggleVersion(status.versions[0]);
    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('legal/document-versions/5');
    expect(component.openVersionSections).toEqual([{ id: 1, heading: 'Old', content: 'x' }]);
    component.toggleVersion(status.versions[0]);
    expect(component.openVersion).toBeNull();
    flush();
    discardPeriodicTasks();
  }));

  /**
   * @description A failed load is not an empty document: the page offers "Retry", not "add".
   * @input  sections request fails; render
   * @output loadFailed true; text 'Load failed' and 'Retry'; no 'No sections'
   */
  it('shows a load error with retry', fakeAsync(() => {
    (ctx.dataHandler as any).getCollection.and.callFake((url: string) => {
      if (url === 'legal/document-types') return of(types);
      if (url === 'languages') return of(languages);
      return throwError(() => new Error('x'));
    });
    fixture.detectChanges();
    flush();
    fixture.detectChanges();
    expect(component.loadFailed).toBeTrue();
    const text = fixture.nativeElement.textContent;
    expect(text).toContain('Load failed');
    expect(text).toContain('Retry');
    expect(text).not.toContain('No sections');
    discardPeriodicTasks();
  }));

  /**
   * @description Data retention is the last tab: it replaces the languages and sections; a
   *   document tab returns without a new load; the subtitle belongs to retention only.
   * @input  render; selectTopTab('retention'); selectTopTab('1'); selectTopTab('2')
   * @output tabs 1, 2, retention; app-retention-settings; subtitle; back: no reload, subtitle '';
   *   '2': activeTabId 2
   */
  it('shows the data retention tab', fakeAsync(async () => {
    (ctx.dataHandler as any).get.and.returnValue(of([]));
    fixture.detectChanges();
    flush();
    expect(component.documentTypeItems.map(i => i.value)).toEqual(['1', '2', 'retention']);
    await component.selectTopTab('retention');
    fixture.detectChanges();
    expect(component.activeTopTab).toBe('retention');
    expect(component.pageSubtitle).toBe('How long data are kept');
    expect(fixture.nativeElement.querySelector('app-retention-settings')).not.toBeNull();
    expect(fixture.nativeElement.querySelectorAll('app-row-button-builder').length).toBe(1);

    const loads = (ctx.dataHandler as any).getCollection.calls.count();
    await component.selectTopTab('1');
    fixture.detectChanges();
    expect(component.showRetention).toBeFalse();
    expect(component.pageSubtitle).toBe('');
    expect((ctx.dataHandler as any).getCollection.calls.count()).toBe(loads);
    await component.selectTopTab('2');
    expect(component.activeTabId).toBe(2);
    flush();
    discardPeriodicTasks();
  }));

  /**
   * @description Who sees retention and when it opens first.
   * @input  permissions [documents-view]; then [config-view]; then all + query tab=retention
   * @output tabs 1, 2 and showRetention false; true; true
   */
  it('decides who sees retention first', fakeAsync(() => {
    ctx.permissions.granted = new Set(['core-legal-documents-view']);
    init();
    expect(component.documentTypeItems.map(i => i.value)).toEqual(['1', '2']);
    expect(component.showRetention).toBeFalse();
    expect(component.canEdit).toBeFalse();

    ctx.permissions.granted = new Set(['core-legal-config-view']);
    init();
    expect(component.showRetention).toBeTrue();

    ctx.permissions.granted = 'all';
    (component as any).route = { snapshot: { queryParamMap: convertToParamMap({ tab: 'retention' }) } } as ActivatedRoute;
    init();
    expect(component.showRetention).toBeTrue();
    flush();
    discardPeriodicTasks();
  }));
});
