/**
 * @file filter-columns.ts
 * @path src/app/shared/interfaces/filter-columns.ts
 * @project JS web-platform
 * @author JS
 * @created 2025
 * @description One field of the filter of an admin list (FilterFormBuilderComponent). Since the
 *   filter builder (2026-11-30, "Pole · Operátor · Hodnota") the type decides how the field is
 *   offered:
 *   - `number` - = ≠ > ≥ < ≤ (IDs, amounts, counts);
 *   - `date` - = > ≥ < ≤ by the day;
 *   - `select` - = ≠ with the `options` (two "=" of one field = any of them);
 *   - `text` / `email` / `search` - contains, equals, begins with;
 *   - `checkbox` - a quick toggle above the conditions (an own parameter of the list, e.g.
 *     "only unread"), sent as `key=true`;
 *   - a `select` with `quick: true` - a quick choice above the conditions (an own parameter of
 *     the list, e.g. the preset "needs attention"), sent as `key=value`;
 *   - `hidden` - not filterable, only offered in "Řadit podle" (with `canSort`).
 *   The API must declare every non-quick field (ListField of the list controller) - a field it
 *   does not know is refused with 422.
 */
export interface FilterColumns {
    /** @description Field key = the `f` of a condition / the parameter of a quick field. */
    key: string;
    /** @description Label of the field. */
    header: string;
    /** @description Hint of the value input (texts, numbers) or the "any" option (quick selects). */
    placeholder: string;
    /** @description number | date | select | text | email | search | checkbox | hidden. */
    type: string;
    /** @description Offered in "Řadit podle". */
    canSort: boolean;
    /** @description Values of a select. */
    options?: string[] | { value: string | number; label: string }[];
    /** @description A select shown as a quick choice (an own parameter of the list), not as conditions. */
    quick?: boolean;
}
