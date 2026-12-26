/**
 * @file tokens.spec.ts
 * @path src/app/shared/styles/tokens.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Contrast of the grey text tokens of the administration (WCAG 2.1 AA, 4.5 : 1).
 */

/** @description Relative luminance of a #rrggbb colour (WCAG 2.1). */
function luminance(hex: string): number {
  const [r, g, b] = [1, 3, 5].map(at => parseInt(hex.slice(at, at + 2), 16) / 255)
    .map(value => value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4);
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/** @description Contrast of two colours, 1-21. */
function contrast(one: string, two: string): number {
  const [light, dark] = [luminance(one), luminance(two)].sort((a, b) => b - a);
  return (light + 0.05) / (dark + 0.05);
}

describe('colour tokens', () => {
  const root = document.documentElement;
  const token = (name: string) => getComputedStyle(root).getPropertyValue(name).trim();
  let before: string | null;

  beforeEach(() => before = root.getAttribute('data-theme'));
  afterEach(() => before === null ? root.removeAttribute('data-theme') : root.setAttribute('data-theme', before));

  /**
   * @description The quietest text is readable on every plain surface of the administration.
   * @input zinc-500 on white, zinc-50, zinc-100 and the page background, light and dark mode.
   * @output At least 4.5 : 1.
   */
  for (const theme of ['light', 'dark']) {
    it(`grey text is readable in the ${theme} mode`, () => {
      root.setAttribute('data-theme', theme);
      for (const surface of ['--color-white', '--color-zinc-50', '--color-zinc-100', '--color-sand-50']) {
        expect(contrast(token('--color-zinc-500'), token(surface))).withContext(surface).toBeGreaterThanOrEqual(4.5);
      }
    });
  }
});
