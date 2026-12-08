/**
 * @file count-up.directive.ts
 * @path src/app/apps/web/public/motion/count-up.directive.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description A figure of a public page that counts up once when it comes into view ("4", "10+",
 *   "3 roky" → 0 … 4 with the rest of the text kept). The element always holds the final text first
 *   (search engines, no JavaScript, reduced motion, a browser without IntersectionObserver); only
 *   then, when it becomes visible, the number runs from 0 to its value and ends on the exact text.
 *   A text without a number stays as it is. A new value (another language) is shown at once.
 * @usage `<span aria-hidden="true" [appCountUp]="t?.stats?.s1?.num"></span>` + the same text for
 *   screen readers (they would read the running number otherwise).
 * @dependencies WebMotionService (shared observer, reduced motion, outside the zone), motion
 *   (animate), motion-presets (easeOut)
 */

import { Directive, ElementRef, Input, OnChanges, OnDestroy, inject } from '@angular/core';
import { animate } from 'motion';
import { WebMotionService } from './web-motion.service';
import { easeOut } from './motion-presets';

/** @description How long the counting runs (seconds). */
export const COUNT_UP_DURATION = 1.4;

/** @description A text with a number: the text before it, the whole number, the text after it. */
const NUMBER_IN_TEXT = /^(\D*)(\d+)(.*)$/s;

@Directive({
  selector: '[appCountUp]',
  standalone: true,
})
export class CountUpDirective implements OnChanges, OnDestroy {
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private readonly motion = inject(WebMotionService);

  /** Final text of the figure (e.g. "10+"). */
  @Input('appCountUp') value: string | null | undefined = '';

  /** The counting has been planned or played (it runs once per page). */
  private planned = false;
  /** Stops watching the element. */
  private stopWatching: () => void = () => {};
  /** Stops a running count. */
  private stopCount: () => void = () => {};

  /** @description Shows the final text and plans the counting on the first value. */
  ngOnChanges(): void {
    this.stopCount();
    this.host.textContent = this.value ?? '';
    if (!this.planned && this.value && this.motion.canReveal() && !this.motion.isReduced()) {
      const parts = NUMBER_IN_TEXT.exec(this.value);
      if (parts) {
        this.planned = true;
        this.stopWatching = this.motion.whenVisible(this.host, 0.6, () => this.count());
      }
    }
  }

  /** @description Stops watching and counting. */
  ngOnDestroy(): void {
    this.stopWatching();
    this.stopCount();
  }

  /**
   * @description Counts the number of the current value from 0 (the text around it stays) and
   *   ends on the exact text; nothing when the value has no number any more or the visitor
   *   switched to reduced motion meanwhile.
   */
  private count(): void {
    const text = this.value ?? '';
    const parts = NUMBER_IN_TEXT.exec(text);
    if (!parts || this.motion.isReduced()) return;
    const [, before, digits, after] = parts;
    this.motion.outside(() => {
      const controls = animate(0, Number(digits), {
        duration: COUNT_UP_DURATION,
        ease: easeOut,
        onUpdate: latest => { this.host.textContent = `${before}${Math.round(latest)}${after}`; },
      });
      this.stopCount = () => controls.stop();
      controls.finished.then(() => { this.host.textContent = this.value ?? ''; });
    });
  }
}
