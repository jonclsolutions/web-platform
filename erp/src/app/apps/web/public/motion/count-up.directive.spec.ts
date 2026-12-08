/**
 * @file count-up.directive.spec.ts
 * @path src/app/apps/web/public/motion/count-up.directive.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of CountUpDirective: the final text is there first, the number counts
 *   up once when visible and ends on the exact text (the rest of the text kept), a text without a
 *   number and reduced motion never count, a new value is shown at once.
 * @dependencies FakeWebMotion (motion.testing.ts)
 */

import { Component } from '@angular/core';
import { TestBed } from '@angular/core/testing';

import { CountUpDirective } from './count-up.directive';
import { WebMotionService } from './web-motion.service';
import { FakeWebMotion } from './motion.testing';

@Component({
  standalone: true,
  imports: [CountUpDirective],
  template: `<span class="num" [appCountUp]="value"></span>`,
})
class HostComponent {
  value: string | null = '10+';
}

/** @description Waits until a condition holds (the animation runs on real frames). */
async function settled(check: () => boolean): Promise<void> {
  for (let i = 0; i < 80 && !check(); i++) {
    await new Promise(resolve => setTimeout(resolve, 50));
  }
}

describe('CountUpDirective', () => {
  let motion: FakeWebMotion;

  /** @description Creates the host with a value and the fake motion service. */
  function create(value: string | null = '10+') {
    TestBed.configureTestingModule({ imports: [HostComponent], providers: [{ provide: WebMotionService, useValue: motion }] });
    const fixture = TestBed.createComponent(HostComponent);
    fixture.componentInstance.value = value;
    fixture.detectChanges();
    const el = fixture.nativeElement.querySelector('.num') as HTMLElement;
    return { fixture, el };
  }

  beforeEach(() => { motion = new FakeWebMotion(); });

  /**
   * @description Before it is visible the element holds the final text; when visible the number
   *   runs from a smaller value with the rest of the text kept and ends exactly on the text.
   * @input value "10+"; reveal.
   * @output "10+" before; a value "<n>+" with n < 10 while running; "10+" at the end; one watcher.
   */
  it('counts the number up once and ends on the exact text', async () => {
    const { el } = create('10+');
    expect(el.textContent).toBe('10+');
    expect(motion.visible.length).toBe(1);

    motion.revealAll();
    await settled(() => el.textContent !== '10+');
    expect(el.textContent).toMatch(/^\d+\+$/);
    expect(Number(el.textContent!.replace('+', ''))).toBeLessThan(10);
    await settled(() => el.textContent === '10+');
    expect(el.textContent).toBe('10+');
  });

  /**
   * @description Nothing counts: a text without a number, reduced motion, a browser that cannot
   *   reveal; an empty value is an empty element.
   * @input "∞"; "4" with reduced; "4" without reveal; null.
   * @output the text as it is and no watcher in each case; '' for null.
   */
  it('leaves a text without a number and reduced motion alone', () => {
    expect(create('∞').el.textContent).toBe('∞');
    expect(motion.visible.length).toBe(0);

    TestBed.resetTestingModule();
    motion = new FakeWebMotion();
    motion.reduced = true;
    expect(create('4').el.textContent).toBe('4');
    expect(motion.visible.length).toBe(0);

    TestBed.resetTestingModule();
    motion = new FakeWebMotion();
    motion.revealable = false;
    expect(create('4').el.textContent).toBe('4');
    expect(motion.visible.length).toBe(0);

    TestBed.resetTestingModule();
    motion = new FakeWebMotion();
    expect(create(null).el.textContent).toBe('');
  });

  /**
   * @description A new value (another language) is shown at once and the counting is planned only
   *   once; a value that lost its number by the time it is visible does not count.
   * @input "3 roky", then "3 years", then reveal; a second host "4" changed to "–" before reveal.
   * @output "3 years" at once; one watcher; it ends on "3 years"; the second stays "–".
   */
  it('shows a new value at once and plans the counting once', async () => {
    const { fixture, el } = create('3 roky');
    fixture.componentInstance.value = '3 years';
    fixture.detectChanges();
    expect(el.textContent).toBe('3 years');
    expect(motion.visible.length).toBe(1);
    motion.revealAll();
    await settled(() => el.textContent === '3 years' && motion.visible.length === 0);
    await new Promise(resolve => setTimeout(resolve, 1700));
    expect(el.textContent).toBe('3 years');

    TestBed.resetTestingModule();
    motion = new FakeWebMotion();
    const second = create('4');
    second.fixture.componentInstance.value = '–';
    second.fixture.detectChanges();
    motion.revealAll();
    expect(second.el.textContent).toBe('–');
  });
});
