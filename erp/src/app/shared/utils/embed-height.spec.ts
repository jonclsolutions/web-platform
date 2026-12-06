/**
 * @file embed-height.spec.ts
 * @path src/app/shared/utils/embed-height.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of embed-height.ts: the height is reported only from inside a frame and
 *   only to the own origin; a message is a height only with its type and a positive number (capped);
 *   the document of an embedded page is transparent and its root without the offset.
 * @dependencies none (fake windows)
 */

import {
  EMBED_HEIGHT_MESSAGE, EMBED_MAX_HEIGHT, EMBED_NAVIGATED_MESSAGE, embedHeightOf, isEmbedNavigation, prepareEmbeddedDocument,
  reportEmbedHeight, reportEmbedNavigation,
} from './embed-height';

describe('embed-height', () => {
  /**
   * @description Inside a frame the rounded height goes to the parent with the own origin; a page
   *   that is not embedded reports nothing.
   * @input A window with another parent (origin https://site.cz), height 300.2; a window that is its own parent.
   * @output postMessage({type, height: 301}, 'https://site.cz'), true; then false.
   */
  it('reports the height to the own origin only from a frame', () => {
    const parent = jasmine.createSpyObj('Window', ['postMessage']);
    const inner = { parent, location: { origin: 'https://site.cz' } } as unknown as Window;
    expect(reportEmbedHeight(inner, 300.2)).toBeTrue();
    expect(parent.postMessage).toHaveBeenCalledOnceWith({ type: EMBED_HEIGHT_MESSAGE, height: 301 }, 'https://site.cz');

    const alone = {} as any;
    alone.parent = alone;
    expect(reportEmbedHeight(alone as Window, 300)).toBeFalse();
  });

  /**
   * @description Only a message of the type with a positive finite number is a height; a huge one is capped.
   * @input the message 420.4; type wrong; 0; NaN; a string; null; 10 000 000.
   * @output 421; null ×5; EMBED_MAX_HEIGHT.
   */
  it('reads a height from a message', () => {
    expect(embedHeightOf({ type: EMBED_HEIGHT_MESSAGE, height: 420.4 })).toBe(421);
    expect(embedHeightOf({ type: 'other', height: 400 })).toBeNull();
    expect(embedHeightOf({ type: EMBED_HEIGHT_MESSAGE, height: 0 })).toBeNull();
    expect(embedHeightOf({ type: EMBED_HEIGHT_MESSAGE, height: NaN })).toBeNull();
    expect(embedHeightOf('height')).toBeNull();
    expect(embedHeightOf(null)).toBeNull();
    expect(embedHeightOf({ type: EMBED_HEIGHT_MESSAGE, height: 10_000_000 })).toBe(EMBED_MAX_HEIGHT);
  });

  /**
   * @description The document of an embedded page: transparent and its root without the offset;
   *   a document without the root of the application is fine too.
   * @input A new document with app-root; a document without it.
   * @output Backgrounds transparent; app-root margin-top 0, min-height 0; no error.
   */
  it('prepares the document of an embedded page', () => {
    const doc = document.implementation.createHTMLDocument('embed');
    const root = doc.createElement('app-root');
    doc.body.appendChild(root);
    prepareEmbeddedDocument(doc);
    expect(doc.documentElement.style.background).toContain('transparent');
    expect(doc.body.style.background).toContain('transparent');
    expect([root.style.marginTop, root.style.minHeight]).toEqual(['0px', '0px']);
    expect(() => prepareEmbeddedDocument(document.implementation.createHTMLDocument('x'))).not.toThrow();
  });

  /**
   * @description A move to another page inside a frame goes to the parent with the own origin
   *   (nothing when not embedded); only that message type is a move.
   * @input A window with another parent; a window that is its own parent; messages.
   * @output postMessage({type navigated}, origin), true; false; true for the type, false otherwise.
   */
  it('reports a move to another page inside the frame', () => {
    const parent = jasmine.createSpyObj('Window', ['postMessage']);
    const inner = { parent, location: { origin: 'https://site.cz' } } as unknown as Window;
    expect(reportEmbedNavigation(inner)).toBeTrue();
    expect(parent.postMessage).toHaveBeenCalledOnceWith({ type: EMBED_NAVIGATED_MESSAGE }, 'https://site.cz');
    const alone = {} as any;
    alone.parent = alone;
    expect(reportEmbedNavigation(alone as Window)).toBeFalse();

    expect(isEmbedNavigation({ type: EMBED_NAVIGATED_MESSAGE })).toBeTrue();
    expect([isEmbedNavigation({ type: EMBED_HEIGHT_MESSAGE }), isEmbedNavigation(null), isEmbedNavigation('js-embed:navigated')]).toEqual([false, false, false]);
  });
});
