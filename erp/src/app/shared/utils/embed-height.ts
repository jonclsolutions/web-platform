/**
 * @file embed-height.ts
 * @path src/app/shared/utils/embed-height.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The height of an embedded page (a part of one application shown in an iframe on a
 *   page of another - EmbedRegistry of the API): the embedded page reports its height to the page
 *   around it, the frame (EmbedFrameComponent) takes it - no second scroll bar. Same site only for
 *   now: the message goes to the own origin and the frame accepts only that origin and its own
 *   window. A move to another page inside the frame is reported too - the frame brings its top
 *   into view (audit B1: the visitor would see the middle of the next page).
 * @usage reportEmbedHeight(window, element.scrollHeight) / reportEmbedNavigation(window) inside;
 *   embedHeightOf(event.data) / isEmbedNavigation(event.data) outside.
 * @dependencies none
 */

/** Type of the message with the height. */
export const EMBED_HEIGHT_MESSAGE = 'js-embed:height';

/** The message with the height of an embedded page. */
export interface EmbedHeightMessage {
  type: typeof EMBED_HEIGHT_MESSAGE;
  height: number;
}

/** Highest height taken (px) - a broken page never makes a frame endless. */
export const EMBED_MAX_HEIGHT = 20000;

/**
 * @description Reports the height of the page to the page around it (nothing when the page is not
 *   embedded); only to the own origin.
 * @param win Window of the embedded page.
 * @param height Height of its content (px).
 * @returns true = reported.
 */
export function reportEmbedHeight(win: Window, height: number): boolean {
  if (win.parent === win) return false;
  const message: EmbedHeightMessage = { type: EMBED_HEIGHT_MESSAGE, height: Math.ceil(height) };
  win.parent.postMessage(message, win.location.origin);
  return true;
}

/**
 * @description The data of a message is a height (a positive number up to EMBED_MAX_HEIGHT).
 * @param data Data of a message event.
 * @returns The height, null for anything else.
 */
export function embedHeightOf(data: unknown): number | null {
  const message = data as Partial<EmbedHeightMessage> | null;
  if (!message || typeof message !== 'object' || message.type !== EMBED_HEIGHT_MESSAGE) return null;
  const height = Number(message.height);
  return Number.isFinite(height) && height > 0 ? Math.min(Math.ceil(height), EMBED_MAX_HEIGHT) : null;
}

/** Type of the message of a move to another page inside the frame. */
export const EMBED_NAVIGATED_MESSAGE = 'js-embed:navigated';

/**
 * @description Reports a move to another page inside the frame to the page around it (nothing
 *   when the page is not embedded) - the frame shows its top.
 * @param win Window of the embedded page.
 * @returns Whether it was reported.
 */
export function reportEmbedNavigation(win: Window): boolean {
  if (win.parent === win) return false;
  win.parent.postMessage({ type: EMBED_NAVIGATED_MESSAGE }, win.location.origin);
  return true;
}

/**
 * @description The data of a message is a move to another page inside the frame.
 * @param data `MessageEvent.data`.
 * @returns true for `{ type: 'js-embed:navigated' }`.
 */
export function isEmbedNavigation(data: unknown): boolean {
  return !!data && typeof data === 'object' && (data as { type?: unknown }).type === EMBED_NAVIGATED_MESSAGE;
}

/**
 * @description Prepares the document of an embedded page: a transparent background (the page
 *   around shows through) and the root of the application without the offset / full-screen height
 *   of the standalone pages (app.component.css - the top of the page would be cut off, the frame
 *   could never shrink).
 * @param doc Document of the embedded page.
 */
export function prepareEmbeddedDocument(doc: Document): void {
  doc.documentElement.style.background = 'transparent';
  doc.body.style.background = 'transparent';
  const root = doc.querySelector('app-root') as HTMLElement | null;
  root?.style.setProperty('margin-top', '0');
  root?.style.setProperty('min-height', '0');
}
