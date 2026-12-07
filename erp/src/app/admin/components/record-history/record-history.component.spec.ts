/**
 * @file record-history.component.spec.ts
 * @path src/app/admin/components/record-history/record-history.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of RecordHistoryComponent - the history of a record (issue #82): the
 *   entries newest first with time, event, who, part, bulk action and the link to the log; the
 *   first values of a creation folded; hidden, cut and long values; field names and choices of
 *   the page for the record's own fields; older pages; empty, failed; closing.
 * @dependencies src/testing/admin-test-helpers.ts (i18n stub returning the keys, DataHandler spy,
 *   permission / auth stubs for the address of the log).
 */
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';
import { RecordHistoryComponent } from './record-history.component';
import { RecordHistoryEntry, RecordHistoryMeta } from './record-history';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';
import { APPS } from '../../../apps/apps.registry';

describe('RecordHistoryComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<RecordHistoryComponent>;
  let component: RecordHistoryComponent;

  const meta = (page = 1, last = 1, logApp: string | null = 'core'): RecordHistoryMeta =>
    ({ total: 3, per_page: 50, current_page: page, last_page: last, type: 'shop_product', log_app: logApp });
  const entry = (id: number, extra: Partial<RecordHistoryEntry> = {}): RecordHistoryEntry => ({
    id, at: '2026-12-03T10:00:00+01:00', event: 'updated',
    record: { type: 'shop_product', id: 5, label: null, own: true },
    actor: { type: 'user', label: 'a@b.cz' }, changes: [], request_id: null, batch_size: 1, ...extra,
  });
  const render = (entries: RecordHistoryEntry[], pageMeta: RecordHistoryMeta = meta()) => {
    ctx.dataHandler.getWithMetaQuietly.and.returnValue(of({ data: entries, meta: pageMeta }) as any);
    fixture = TestBed.createComponent(RecordHistoryComponent);
    component = fixture.componentInstance;
    fixture.componentRef.setInput('type', 'shop_product');
    fixture.componentRef.setInput('recordId', 5);
    fixture.componentRef.setInput('fieldLabels', { status: 'Stav produktu' });
    fixture.componentRef.setInput('fieldOptions', { status: [{ value: 'a', label: 'Aktivní' }] });
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  };

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [RecordHistoryComponent], providers: ctx.providers }).compileComponents();
  });

  /**
   * @description An update of the record by an admin as one bulk action, with its log link; the
   *   page names and choices for its own field.
   * @input updated status a → b (request r1 with a log row, batch 3), the log of the core open to
   *   the user.
   * @output GET core/record-history/shop_product/5?page=1&per_page=50 (quietly); event, actor, batch
   *   text, link /admin/core/logs?request=r1 in a new tab; field 'Stav produktu', old 'Aktivní' → new 'b'.
   */
  it('shows an update with its bulk action and the link to the log', () => {
    const el = render([entry(1, {
      request_id: '11111111-1111-4111-8111-111111111111', batch_size: 3, has_log: true,
      changes: [{ field: 'status', old: 'a', new: 'b' }],
    })]);
    expect(ctx.dataHandler.getWithMetaQuietly).toHaveBeenCalledWith('core/record-history/shop_product/5?page=1&per_page=50');
    expect(el.querySelector('.rh-event')!.textContent).toContain('record-history.event_updated');
    expect(el.querySelector('.rh-actor')!.textContent).toContain('a@b.cz');
    expect(el.querySelector('.rh-batch')!.textContent).toContain('record-history.batch');
    const link = el.querySelector('.rh-log') as HTMLAnchorElement;
    expect(link.getAttribute('href')).toBe('/admin/core/logs?request=11111111-1111-4111-8111-111111111111');
    // a new tab - an unsaved form of the record under the popup stays (audit #4)
    expect(link.getAttribute('target')).toBe('_blank');
    // "opener": the new tab gets the account of this tab (its sessionStorage slot, 2nd round #21)
    expect(link.getAttribute('rel')).toBe('opener');
    expect(el.querySelector('.rh-field')!.textContent).toContain('Stav produktu');
    expect(el.querySelector('.rh-old')!.textContent).toContain('Aktivní');
    expect(el.querySelector('.rh-new')!.textContent).toContain('b');
    // the plural form of the admin language: 3 → few ("3 záznamy"), 5 → other ("5 záznamů") (2nd round #23)
    expect(component.batchOf(component.entries[0])).toBe('record-history.batch_few');
    expect(component.batchOf({ ...component.entries[0], batch_size: 5 })).toBe('record-history.batch_other');
    ctx.i18n.getMergedSection.and.returnValue({});
    expect(component.batchOf(component.entries[0])).toBe('record-history.batch_other');
  });

  /**
   * @description A part of the record: its kind and name, its own field names (not the page's),
   *   the system as the author; no log link without a request; a hidden and a cut value.
   * @input created variant M by the system with fields status (page has a label for it) and secret
   *   (hidden); a deleted part without a label; an entry with a cut value.
   * @output part 'record-history.type_shop_product_variant: M', '#9' without a label; the creation
   *   folded until opened; the part's field named by the section, not by the page; hidden text;
   *   cut mark; no log link.
   */
  it('shows parts, folded first values, hidden and cut values', () => {
    const el = render([
      entry(3, { event: 'created', record: { type: 'shop_product_variant', id: 8, label: 'M', own: false }, actor: { type: 'system', label: 'system' },
        changes: [{ field: 'status', new: 'a' }, { field: 'secret', hidden: true }] }),
      entry(2, { event: 'deleted', record: { type: 'shop_product_variant', id: 9, label: null, own: false } }),
      entry(1, { changes: [{ field: 'body', old: 'x', new: 'y', truncated: true }] }),
    ]);
    const parts = Array.from(el.querySelectorAll('.rh-part')).map(p => p.textContent!.trim());
    expect(parts).toEqual(['record-history.type_shop_product_variant: M', 'record-history.type_shop_product_variant: #9']);
    expect(el.querySelectorAll('.rh-actor')[0].textContent).toContain('record-history.actor_system');
    expect(el.querySelector('.rh-log')).toBeNull();

    const fold = el.querySelector('.rh-fold') as HTMLButtonElement;
    expect(fold.textContent).toContain('record-history.initial_values');
    expect(component.isFolded(component.entries[0])).toBeTrue();
    fold.click();
    fixture.detectChanges();
    expect(component.isFolded(component.entries[0])).toBeFalse();
    const first = el.querySelector('.rh-entry')!;
    expect(first.querySelector('.rh-field')!.textContent).toContain('record-history.field_status');
    expect(first.querySelector('.rh-new')!.textContent).toContain('a');
    expect(first.querySelector('.rh-old')).toBeNull();
    expect(first.querySelector('.rh-hidden')!.textContent).toContain('record-history.value_hidden');
    expect(el.querySelector('.rh-truncated')!.textContent).toContain('record-history.value_truncated');
    fold.click();
    fixture.detectChanges();
    expect(component.isFolded(component.entries[0])).toBeTrue();
  });

  /**
   * @description A long value is shortened until "Zobrazit celé", then folds back.
   * @input an update with a 300-character new value.
   * @output 200 characters + '…' and the button show_more; whole after a click (show_less); short again.
   */
  it('shortens long values', () => {
    const long = 'x'.repeat(300);
    const el = render([entry(1, { changes: [{ field: 'body', old: null, new: long }] })]);
    const value = () => el.querySelector('.rh-new')!.textContent!.trim();
    expect(value()).toBe('x'.repeat(200) + '…');
    const more = el.querySelector('.rh-more') as HTMLButtonElement;
    expect(more.textContent).toContain('record-history.show_more');
    more.click();
    fixture.detectChanges();
    expect(value()).toBe(long);
    expect(more.textContent).toContain('record-history.show_less');
    more.click();
    fixture.detectChanges();
    expect(value()).toBe('x'.repeat(200) + '…');
  });

  /**
   * @description A long old value has its own button too.
   * @input an update whose old value has 250 characters.
   * @output a show_more button beside the old value; unfolding it shows it whole.
   */
  it('shortens a long old value', () => {
    const el = render([entry(1, { changes: [{ field: 'body', old: 'o'.repeat(250), new: 'n' }] })]);
    const buttons = el.querySelectorAll('.rh-more');
    expect(buttons.length).toBe(1);
    (buttons[0] as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(el.querySelector('.rh-old')!.textContent!.trim()).toBe('o'.repeat(250));
  });

  /**
   * @description Older pages are added below; the button disappears on the last page; loading
   *   more while loading or without more does nothing.
   * @input page 1 of 2, then "Načíst starší" answering page 2 of 2.
   * @output 2 entries, GET of page 2, no load-more button after it; loadMore() again does nothing.
   */
  it('loads older entries', () => {
    const el = render([entry(2)], meta(1, 2));
    expect(component.hasMore).toBeTrue();
    ctx.dataHandler.getWithMetaQuietly.and.returnValue(of({ data: [entry(1)], meta: meta(2, 2) }) as any);
    (el.querySelector('.rh-load-more') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(ctx.dataHandler.getWithMetaQuietly).toHaveBeenCalledWith('core/record-history/shop_product/5?page=2&per_page=50');
    expect(component.entries.map(e => e.id)).toEqual([2, 1]);
    expect(el.querySelector('.rh-load-more')).toBeNull();
    ctx.dataHandler.getWithMetaQuietly.calls.reset();
    component.loadMore();
    expect(ctx.dataHandler.getWithMetaQuietly).not.toHaveBeenCalled();
  });

  /**
   * @description No entries, a failure (also of an older page), an unknown event, an answer without
   *   data, the log of an application the user may not open / of no module.
   * @input []; an error; an error of page 2; event 'merged'; {data: null}; log_app 'nope' / null.
   * @output empty text; load_error; the loaded entries stay with the error under them; 'merged'; no
   *   entries; logUrl null.
   */
  it('shows empty and failed states', () => {
    let el = render([]);
    expect(el.querySelector('.rh-state')!.textContent).toContain('record-history.empty');

    ctx.dataHandler.getWithMetaQuietly.and.returnValue(throwError(() => new Error('x')));
    component.load(1);
    fixture.detectChanges();
    expect(component.failed).toBeTrue();
    expect(el.querySelector('.rh-state--error')!.textContent).toContain('record-history.load_error');

    el = render([entry(1, { event: 'merged' })], meta(1, 2, 'nope'));
    ctx.i18n.getMergedSection.and.returnValue({}); // the section has no name of this event
    expect(component.eventOf(component.entries[0])).toBe('merged');
    expect(component.logUrl).toBeNull();
    ctx.dataHandler.getWithMetaQuietly.and.returnValue(throwError(() => new Error('x')));
    component.loadMore();
    fixture.detectChanges();
    expect(component.entries.length).toBe(1);
    expect(el.querySelector('.rh-state--error')).not.toBeNull();

    render([], meta(1, 1, null));
    expect(component.logUrl).toBeNull();
    ctx.dataHandler.getWithMetaQuietly.and.returnValue(of({ data: null, meta: null }) as any);
    component.load(1);
    expect(component.entries).toEqual([]);
    expect(component.hasMore).toBeFalse();
  });

  /**
   * @description The link of the log of an application: its logs page.
   * @input log_app of the first installed application with a logs page (any - the core never
   *   needs a given application).
   * @output /admin/<id>/<its logs page>.
   */
  it('links the log of an application', () => {
    const app = APPS.find(item => !!item.logsPage)!;
    render([], meta(1, 1, app.id));
    expect(component.logUrl).toBe(`/admin/${app.id}/${app.logsPage}`);
    expect(component.logQuery(entry(1, { request_id: 'r' }))).toEqual({ request: 'r' });
    expect(component.logQuery(entry(1))).toEqual({ request: '' });
  });

  /**
   * @description Audit 2026-12-03: no log link without a log row (#2); a reference by the name of
   *   its record with the id in the tooltip (#6); a choice of a part by its name (#5); sizes and
   *   numbers readable (#14); empty values "null" in italics, not crossed out (#15, 2026-12-03).
   * @input an entry with a request but no log row: supplier_id 3 → 4 with names, an empty note
   *   filled, a price '121.50'; a checkpoint (part) status new → done, size_bytes 2048.
   * @output no link; 'Acme' → 'Kovo' with titles #3 / #4; the empty old value with rh-empty;
   *   '121,5' (cs number); the part's status by value_<type>_status_<value>; '2 KB'.
   */
  it('names references, choices of parts and readable values', () => {
    const el = render([
      entry(2, { request_id: 'r', has_log: false, changes: [
        { field: 'supplier_id', old: 3, new: 4, old_label: 'Acme', new_label: 'Kovo' },
        { field: 'notes', old: null, new: 'x' },
        { field: 'price', old: '100.00', new: '121.50' },
      ] }),
      entry(1, { record: { type: 'project_portal_checkpoint', id: 8, label: 'Design', own: false }, changes: [
        { field: 'status', old: 'new', new: 'done' }, { field: 'size_bytes', old: null, new: 2048 },
      ] }),
    ]);
    expect(el.querySelector('.rh-log')).toBeNull();
    const first = el.querySelectorAll('.rh-entry')[0];
    const olds = Array.from(first.querySelectorAll('.rh-old')) as HTMLElement[];
    const news = Array.from(first.querySelectorAll('.rh-new')) as HTMLElement[];
    expect([olds[0].textContent!.trim(), news[0].textContent!.trim()]).toEqual(['Acme', 'Kovo']);
    expect([olds[0].title, news[0].title]).toEqual(['#3', '#4']);
    expect(olds[1].classList).toContain('rh-empty');
    expect(olds[1].textContent!.trim()).toBe('record-history.value_empty');
    expect(news[1].classList).not.toContain('rh-empty');
    expect(news[2].textContent!.trim()).toBe('121,50');
    const part = component.entries[1];
    expect(component.valueOf(part.changes[0], 'new', part)).toBe('record-history.value_project_portal_checkpoint_status_done');
    expect(component.valueOf(part.changes[1], 'new', part)).toBe('record-history.value_project_portal_checkpoint_size_bytes_2048');
    ctx.i18n.getMergedSection.and.returnValue({}); // the section has no name of these values
    expect(component.valueOf(part.changes[0], 'new', part)).toBe('done');
    expect(component.valueOf(part.changes[1], 'new', part)).toBe('2 KB');
    expect(component.referenceOf(part.changes[0], 'new')).toBeNull();
  });

  /**
   * @description A failed load shows its own error (no global dialog - a quiet GET) with "Zkusit
   *   znovu", which asks for the same page again.
   * @input the first load fails; retry answers one entry.
   * @output load_error with the retry button; GET of page 1 again; the entry shown.
   */
  it('retries a failed load', () => {
    ctx.dataHandler.getWithMetaQuietly.and.returnValue(throwError(() => new Error('x')));
    fixture = TestBed.createComponent(RecordHistoryComponent);
    component = fixture.componentInstance;
    fixture.componentRef.setInput('type', 'shop_product');
    fixture.componentRef.setInput('recordId', 5);
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('.rh-state--error')!.textContent).toContain('record-history.load_error');
    ctx.dataHandler.getWithMetaQuietly.and.returnValue(of({ data: [entry(1)], meta: meta() }) as any);
    (el.querySelector('.rh-state--error .rh-more') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(ctx.dataHandler.getWithMetaQuietly).toHaveBeenCalledTimes(2);
    expect(component.entries.length).toBe(1);
    expect(ctx.alert.open).not.toHaveBeenCalled();
  });

  /**
   * @description Closing: the footer button and the close of the frame emit `closed`.
   * @input click on the close button of the footer.
   * @output closed emitted.
   */
  it('closes', () => {
    const el = render([]);
    const closed = spyOn(component.closed, 'emit');
    const buttons = Array.from(el.querySelectorAll('.am-footer .am-btn')) as HTMLButtonElement[];
    buttons[buttons.length - 1].click();
    expect(closed).toHaveBeenCalled();
  });
});
