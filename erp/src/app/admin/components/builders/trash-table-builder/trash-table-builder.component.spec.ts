/**
 * @file trash-table-builder.component.spec.ts
 * @path src/app/admin/components/builders/trash-table-builder/trash-table-builder.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of TrashTableBuilderComponent – the trash (soft-deleted rows) table:
 *   restore, permanent delete, "empty trash", permission for trash actions and cell formatting.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (DataHandler spy, confirm/alert spies, permission stub, i18n stub)
 */

import { of } from 'rxjs';
import { Component, TemplateRef, ViewChild } from '@angular/core';
import { ComponentFixture, TestBed, fakeAsync, flush } from '@angular/core/testing';
import { TrashTableBuilderComponent } from './trash-table-builder.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('TrashTableBuilderComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<TrashTableBuilderComponent>;
  let component: TrashTableBuilderComponent;

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [TrashTableBuilderComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(TrashTableBuilderComponent);
    component = fixture.componentInstance;
    component.apiEndpoint = 'core/links';
    component.data = [{ id: 1 }, { id: 2 }];
  });

  /**
   * @description Each row has a "restore" and a "delete permanently" action with translated labels.
   * @input  new component (translations$ emitted)
   * @output buttons: restore ('trash-table-builder.btn_restore'), delete ('trash-table-builder.btn_delete_permanently')
   */
  it('builds the row buttons from translations', () => {
    expect(component.buttons.map(b => [b.action, b.display_name])).toEqual([
      ['restore', 'trash-table-builder.btn_restore'],
      ['delete', 'trash-table-builder.btn_delete_permanently']
    ]);
  });

  /**
   * @description Restoring asks first, then POSTs …/restore, removes the row and notifies the page.
   * @input  confirm → true; handleAction(row 1, 'restore')
   * @output post('core/links/1/restore', {}); rows [2]; itemRestored emitted; success alert
   */
  it('restores a row after confirmation', fakeAsync(() => {
    let restored = 0;
    component.itemRestored.subscribe(() => restored++);
    component.handleAction({ id: 1 }, 'restore');
    flush();
    expect(ctx.confirm.open).toHaveBeenCalledWith('trash-table-builder.restore_confirm_title', 'trash-table-builder.restore_confirm_message');
    expect((ctx.dataHandler as any).post).toHaveBeenCalledWith('core/links/1/restore', {});
    expect(component.data.map(d => d.id)).toEqual([2]);
    expect(restored).toBe(1);
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'trash-table-builder.item_restored_message', 'success');
  }));

  /**
   * @description Permanent delete uses force_delete=true.
   * @input  confirm → true; handleAction(row 2, 'delete')
   * @output delete('core/links/2?force_delete=true'); itemDeletedPermanently emitted
   */
  it('deletes a row permanently', fakeAsync(() => {
    let deleted = 0;
    component.itemDeletedPermanently.subscribe(() => deleted++);
    component.handleAction({ id: 2 }, 'delete');
    flush();
    expect((ctx.dataHandler as any).delete).toHaveBeenCalledWith('core/links/2?force_delete=true');
    expect(deleted).toBe(1);
  }));

  /**
   * @description Nothing happens when the confirmation is cancelled or the row has no id.
   * @input  confirm → false for restore; handleAction({}, 'delete')
   * @output no post, no delete
   */
  it('does nothing when cancelled or without id', fakeAsync(() => {
    ctx.confirm.open.and.returnValue(Promise.resolve(false));
    component.handleAction({ id: 1 }, 'restore');
    component.handleAction({}, 'delete');
    flush();
    expect((ctx.dataHandler as any).post).not.toHaveBeenCalled();
    expect((ctx.dataHandler as any).delete).not.toHaveBeenCalled();
  }));

  /**
   * @description "Empty trash" deletes every trashed row of the endpoint.
   * @input  confirm → true; handleToolbarAction('deleteAll')
   * @output delete('core/links/force-delete-all'); data []; itemDeletedPermanently emitted
   */
  it('empties the trash', fakeAsync(() => {
    let deleted = 0;
    component.itemDeletedPermanently.subscribe(() => deleted++);
    component.handleToolbarAction('deleteAll');
    flush();
    expect((ctx.dataHandler as any).delete).toHaveBeenCalledWith('core/links/force-delete-all');
    expect(component.data).toEqual([]);
    expect(deleted).toBe(1);
  }));

  /**
   * @description When the API keeps some rows (e.g. customers with orders, finding #22) the
   *   trash is not cleared locally and a warning with the counts is shown.
   * @input  delete answers { deleted_count: 1, skipped_count: 2 }; deleteAll() confirmed;
   *         some_items_kept_message 'D {deleted} S {skipped}'
   * @output alert ('trash-table-builder.warning_title', 'D 1 S 2', 'warning'); data kept; itemDeletedPermanently emitted
   */
  it('warns when the API kept some rows', fakeAsync(() => {
    ctx.i18n.getValue.and.callFake((p: string) => (p === 'trash-table-builder.some_items_kept_message' ? 'D {deleted} S {skipped}' : p));
    (ctx.dataHandler as any).delete.and.returnValue(of({ deleted_count: 1, skipped_count: 2 }));
    const before = [...component.data];
    let deleted = 0;
    component.itemDeletedPermanently.subscribe(() => deleted++);
    component.handleToolbarAction('deleteAll');
    flush();
    expect(ctx.alert.open).toHaveBeenCalledWith('trash-table-builder.warning_title', 'D 1 S 2', 'warning');
    expect(component.data).toEqual(before);
    expect(deleted).toBe(1);
  }));

  /**
   * @description Emptying an already empty trash only warns.
   * @input  data []; deleteAll()
   * @output alert ('trash-table-builder.warning_title', 'trash-table-builder.no_items_to_delete_message', 'warning'); no confirm, no request
   */
  it('warns when the trash is already empty', () => {
    component.data = [];
    component.deleteAll();
    expect(ctx.alert.open).toHaveBeenCalledWith('trash-table-builder.warning_title', 'trash-table-builder.no_items_to_delete_message', 'warning');
    expect(ctx.confirm.open).not.toHaveBeenCalled();
  });

  /**
   * @description Trash actions need the page's delete permission ("a|b" = any of them).
   * @input  deletePermission 'x-delete|x-admin'; granted [] then ['x-admin']; no deletePermission
   * @output canManageTrash false, true, true; empty-trash button showIf follows it; colspan without/with the action column
   */
  it('checks the trash permission', () => {
    component.columnDefinitions = [{ key: 'a' }, { key: 'b' }] as any;
    component.deletePermission = 'x-delete|x-admin';
    ctx.permissions.granted = new Set();
    expect(component.canManageTrash).toBeFalse();
    expect(component.deleteAllButtonConfig[0].showIf).toBeFalse();
    expect(component.colspanValue).toBe(2);
    ctx.permissions.granted = new Set(['x-admin']);
    expect(component.canManageTrash).toBeTrue();
    expect(component.colspanValue).toBe(3);
    component.deletePermission = undefined;
    expect(component.canManageTrash).toBeTrue();
  });

  /**
   * @description Deleting for good may need its own permission: without it only Restore is offered.
   * @input  permanentDeletePermission 'x-permanent'; granted ['x-delete'] then also ['x-permanent']
   * @output restore, no empty-trash button; restore + delete, the button
   */
  it('checks the permission to delete for good', () => {
    component.deletePermission = 'x-delete';
    component.permanentDeletePermission = 'x-permanent';
    ctx.permissions.granted = new Set(['x-delete']);
    expect(component.allowedButtons.map(button => button.action)).toEqual(['restore']);
    expect(component.deleteAllButtonConfig[0].showIf).toBeFalse();
    ctx.permissions.granted = new Set(['x-delete', 'x-permanent']);
    expect(component.allowedButtons.map(button => button.action)).toEqual(['restore', 'delete']);
    expect(component.deleteAllButtonConfig[0].showIf).toBeTrue();
  });

  /**
   * @description Cells: booleans use shared yes/no, arrays are joined, objects become JSON.
   * @input  getCellValue for boolean 1, array ['a','b'], object { x: 1 }
   * @output 'shared.yes', 'a, b', '{"x":1}'
   */
  it('formats trash cells', () => {
    expect(component.getCellValue({ v: 1 }, { key: 'v', type: 'boolean' } as any)).toBe('shared.yes');
    expect(component.getCellValue({ v: ['a', 'b'] }, { key: 'v', type: 'array' } as any)).toBe('a, b');
    expect(component.getCellValue({ v: { x: 1 } }, { key: 'v', type: 'object' } as any)).toBe('{"x":1}');
  });

  /**
   * @description Unknown toolbar actions are ignored.
   * @input  handleToolbarAction('other')
   * @output no confirm dialog
   */
  it('ignores unknown toolbar actions', () => {
    component.handleToolbarAction('other');
    expect(ctx.confirm.open).not.toHaveBeenCalled();
  });
  /**
   * @description Remaining cell types: currency (column code / EUR default / empty / fallback),
   *   dates (default shortDate, empty), boolean false, images with the base URL, non-array /
   *   non-object values unchanged, nested keys; texts from the trash section.
   * @input getCellValue for each type and edge value.
   * @output Formatted strings as listed; strings proxy and t() use 'trash-table-builder'.
   */
  it('formats every cell type', () => {
    const cell = (v: any, column: any) => component.getCellValue({ v, n: { x: 'deep' } }, { key: 'v', ...column });
    expect(cell(12.5, { type: 'currency', currencyCode: 'czk' })).toContain('Kč');
    expect(cell(12.5, { type: 'currency' })).toContain('€');
    expect(cell('', { type: 'currency' })).toBe('');
    expect(cell('abc', { type: 'currency' })).toBe('abc EUR');
    expect(cell('2026-03-04', { type: 'date', format: 'd.M.yyyy' })).toBe('4. 3. 2026');
    expect(cell('2026-03-04T05:06:00', { type: 'date', format: 'short' })).toBe('4. 3. 2026 05:06');
    expect(cell('2026-03-04', { type: 'date' })).toBeTruthy();
    expect(cell(null, { type: 'date' })).toBe('');
    expect(cell(0, { type: 'boolean' })).toBe('shared.no');
    component.uploadsBaseUrl = 'https://cdn/';
    expect(cell('a.png', { type: 'image' })).toBe('https://cdn/a.png');
    expect(cell('', { type: 'image' })).toBe('');
    expect(cell('x', { type: 'array' })).toBe('x');
    expect(cell('x', { type: 'object' })).toBe('x');
    expect(cell('plain', {})).toBe('plain');
    expect(component.getCellValue({ n: { x: 'deep' } }, { key: 'n.x' } as any)).toBe('deep');
    expect(component.strings.title).toBe('trash-table-builder.title');
    expect(component.t('a')).toBe('trash-table-builder.a');
  });

  /**
   * @description The trash footer is one row too: Delete all and the width toggle on the left,
   *   the page's paging template on the right; the toggle switches the width (aria-pressed).
   * @input  footer template with a marker; click on the width toggle
   * @output marker inside .table-footer-pager; no checkbox; isFullWidth false, aria-pressed 'false'
   */
  it('shows the paging in the one-row footer and toggles the width', () => {
    @Component({ standalone: true, template: '<ng-template #pager><span class="pager-marker">P</span></ng-template>' })
    class HostPagerComponent { @ViewChild('pager', { static: true }) pager!: TemplateRef<unknown>; }
    const host = TestBed.createComponent(HostPagerComponent);
    host.detectChanges();
    component.footer = host.componentInstance.pager;
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('.table-footer .table-footer-pager .pager-marker')).not.toBeNull();
    expect(el.querySelector('.checkbox-container')).toBeNull();
    const toggle = el.querySelector('.table-width-toggle') as HTMLButtonElement;
    toggle.click();
    fixture.detectChanges();
    expect(component.isFullWidth).toBeFalse();
    expect(toggle.getAttribute('aria-pressed')).toBe('false');
  });

  /**
   * @description On a phone the deleted records are cards; a tap opens a window with all the
   *   values and the actions Restore / Delete permanently; an action closes the window and runs
   *   as from the row button (its confirmation first). Without the trash permission the window
   *   only shows the values.
   * @input  2 rows (name, deleted_at), phone; tap card 1; Restore (confirm → true); then no permission
   * @output 2 cards, no table; window titled 'Link A' with the values; restore POSTed and the
   *   window closed; without the permission no actions in the window
   */
  it('shows deleted records as cards with a window of actions on a phone', fakeAsync(() => {
    component.columnDefinitions = [
      { key: 'id', header: 'ID', type: 'text' },
      { key: 'name', header: 'Name', type: 'text' },
      { key: 'deleted_at', header: 'Deleted', type: 'date' },
    ] as any;
    component.data = [{ id: 1, name: 'Link A', deleted_at: '2026-11-20T10:00:00Z' }, { id: 2, name: 'Link B', deleted_at: null }];
    component.isPhone = true;
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('table')).toBeNull();
    const cards = Array.from(el.querySelectorAll('.table-card')) as HTMLElement[];
    expect(cards.map(c => c.querySelector('.table-card-title')!.textContent!.trim())).toEqual(['Link A', 'Link B']);

    cards[0].click();
    fixture.detectChanges();
    expect(el.querySelector('app-admin-modal .am-title')!.textContent!.trim()).toBe('Link A');
    expect(Array.from(el.querySelectorAll('.trash-record-row dt')).map(d => d.textContent!.trim())).toEqual(['ID', 'Name', 'Deleted']);
    expect(el.querySelectorAll('app-record-actions button').length).toBe(2);

    ctx.confirm.open.and.returnValue(Promise.resolve(true));
    ctx.dataHandler.post.and.returnValue(of({}) as any);
    component.onCardAction('restore');
    flush();
    fixture.detectChanges();
    expect(component.openedItem).toBeNull();
    expect(ctx.dataHandler.post).toHaveBeenCalledWith('core/links/1/restore', {});

    spyOnProperty(component, 'canManageTrash').and.returnValue(false);
    component.openCard(component.data[0]);
    fixture.detectChanges();
    expect(el.querySelector('app-record-actions')).toBeNull();
    expect(el.querySelector('app-admin-modal')).not.toBeNull();
  }));

  /**
   * @description A value of a select field shows its translated option (as in the active
   *   table), not its stored code; a value without an option stays as it is.
   * @input  inputDefinitions thema with option support → 'Support of a project'; values 'support', 'x'
   * @output 'Support of a project'; 'x'
   */
  it('shows the translated option of a select value', () => {
    component.inputDefinitions = [{ column_name: 'thema', type: 'select', options: [{ value: 'support', label: 'Support of a project' }] }] as any;
    const col = { key: 'thema', header: 'Topic', type: 'text' } as any;
    expect(component.getCellValue({ thema: 'support' }, col)).toBe('Support of a project');
    expect(component.getCellValue({ thema: 'x' }, col)).toBe('x');
  });

  /**
   * @description The trash table has the same column widths by content as the active table (on
   *   by default): ID and dates fit their content, texts share the rest.
   * @input  columns id, name, deleted_at (date); 1 row on a desktop
   * @output table.auto-widths; headers and cells fit, flex, fit
   */
  it('fits short columns to their content like the active table', () => {
    component.columnDefinitions = [
      { key: 'id', header: 'ID', type: 'text' },
      { key: 'name', header: 'Name', type: 'text' },
      { key: 'deleted_at', header: 'Deleted', type: 'date' },
    ] as any;
    component.data = [{ id: 1, name: 'Link A', deleted_at: '2026-11-20T10:00:00Z' }];
    component.isPhone = false;
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const kind = (cells: NodeListOf<Element>) => Array.from(cells).filter(c => c.matches('.col-fit, .col-flex')).map(c => c.classList.contains('col-fit') ? 'fit' : 'flex');
    expect(component.autoColumnWidths).toBeTrue();
    expect(el.querySelector('table')!.classList).toContain('auto-widths');
    expect(kind(el.querySelectorAll('thead th'))).toEqual(['fit', 'flex', 'fit']);
    expect(kind(el.querySelectorAll('tbody td'))).toEqual(['fit', 'flex', 'fit']);
  });
});
