/**
 * @file record-authorship.component.spec.ts
 * @path src/app/admin/components/record-history/record-authorship.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of RecordAuthorshipComponent - who created a record and who changed it
 *   last with the button of its history (issue #82).
 * @dependencies src/testing/admin-test-helpers.ts (i18n stub returning the keys, DataHandler spy).
 */
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of } from 'rxjs';
import { RecordAuthorshipComponent } from './record-authorship.component';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('RecordAuthorshipComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<RecordAuthorshipComponent>;
  let component: RecordAuthorshipComponent;

  const render = (item: any) => {
    fixture.componentRef.setInput('item', item);
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  };

  beforeEach(async () => {
    ctx = createAdminTestContext();
    ctx.dataHandler.getWithMetaQuietly.and.returnValue(of({ data: [], meta: { total: 0, per_page: 50, current_page: 1, last_page: 1, type: 'shop_supplier', log_app: 'shop' } }) as any);
    await TestBed.configureTestingModule({ imports: [RecordAuthorshipComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(RecordAuthorshipComponent);
    component = fixture.componentInstance;
  });

  /**
   * @description Nothing for a record without an author (a public answer, a model without one).
   * @input null; {id: 1}.
   * @output no bar.
   */
  it('shows nothing without an author', () => {
    expect(render(null).querySelector('.ra-authorship')).toBeNull();
    expect(render({ id: 1 }).querySelector('.ra-authorship')).toBeNull();
  });

  /**
   * @description Who created / changed it last with the times; the history opens and closes.
   * @input created by an admin, changed by the system (updated_by_at 2. 12., updated_at 3. 12.),
   *   history_type shop_supplier.
   * @output the e-mail and actor_system, two times (the last author's 2. 12.); subheading '#7'; the button opens app-record-history (GET of its
   *   history), closing hides it.
   */
  it('shows the authors and opens the history', () => {
    const el = render({
      id: 7, history_type: 'shop_supplier', created_by_type: 'user', created_by_label: 'a@b.cz', created_at: '2026-12-01T10:00:00+01:00',
      updated_by_type: 'system', updated_by_label: 'system', updated_at: '2026-12-03 09:00:00', updated_by_at: '2026-12-02 11:00:00',
    });
    const who = Array.from(el.querySelectorAll('.ra-who')).map(w => w.textContent!.trim());
    expect(who).toEqual(['a@b.cz', 'record-history.actor_system']);
    expect(el.querySelectorAll('.ra-when').length).toBe(2);
    // the time of the last author, not updated_at (audit #1)
    expect(el.querySelectorAll('.ra-when')[1].textContent).toContain('2. 12. 2026');
    // what the history is of, without a given name (audit #9)
    expect(component.subheading).toBe('#7');

    (el.querySelector('.ra-history-button') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(component.historyOpen).toBeTrue();
    expect(el.querySelector('app-record-history')).not.toBeNull();
    expect(ctx.dataHandler.getWithMetaQuietly).toHaveBeenCalledWith('core/record-history/shop_supplier/7?page=1&per_page=50');

    component.closeHistory();
    fixture.detectChanges();
    expect(el.querySelector('app-record-history')).toBeNull();
  });

  /**
   * @description No history button for a record without a history type or an id; no times when
   *   the record has none.
   * @input an author without history_type; with history_type but without an id.
   * @output no button, no times.
   */
  it('offers the history only for a record with one', () => {
    let el = render({ id: 1, created_by_type: 'unknown', created_by_label: 'unknown', updated_by_type: 'unknown', updated_by_label: 'unknown' });
    expect(el.querySelector('.ra-history-button')).toBeNull();
    expect(el.querySelectorAll('.ra-when').length).toBe(0);
    expect(component.historyType).toBeNull();
    el = render({ history_type: 'shop_supplier', created_by_type: 'public', created_by_label: 'public' });
    expect(el.querySelector('.ra-history-button')).toBeNull();
    expect(component.who('created_by')).toBe('record-history.actor_public');
  });

  /**
   * @description A record from before the authors ("Neznámé", no updated_by_at) shows the time of
   *   its last change (updated_at) - the detail hides that column (3rd round #31); a known author
   *   without updated_by_at shows none.
   * @input unknown authors, created_at 1. 12., updated_at 3. 12., no updated_by_at; then the
   *   system as the last author without updated_by_at.
   * @output the second time is 3. 12. 2026; then only one time.
   */
  it('shows the last change of a record from before the authors', () => {
    let el = render({ id: 1, created_by_type: 'unknown', created_by_label: 'unknown', updated_by_type: 'unknown', updated_by_label: 'unknown',
      created_at: '2026-12-01T10:00:00+01:00', updated_at: '2026-12-03T09:00:00+01:00' });
    expect(el.querySelectorAll('.ra-when').length).toBe(2);
    expect(el.querySelectorAll('.ra-when')[1].textContent).toContain('3. 12. 2026');
    el = render({ id: 1, created_by_type: 'unknown', created_by_label: 'unknown', updated_by_type: 'system', updated_by_label: 'system',
      created_at: '2026-12-01T10:00:00+01:00', updated_at: '2026-12-03T09:00:00+01:00' });
    expect(el.querySelectorAll('.ra-when').length).toBe(1);
  });

  /**
   * @description The subtitle of the history: the given name, else "#id · name" of the record.
   * @input recordName 'Objednávka'; then none with name 'Acme'; then subject_name only.
   * @output 'Objednávka'; '#3 · Acme'; '#4 · Lead'.
   */
  it('names the record of its history', () => {
    render({ id: 3, name: 'Acme', created_by_type: 'user' });
    fixture.componentRef.setInput('recordName', 'Objednávka');
    expect(component.subheading).toBe('Objednávka');
    fixture.componentRef.setInput('recordName', '');
    expect(component.subheading).toBe('#3 · Acme');
    render({ id: 4, subject_name: 'Lead', created_by_type: 'user' });
    expect(component.subheading).toBe('#4 · Lead');
  });
});
