/**
 * @file play-rise.ts
 * @path src/app/apps/web/public/motion/play-rise.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The rise of `appReveal` played by a component: for blocks that must show together with
 *   another one, not when they get into the window themselves.
 * @dependencies motion (animate, stagger), motion-presets
 */
import { animate, stagger } from 'motion';
import { GROUP_STAGGER, SPRING_UI } from './motion-presets';

/**
 * @description Fades the elements in while they rise to their place, one after another.
 * @usage `playRise([box, ...cards], 0.1)` outside the Angular zone, when motion is allowed.
 * @param elements The elements, in the order of the entrance.
 * @param delay Seconds before the first one.
 * @returns Resolved when they rest and their inline styles are removed (their own CSS applies).
 */
export function playRise(elements: HTMLElement[], delay = 0): Promise<void> {
  elements.forEach(element => { element.style.opacity = '0'; });
  return animate(elements, { opacity: [0, 1], y: [28, 0] }, { ...SPRING_UI, delay: stagger(GROUP_STAGGER, { startDelay: delay }) })
    // one frame later: Motion commits the final keyframe right after `finished` resolves
    .finished.then(() => new Promise<void>(resolve => requestAnimationFrame(() => {
      elements.forEach(element => { element.style.opacity = ''; element.style.transform = ''; });
      resolve();
    })));
}
