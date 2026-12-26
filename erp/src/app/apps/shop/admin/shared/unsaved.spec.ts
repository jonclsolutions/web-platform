/**
 * @file unsaved.spec.ts
 * @path src/app/apps/shop/admin/shared/unsaved.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the protection of unsaved changes.
 * @dependencies unsaved.ts
 */

import { formState, mayDiscard } from './unsaved';

describe('unsaved', () => {
  /**
   * @description Only what a person entered is a change.
   * @input  the same values as texts and numbers, empty in three ways, a calculated amount; another value; a chosen file
   * @output the same state; another state twice
   */
  it('compares what was entered', () => {
    const opened = formState({ name: 'Mug', price: 5, note: null, total: 10 }, ['total']);
    expect(formState({ name: 'Mug', price: '5', note: '', other: undefined, total: 20 }, ['total'])).toBe(opened);
    expect(formState({ name: 'Mug', price: 6, note: null }, ['total'])).not.toBe(opened);
    expect(formState({ file: new File([''], 'a.jpg') })).toBe('{"file":"a.jpg"}');
    expect(formState(undefined)).toBe('');
  });

  /** @description Asks only when there is something to lose. @input no change; a change @output true without a question; the answer */
  it('asks only about changes', async () => {
    const dialog = jasmine.createSpyObj('ConfirmDialogService', ['open']);
    dialog.open.and.resolveTo(false);
    const i18n = { getValue: (key: string) => key } as any;
    expect(await mayDiscard(false, dialog, i18n)).toBeTrue();
    expect(dialog.open).not.toHaveBeenCalled();
    expect(await mayDiscard(true, dialog, i18n)).toBeFalse();
  });
});
