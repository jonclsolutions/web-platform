/**
 * @file embed-placements-editor.component.spec.ts
 * @path src/app/admin/components/embed-placements/embed-placements-editor.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of EmbedPlacementsEditorComponent: pages as tiles with their parts in
 *   order (labels in the admin language, Czech, else the key; a part no longer offered marked), the
 *   choice to add (offered parts not on the page yet), adding / moving / removing saved at once
 *   (the whole list), a failed save back to the last list with a message, read-only, loading
 *   failure and retry, nothing offered.
 * @dependencies createAdminTestContext (DataHandler spy, i18n stub in en)
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Subject, of, throwError } from 'rxjs';
import { EMBEDS_PER_PAGE, EmbedPlacementsEditorComponent } from './embed-placements-editor.component';
import { EmbedPlacementsResponse } from './embed-placements.models';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

const RESPONSE: EmbedPlacementsResponse = {
  pages: [
    { key: 'home', label_i18n: { cz: 'Úvod', en: 'Home' } },
    { key: 'contact', label_i18n: { cz: 'Kontakt' } },
  ],
  items: [
    { key: 'booking.list', app: 'booking', label_i18n: { cz: 'Rezervace – přehled', en: 'Bookings – all' } },
    { key: 'booking.event.1', app: 'booking', label_i18n: { cz: 'Rezervace – Kurz' } },
    { key: 'booking.event.2', app: 'booking', label_i18n: {} },
  ],
  placements: [
    { page: 'home', embed: 'booking.event.1' },
    { page: 'home', embed: 'booking.event.9' },
  ],
  can_update: true,
};

describe('EmbedPlacementsEditorComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<EmbedPlacementsEditorComponent>;
  let component: EmbedPlacementsEditorComponent;
  let el: HTMLElement;

  const create = async (answer: any = of(RESPONSE)) => {
    ctx = createAdminTestContext({ lang: 'en' });
    ctx.dataHandler.get.and.returnValue(answer);
    ctx.dataHandler.put.and.callFake(((_url: string, body: any) => of({ placements: body.placements })) as any);
    await TestBed.configureTestingModule({ imports: [EmbedPlacementsEditorComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(EmbedPlacementsEditorComponent);
    component = fixture.componentInstance;
    component.module = 'web';
    fixture.detectChanges();
    el = fixture.nativeElement;
  };
  const texts = (selector: string) => Array.from(el.querySelectorAll(selector)).map(node => node.textContent!.replace(/\s+/g, ' ').trim());
  const saved = () => ctx.dataHandler.put.calls.mostRecent().args;

  /**
   * @description Pages with their labels, the parts in order (en label, Czech label, a gone one
   *   marked), the choice without the parts already there, the editable lead.
   * @input RESPONSE in en.
   * @output GET embeds/web; pages 'Home', 'Kontakt'; home rows 'Rezervace – Kurz', the gone key with
   *   the mark; contact 'page_empty'; home choice offers list + event 2 (its key as the label).
   */
  it('lists the pages, their parts and the choice', async () => {
    await create();
    expect(ctx.dataHandler.get).toHaveBeenCalledWith('embeds/web');
    expect(texts('.ep-page-name')).toEqual(['Home', 'Kontakt']);
    expect(texts('.ep-page:first-child .ep-row-label')).toEqual(['Rezervace – Kurz', 'booking.event.9 embed-placements.gone']);
    expect(el.querySelectorAll('.ep-row--gone').length).toBe(1);
    expect(texts('.ep-page:last-child .ep-empty')).toEqual(['embed-placements.page_empty']);
    expect(texts('.ep-page:first-child option')).toEqual(['embed-placements.add_placeholder', 'Bookings – all', 'booking.event.2']);
    expect(texts('.ep-lead')).toEqual(['embed-placements.lead']);
  });

  /**
   * @description Adding, moving and removing save the whole list at once; nothing chosen / the
   *   first up / the last down / a page full do nothing.
   * @input add without a choice; choose booking.list on contact + add; move event 9 up; move event 1
   *   up (first); remove event 9; a page of 10.
   * @output PUT embeds/web with the lists in order; 3 PUTs only.
   */
  it('saves every change at once', async () => {
    await create();
    component.add('contact');
    expect(ctx.dataHandler.put).not.toHaveBeenCalled();

    const select = el.querySelectorAll('.ep-page')[1].querySelector('select') as HTMLSelectElement;
    select.value = 'booking.list';
    select.dispatchEvent(new Event('change'));
    fixture.detectChanges();
    (el.querySelectorAll('.ep-page')[1].querySelector('.ep-add-button') as HTMLButtonElement).click();
    expect(saved()).toEqual(['embeds/web', { placements: [
      { page: 'home', embed: 'booking.event.1' }, { page: 'home', embed: 'booking.event.9' }, { page: 'contact', embed: 'booking.list' },
    ] }]);

    fixture.detectChanges();
    (el.querySelectorAll('.ep-page')[0].querySelectorAll('.ep-icon')[2] as HTMLButtonElement).click(); // event 9 up
    expect(saved()[1].placements.filter((p: any) => p.page === 'home').map((p: any) => p.embed)).toEqual(['booking.event.9', 'booking.event.1']);
    component.move('home', 'booking.event.9', -1);
    component.move('home', 'booking.event.1', 1);
    component.move('home', 'missing', 1);

    fixture.detectChanges();
    (el.querySelectorAll('.ep-page')[0].querySelector('.ep-remove') as HTMLButtonElement).click();
    expect(saved()[1].placements.filter((p: any) => p.page === 'home').map((p: any) => p.embed)).toEqual(['booking.event.1']);
    expect(ctx.dataHandler.put).toHaveBeenCalledTimes(3);

    component.placements = Array.from({ length: EMBEDS_PER_PAGE }, (_, i) => ({ page: 'contact', embed: `booking.event.${i + 10}` }));
    component.choice['contact'] = 'booking.list';
    component.add('contact');
    expect(ctx.dataHandler.put).toHaveBeenCalledTimes(3);
  });

  /**
   * @description A failed save puts the last list back with a message; a save in progress blocks
   *   another change; the answer without a list keeps the sent one.
   * @input remove answered by an error; then a pending save + another change; then an answer {}.
   * @output placements back, role=alert save_error; one PUT while pending; the sent list kept.
   */
  it('goes back after a failed save', async () => {
    await create();
    ctx.dataHandler.put.and.returnValue(throwError(() => new Error('x')));
    component.remove('home', 'booking.event.9');
    fixture.detectChanges();
    expect(component.placements).toEqual(RESPONSE.placements);
    expect(texts('.ep-error[role="alert"]')).toEqual(['embed-placements.save_error']);

    const pending = new Subject<any>();
    ctx.dataHandler.put.calls.reset();
    ctx.dataHandler.put.and.returnValue(pending);
    component.remove('home', 'booking.event.9');
    component.remove('home', 'booking.event.1');
    expect(ctx.dataHandler.put).toHaveBeenCalledTimes(1);
    pending.next({});
    pending.complete();
    expect(component.placements).toEqual([{ page: 'home', embed: 'booking.event.1' }]);
    expect(component.saving).toBeFalse();
  });

  /**
   * @description Read only: no buttons, no choice, the read-only lead; a change does nothing.
   * @input can_update false; remove().
   * @output No .ep-row-actions / .ep-add; lead read_only; no PUT.
   */
  it('is read only without the permission', async () => {
    await create(of({ ...RESPONSE, can_update: false }));
    expect(el.querySelector('.ep-row-actions')).toBeNull();
    expect(el.querySelector('.ep-add')).toBeNull();
    expect(texts('.ep-lead')).toEqual(['embed-placements.read_only']);
    component.remove('home', 'booking.event.1');
    expect(ctx.dataHandler.put).not.toHaveBeenCalled();
  });

  /**
   * @description A failed load offers a retry; an answer without parts says nothing is offered; an
   *   empty answer gives empty lists.
   * @input error; retry answering no items; then null.
   * @output load_error + retry button; nothing_offered; pages [] / items [].
   */
  it('handles a failed load and nothing offered', async () => {
    await create(throwError(() => new Error('down')));
    expect(component.failed).toBeTrue();
    expect(el.querySelector('.ep-retry')).not.toBeNull();

    ctx.dataHandler.get.and.returnValue(of({ ...RESPONSE, items: [], placements: [] }));
    (el.querySelector('.ep-retry') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(texts('.ep-note')).toEqual(['embed-placements.nothing_offered']);

    ctx.dataHandler.get.and.returnValue(of(null));
    component.load();
    expect([component.pages, component.items, component.placements, component.canUpdate]).toEqual([[], [], [], false]);
  });
});
