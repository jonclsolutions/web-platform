/**
 * @file media-slots-editor.component.spec.ts
 * @path src/app/admin/components/media-slots/media-slots-editor.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of MediaSlotsEditorComponent (the Media tab): the slots of a module
 *   grouped by page, the read-only lead, the empty module (shop), a failed load with a retry and a
 *   changed card.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (DataHandler spy, i18n stub).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { MediaSlotsEditorComponent } from './media-slots-editor.component';
import { MediaSlotInfo } from './media-slots.models';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

/** A slot of a page. */
const slot = (key: string, page: string): MediaSlotInfo => ({
  key, type: 'image', page, width: 600, height: 400, max_kb: 10240, default: null, media: null,
});

describe('MediaSlotsEditorComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<MediaSlotsEditorComponent>;
  let component: MediaSlotsEditorComponent;

  const create = async (response: any) => {
    ctx = createAdminTestContext();
    ctx.dataHandler.get.and.returnValue(response);
    await TestBed.configureTestingModule({ imports: [MediaSlotsEditorComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(MediaSlotsEditorComponent);
    component = fixture.componentInstance;
    component.module = 'web';
    component.labelSection = 'edit-website';
    fixture.detectChanges();
  };

  /**
   * @description The slots are grouped by page in the declared order; the page label falls back
   *   to the page name without a translation.
   * @input 3 slots (home, home, services); can_update true.
   * @output get('media/web'); groups home (2) + services (1); 3 cards; the editable lead; the
   *   label of a page with its text, the page name without it (never 'Cannot load text').
   */
  it('groups the slots by page', async () => {
    await create(of({ can_update: true, slots: [slot('home.a', 'home'), slot('home.b', 'home'), slot('services.c', 'services')] }));
    const el: HTMLElement = fixture.nativeElement;
    expect(ctx.dataHandler.get).toHaveBeenCalledWith('media/web');
    expect(component.groups.map(g => [g.page, g.slots.length])).toEqual([['home', 2], ['services', 1]]);
    expect(el.querySelectorAll('app-media-slot-card').length).toBe(3);
    expect(el.querySelector('.ms-editor-lead')?.textContent).toContain('media-slots.lead');
    expect(component.groups.map(g => g.label)).toEqual(['home', 'services']);
    ctx.i18n.findValue.and.callFake((path: string) => (path.endsWith('.media_page_home') ? 'Úvodní stránka' : null));
    expect(component.groups.map(g => g.label)).toEqual(['Úvodní stránka', 'services']);
  });

  /**
   * @description Without the update permission the lead says the tab is read-only; a module
   *   without media (the shop for now) shows the empty note.
   * @input can_update false, no slots.
   * @output lead read_only; note empty; no card.
   */
  it('shows the read-only lead and the empty module', async () => {
    await create(of({ can_update: false, slots: [] }));
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelector('.ms-editor-lead')?.textContent).toContain('media-slots.read_only');
    expect(el.querySelector('.ms-editor-note')?.textContent).toContain('media-slots.empty');
    expect(el.querySelector('app-media-slot-card')).toBeNull();
  });

  /**
   * @description A failed load offers a retry; a card that changed updates its slot.
   * @input get fails; retry answers one slot; onChanged(key, media).
   * @output load_error + retry button; after the click one card; the slot carries the medium.
   */
  it('retries a failed load and keeps a changed medium', async () => {
    await create(throwError(() => ({ status: 500 })));
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelector('.ms-editor-note')?.textContent).toContain('media-slots.load_error');

    ctx.dataHandler.get.and.returnValue(of({ can_update: true, slots: [slot('home.a', 'home')] }) as any);
    (el.querySelector('.ms-editor-retry') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(el.querySelectorAll('app-media-slot-card').length).toBe(1);

    const media = { type: 'image' as const, path: 'media/web/a.webp', variants: [], poster_path: null, width: 600, height: 400 };
    component.onChanged('home.a', media);
    expect(component.slots?.[0].media).toEqual(media);
  });
});
