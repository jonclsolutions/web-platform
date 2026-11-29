/**
 * @file global-styles.spec.ts
 * @path src/app/shared/styles/global-styles.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the global styles (src/styles.css, loaded by the test build too): the
 *   page is never wider than the room for its content. The custom scrollbar of the page takes room
 *   (it is not an overlay), so a `width: 100vw` (the scrollbar included) made the body wider than
 *   the page and a phone zoomed the whole administration out (~5px wider than the display).
 * @dependencies src/styles.css (angular.json test "styles"), a real browser layout (Karma Chrome).
 */

describe('Global styles', () => {
  let tall: HTMLElement;

  beforeEach(() => {
    // content taller than the window and a scrollbar always shown - the case of a long page
    tall = document.createElement('div');
    tall.style.height = '3000px';
    document.body.appendChild(tall);
    document.documentElement.style.overflowY = 'scroll';
  });

  afterEach(() => {
    tall.remove();
    document.documentElement.style.removeProperty('overflow-y');
  });

  /**
   * @description The custom scrollbar takes room, and the body is not wider than the room left
   *   for the content (no `width: 100vw` - the page would grow by the scrollbar and a phone would
   *   zoom it out).
   * @input global styles; a page taller than the window with the scrollbar shown
   * @output scrollbar > 0 px; body width <= the width of the page without the scrollbar
   */
  it('keeps the body within the page next to the scrollbar', () => {
    const page = document.documentElement.clientWidth;
    const scrollbar = window.innerWidth - page;
    expect(scrollbar).withContext('the custom scrollbar takes room (otherwise the test proves nothing)').toBeGreaterThan(0);
    expect(document.body.getBoundingClientRect().width).toBeLessThanOrEqual(page);
  });
});
