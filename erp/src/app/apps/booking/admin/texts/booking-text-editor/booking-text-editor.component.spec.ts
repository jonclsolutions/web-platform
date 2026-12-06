/**
 * @file booking-text-editor.component.spec.ts
 * @path src/app/apps/booking/admin/texts/booking-text-editor/booking-text-editor.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the visual text editor of the reservations (BookingTextEditorComponent
 *   with the shared VisualTextEditorViewComponent): the module `booking` and its page of the
 *   texts, the reservation pages in the frame, every public event (its form) in the page list
 *   named with the event, the fixed pages only when the events cannot be loaded, the names of
 *   the pages reached by a click, the texts shared by every page, leaving with unsaved edits.
 * @dependencies BookingTextEditorComponent, VisualTextEditorViewComponent, createAdminTestContext
 */

import { ComponentFixture, TestBed, discardPeriodicTasks, fakeAsync, flush } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { of, throwError } from 'rxjs';
import {
  BOOKING_EDITOR_MAX_EVENTS, BOOKING_EDITOR_OTHER_PAGES, BOOKING_EDITOR_PAGES, BookingTextEditorComponent,
} from './booking-text-editor.component';
import { VisualTextEditorViewComponent } from '../../../../../admin/components/translation-editor/visual-text-editor/visual-text-editor-view.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../../testing/admin-test-helpers';

describe('BookingTextEditorComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<BookingTextEditorComponent>;
  let component: BookingTextEditorComponent;
  let view: VisualTextEditorViewComponent;

  const languages = [{ code: 'cz', name: 'Čeština', active: true, isBuiltIn: true }, { code: 'en', name: 'English', active: true }];
  const cz = { list: { heading: 'Rezervace' }, header: { title: 'Rezervace' } };

  /** Renders the editor with the answer of the public events. */
  const setup = (events: () => any) => {
    localStorage.removeItem('jsw_languages');
    // a desktop (one spy for the whole test - a test may render the editor again)
    if (!jasmine.isSpy(window.matchMedia)) spyOn(window, 'matchMedia').and.returnValue({ matches: false, addEventListener: () => {}, removeEventListener: () => {} } as unknown as MediaQueryList);
    ctx = createAdminTestContext();
    const route = (url: string) => {
      if (url === 'languages/booking') return of(structuredClone(languages));
      if (url === 'languages/booking/completeness') return of({});
      if (url === 'translations/booking/cz') return of(structuredClone(cz));
      if (url === 'booking/public/events?lang=cz') return events();
      return throwError(() => ({ status: 404 }));
    };
    (ctx.dataHandler as any).get.and.callFake(route);
    (ctx.dataHandler as any).getQuietly.and.callFake(route);
    TestBed.configureTestingModule({ imports: [BookingTextEditorComponent], providers: ctx.providers });
    fixture = TestBed.createComponent(BookingTextEditorComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
    flush();
    fixture.detectChanges();
    view = fixture.debugElement.query(By.directive(VisualTextEditorViewComponent)).componentInstance;
  };
  const options = () => Array.from(fixture.nativeElement.querySelectorAll('.te-page-select option') as NodeListOf<HTMLOptionElement>).map(o => o.textContent!.trim());

  afterEach(() => {
    fixture.destroy();
    localStorage.removeItem('jsw_languages');
  });

  /**
   * @description The editor of the module `booking`: the list of the reservations in the frame
   *   first; the public events between the list and the other pages, each named with the event
   *   (its address with the encoded reference); the way back to the texts of the reservations;
   *   the header, footer and language offer shared by every page.
   * @input events Konzultace (ref demo-konzultace), Prohlídka (ref a b).
   * @output frameUrl '/cs/booking'; 2 + 4 pages: list, event – Konzultace, event – Prohlídka,
   *   privacy, maintenance, 404, language offer; paths /booking/demo-konzultace, /booking/a%20b;
   *   backRoute /admin/booking/texts; shared header. / footer. / language_suggestion., not list.
   */
  it('offers the reservation pages and every public event', fakeAsync(() => {
    setup(() => of([{ ref: 'demo-konzultace', name: 'Konzultace' }, { ref: 'a b', name: 'Prohlídka' }]));
    expect((component as any).MODULE).toBe('booking');
    expect(view.frameUrl).toBe('/cs/booking');
    expect(component.pages.map(page => page.path)).toEqual([
      '/booking', '/booking/demo-konzultace', '/booking/a%20b', ...BOOKING_EDITOR_OTHER_PAGES.map(page => page.path),
    ]);
    expect(options().length).toBe(BOOKING_EDITOR_PAGES.length + 2 + BOOKING_EDITOR_OTHER_PAGES.length);
    expect(options()[1]).toBe(`${component.t('pt_page_booking_event')} – Konzultace`);
    expect(options()[0]).toBe(component.t('pt_page_booking_list'));
    expect(view.backRoute).toBe('/admin/booking/texts');
    expect(['header.title', 'footer.all_link', 'language_suggestion.text', 'list.heading'].map(key => view.isShared(key))).toEqual([true, true, true, false]);
    discardPeriodicTasks();
  }));

  /**
   * @description Too many events: only the first BOOKING_EDITOR_MAX_EVENTS; no events (in
   *   maintenance - an error, or not a list): the fixed pages only.
   * @input 25 events; an error; null.
   * @output 20 event pages; then the fixed pages; the fixed pages.
   */
  it('keeps the page list short and works without the events', fakeAsync(() => {
    setup(() => of(Array.from({ length: 25 }, (_, i) => ({ ref: `e${i}`, name: `E${i}` }))));
    expect(component.pages.length).toBe(BOOKING_EDITOR_PAGES.length + BOOKING_EDITOR_MAX_EVENTS + BOOKING_EDITOR_OTHER_PAGES.length);
    fixture.destroy();
    TestBed.resetTestingModule();

    setup(() => throwError(() => ({ status: 503 })));
    expect(component.pages).toEqual([...BOOKING_EDITOR_PAGES, ...BOOKING_EDITOR_OTHER_PAGES]);
    fixture.destroy();
    TestBed.resetTestingModule();

    setup(() => of(null));
    expect(component.pages).toEqual([...BOOKING_EDITOR_PAGES, ...BOOKING_EDITOR_OTHER_PAGES]);
    discardPeriodicTasks();
  }));

  /**
   * @description A page reached by a click (a secret link, a cancellation, an event not in the
   *   list) is named; leaving asks the view (no view - leave at once).
   * @input framePath /booking/link/abc, /booking/cancel/xyz, /booking/jina; confirmLeave with the
   *   view (no edits) and without it.
   * @output names with the last part of the address; true; true.
   */
  it('names the pages reached by a click and leaves without edits', fakeAsync(() => {
    setup(() => of([]));
    for (const [path, key] of [['/booking/link/abc', 'pt_page_booking_event'], ['/booking/cancel/xyz', 'pt_page_booking_cancel'], ['/booking/jina', 'pt_page_booking_event']]) {
      view.framePath = path;
      expect(view.otherPageLabel).toBe(`${component.t(key)} (${path.split('/').pop()})`);
    }
    expect(component.confirmLeave()).toBeTrue();
    (component as any).view = undefined;
    expect(component.confirmLeave()).toBeTrue();
    discardPeriodicTasks();
  }));
});
