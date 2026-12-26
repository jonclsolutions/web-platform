/**
 * @file unsaved.ts
 * @path src/app/admin/shared-forms/unsaved.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Protects the forms of the administration against losing the work by one key: compares the form with the state it was opened
 *   with and asks before it is closed.
 * @dependencies ConfirmDialogService, texts `form-builder.discard_*` of the core
 */

import { AdminLocalizationService } from '../../core/services/admin-localization.service';
import { ConfirmDialogService } from '../../core/services/confirm-dialog.service';

/**
 * @description Text of the entered values: an empty text, null and a missing value are the same, a number is the same as its text (a form gives
 *   back texts), a chosen file counts by its name.
 * @param value Edited record.
 * @param ignored Keys that change without the user (calculated amounts).
 */
export function formState(value: unknown, ignored: readonly string[] = []): string {
  return JSON.stringify(value, (key, field) => {
    if (ignored.includes(key) || field === null || field === '' || field === undefined) return undefined;
    if (field instanceof File) return field.name;
    return typeof field === 'number' ? String(field) : field;
  }) ?? '';
}

/**
 * @description Asks whether to give the changes up; at once true when there are none.
 * @param changed Whether something was entered.
 */
export function mayDiscard(changed: boolean, dialog: ConfirmDialogService, i18n: AdminLocalizationService): Promise<boolean> {
  const text = (key: string) => i18n.getValue(`form-builder.${key}`);
  return changed
    ? dialog.open(text('discard_confirm_title'), text('discard_confirm_message'), { confirm: text('discard_confirm_button'), cancel: text('discard_keep_button') })
    : Promise.resolve(true);
}
