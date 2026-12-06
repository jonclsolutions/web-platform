/**
 * @file booking-texts.component.spec.ts
 * @path src/app/apps/booking/admin/texts/booking-texts.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of BookingTextsComponent – the translation editor of the reservations
 *   (module 'booking'). The page only configures BaseTranslationEditorComponent, so the tests check
 *   the configuration through the real editor: the languages and texts of the 'booking' module,
 *   the 'booking-settings-update' permission, the "Page titles" tab of the reservation pages, the
 *   layout of the texts of the website with the visual editor, the question before leaving with
 *   unsaved edits, the tab of the address and the manifest of the application (menu, window Jazyky,
 *   the parts of what a language lacks).
 * @dependencies src/testing/admin-test-helpers.ts, ResourceCacheService (real).
 */

import { ComponentFixture, TestBed, fakeAsync, flush, discardPeriodicTasks } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap } from '@angular/router';
import { By } from '@angular/platform-browser';
import { of, throwError } from 'rxjs';
import { BookingTextsComponent } from './booking-texts.component';
import { BOOKING_ADMIN_ROUTES } from '../booking-admin.routes';
import { BOOKING_APP } from '../../booking.app';
import { PageTitlesEditorComponent } from '../../../../admin/components/page-titles-editor/page-titles-editor.component';
import { unsavedTextsGuard } from '../../../../admin/components/translation-editor/unsaved-texts.guard';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('BookingTextsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<BookingTextsComponent>;
  let component: BookingTextsComponent;

  const languages = [{ code: 'cz', name: 'Čeština', active: true, isBuiltIn: true }, { code: 'en', name: 'English', active: true }];
  const cz = { list: { heading: 'Rezervace' }, form: { submit: 'Rezervovat' } };
  const en = { list: { heading: 'Bookings' } };

  /** Creates the page with the permissions and the query of the address. */
  const setup = async (granted: string[] | 'all' = 'all', query: Record<string, string> = {}) => {
    localStorage.removeItem('jsw_languages');
    ctx = createAdminTestContext({ granted });
    const route = (url: string) => {
      if (url === 'languages/booking') return of(JSON.parse(JSON.stringify(languages)));
      if (url === 'translations/booking/cz') return of(JSON.parse(JSON.stringify(cz)));
      if (url === 'translations/booking/en') return of(JSON.parse(JSON.stringify(en)));
      if (url === 'booking/page-titles') return of([]);
      if (url === 'booking/settings/footer') return of({ show_footer_copyright: false });
      return throwError(() => ({ status: 404 }));
    };
    (ctx.dataHandler as any).get.and.callFake(route);
    (ctx.dataHandler as any).getQuietly.and.callFake(route);
    await TestBed.configureTestingModule({
      imports: [BookingTextsComponent],
      providers: [...ctx.providers, { provide: ActivatedRoute, useValue: { snapshot: { queryParamMap: convertToParamMap(query) } } }],
    }).compileComponents();
    fixture = TestBed.createComponent(BookingTextsComponent);
    component = fixture.componentInstance;
  };

  afterEach(() => { fixture?.destroy(); localStorage.removeItem('jsw_languages'); });

  /**
   * @description The page is configured for the 'booking' module and the 'booking-texts' texts:
   *   the languages and the Czech texts load, English is compared with Czech.
   * @input t('page_title'); ngOnInit().
   * @output 'booking-texts.page_title'; get('languages/booking'), getQuietly('translations/booking/cz');
   *   2 keys; cz, en.
   */
  it('loads the languages and texts of the booking module', fakeAsync(async () => {
    await setup();
    expect(component.t('page_title')).toBe('booking-texts.page_title');
    component.ngOnInit();
    flush();
    expect((ctx.dataHandler as any).get).toHaveBeenCalledWith('languages/booking');
    expect((ctx.dataHandler as any).getQuietly).toHaveBeenCalledWith('translations/booking/cz');
    expect(component.languages.map(l => l.code)).toEqual(['cz', 'en']);
    expect(component.totalCount).toBe(2);
    expect(component.canUpdate).toBeTrue();
    discardPeriodicTasks();
  }));

  /**
   * @description Saving needs 'booking-settings-update'; the layout is the one of the texts of the
   *   website (the Jazyky button, the visual editor of the reservation pages); the page titles
   *   tab edits the area 'booking';
   *   leaving with an unsaved edit asks (route guard).
   * @input a read-only account; then all; render; the page titles tab; updateValue + confirmLeave().
   * @output canUpdate false; true; compactActions, the editor button to /admin/booking/texts/editor,
   *   the copyright switch of booking/settings/footer hiding its text; area booking, endpoint
   *   booking/page-titles, section booking-texts; canDeactivate [unsavedTextsGuard]; a Promise.
   */
  it('renders the editor of the reservations with its page titles', fakeAsync(async () => {
    await setup(['booking-settings-view']);
    expect(component.canUpdate).toBeFalse();
    fixture.destroy();
    TestBed.resetTestingModule();

    await setup();
    // before the first render there is nothing to lose
    expect(component.confirmLeave()).toBeTrue();
    fixture.detectChanges();
    flush();
    fixture.detectChanges();
    const view = fixture.debugElement.query(By.css('app-translation-editor-view')).componentInstance;
    expect(view.compactActions).toBeTrue();
    expect(view.editorRoute).toBe('/admin/booking/texts/editor');
    // the switch of the copyright line of the public footer (audit C12): off - its text is no missing one
    const option = fixture.debugElement.query(By.css('app-footer-copyright-option'));
    expect(option.componentInstance.endpoint).toBe('booking/settings/footer');
    const hide = spyOn(component, 'setTextHidden');
    option.componentInstance.shownChange.emit(false);
    expect(hide).toHaveBeenCalledWith('footer.copyright_text', true);
    expect(fixture.nativeElement.querySelector('.ew-editor-btn')).not.toBeNull();

    component.switchTab('page_titles');
    fixture.detectChanges();
    flush();
    const titles = fixture.debugElement.query(By.directive(PageTitlesEditorComponent)).componentInstance as PageTitlesEditorComponent;
    expect([titles.area, titles.endpoint, titles.labelSection, titles.updatePermission]).toEqual(['booking', 'booking/page-titles', 'booking-texts', 'booking-settings-update']);

    expect(BOOKING_ADMIN_ROUTES.find(r => r.path === 'texts')!.canDeactivate).toEqual([unsavedTextsGuard]);
    expect(component.confirmLeave()).toBeTrue();
    component.updateValue('list.heading', 'Termíny');
    expect(component.confirmLeave() instanceof Promise).toBeTrue();
    discardPeriodicTasks();
  }));

  /**
   * @description `?tab=page_titles` opens the tab; the manifest lists the page in the menu, its
   *   window Jazyky and the pages of the parts of what a language lacks.
   * @input query tab=page_titles; BOOKING_APP.
   * @output activeTab page_titles; nav item 'texts'; languagesPage 'texts'; the e-mail part with {lang}.
   */
  it('opens the tab of the address and is wired into the application', fakeAsync(async () => {
    await setup('all', { tab: 'page_titles' });
    fixture.detectChanges();
    flush();
    expect(component.activeTab).toBe('page_titles');
    expect(BOOKING_APP.nav.flatMap(group => group.items).some(item => item.path === 'texts')).toBeTrue();
    expect(BOOKING_APP.languagesPage).toBe('texts');
    expect(BOOKING_APP.missingPartLinks?.['booking_email']).toContain('email-template={lang}');
    discardPeriodicTasks();
  }));
});
