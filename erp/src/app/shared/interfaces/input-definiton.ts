/**
 * @file input-definiton.ts
 * @path src/app/shared/interfaces/input-definiton.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description InputDefinition - one field of a form of FormBuilderComponent (type, label,
 *   validation, options, upload profile, visibility).
 * @dependencies UploadProfile (shared/utils/upload-rules).
 */

import { UploadProfile } from '../utils/upload-rules';

export interface InputDefinition {
  column_name: string;
  label: string;
  placeholder?: string;
  /**
   * Field type. 'avatar' = profile photo of the edited account (AvatarEditorComponent, edit mode
   * only - saved at once by its own endpoint, not with the form; `editable: false` shows it only).
   */
  type: string;
  required?: boolean;
  min?: number;
  /** Number fields: the largest value; text areas: the most characters (maxlength). */
  max?: number;
  pattern?: string;
  /** Validate the value with the password policy (Unicode rules, finding #37) instead of `pattern`. */
  passwordPolicy?: boolean;
  errorMessage?: string;
  /**
   * Choices of a select / multiselect. A multiselect shows a heading above every run of options
   * with the same `group` (e.g. the module of a permission) and `detail` as a small second line
   * (e.g. the technical key) - both optional, a list without them looks as before.
   */
  options?: { value: string; label: string; group?: string; detail?: string }[];
  defaultValue?: any;
  step?: number;
  editable?: boolean;
  show_in_edit?: boolean;
  show_in_create?: boolean;
  hide_in_edit?: boolean;
  /** Options shown but not selectable (select and multiselect), e.g. an order that has a project. */
  disabledOptionValues?: (string | number)[];
  hint?: string;
  /**
   * Attachment rules of a `'file'` / `'files'` field - profile of `GET upload-rules`
   * (App\Support\Uploads\AttachmentPolicy): allowed types, count and size limits.
   */
  uploadProfile?: UploadProfile;
}
