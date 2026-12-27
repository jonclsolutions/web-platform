/**
 * @file play-rise.spec.ts
 * @path src/app/apps/web/public/motion/play-rise.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit test of playRise: hidden at once, at rest without inline styles.
 * @dependencies motion (the real library)
 */
import { playRise } from './play-rise';

describe('playRise', () => {
  /**
   * @description Two elements rise one after another.
   * @input two elements in the page.
   * @output opacity 0 right after the call; at the end no inline opacity and transform.
   */
  it('hides the elements and lets them rise', async () => {
    const elements = [0, 1].map(() => document.body.appendChild(document.createElement('div')));
    const done = playRise(elements);
    expect(elements.map(element => getComputedStyle(element).opacity)).toEqual(['0', '0']);
    await done;
    expect(elements.map(element => element.style.opacity + element.style.transform)).toEqual(['', '']);
    elements.forEach(element => element.remove());
  });
});
