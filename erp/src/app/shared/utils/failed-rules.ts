/**
 * @file failed-rules.ts
 * @path src/app/shared/utils/failed-rules.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reasons of a refused form in the language of the administration: the API tells which rule each field broke (`failed`), the texts are
 *   in `data-handler.rules`. A field refused by a rule of its own keeps the message of the API.
 */

/** What the API sends about a refused form. */
export interface RefusedForm {
  errors?: Record<string, string[] | string>;
  failed?: Record<string, { rule: string; limit?: string }>;
}

/**
 * @description Text for every refused field.
 * @param answer Body of the 422 answer.
 * @param texts Texts of the rules by their name ({limit} = the limit of the rule).
 * @returns Field (as the API names it) => reason.
 */
export function fieldReasons(answer: RefusedForm | null | undefined, texts: Record<string, string> | undefined): Record<string, string> {
  const reasons: Record<string, string> = {};
  for (const [field, messages] of Object.entries(answer?.errors ?? {})) {
    const failed = answer?.failed?.[field];
    const text = failed ? texts?.[failed.rule] : undefined;
    reasons[field] = text && (failed!.limit !== undefined || !text.includes('{limit}')) ? text.replace('{limit}', failed!.limit ?? '') : [messages].flat().join(' ');
  }
  return reasons;
}
