/**
 * @file scroll-steps.component.spec.ts
 * @path src/app/apps/web/public/services/scroll-steps/scroll-steps.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ScrollStepsComponent: the steps render on alternating sides with their
 *   media slot; the scroll scene draws the line to its tip and shows each step once reached (and
 *   keeps it shown); without motion every step is visible and the line drawn whole.
 * @dependencies FakeWebMotion (motion test double), PublicMediaService (via MediaSlotDirective)
 */
import { TestBed } from '@angular/core/testing';
import { ScrollStep, ScrollStepsComponent } from './scroll-steps.component';
import { WebMotionService } from '../../motion/web-motion.service';
import { FakeWebMotion } from '../../motion/motion.testing';
import { createPublicPageContext } from '../../../../../../testing/public-test-helpers';

/** Five steps with a title and a text each. */
const STEPS: ScrollStep[] = [1, 2, 3, 4, 5].map(n => ({
  key: `s${n}`,
  number: `0${n}`,
  slot: `services.cooperation_${n}`,
  image: `assets/images/services/cooperation/step-${n}.svg`,
  title: `Step ${n}`,
  text: `Text ${n}`,
}));

describe('ScrollStepsComponent', () => {
  /**
   * @description Creates the component with the steps above and the given motion double.
   * @param motion Motion test double (reduced or not).
   * @returns The fixture, rendered and with its scene started.
   */
  function create(motion: FakeWebMotion) {
    const ctx = createPublicPageContext({ translations: {} });
    TestBed.configureTestingModule({ imports: [ScrollStepsComponent], providers: [...ctx.providers, { provide: WebMotionService, useValue: motion }] });
    const fixture = TestBed.createComponent(ScrollStepsComponent);
    fixture.componentInstance.steps = STEPS;
    fixture.detectChanges();
    return fixture;
  }

  /**
   * @description Each step: number, title, text, its illustration as a media slot; every second on
   *   the right side.
   * @input 5 steps.
   * @output 5 li.step; 2nd and 4th .step--right; '03' / 'Step 3' / 'Text 3'; img src of step 1 =
   *   its default, marked as web:services.cooperation_1.
   */
  it('renders the steps on alternating sides', () => {
    const fixture = create(new FakeWebMotion());
    const el = fixture.nativeElement as HTMLElement;
    const items = el.querySelectorAll('li.step');
    expect(items.length).toBe(5);
    expect(Array.from(items).map(i => i.classList.contains('step--right'))).toEqual([false, true, false, true, false]);
    expect(items[2].textContent).toContain('03');
    expect(items[2].querySelector('h3')!.textContent).toBe('Step 3');
    expect(items[2].querySelector('p')!.textContent).toBe('Text 3');
    const img = items[0].querySelector('img') as HTMLImageElement;
    expect(img.getAttribute('src')).toBe('assets/images/services/cooperation/step-1.svg');
  });

  /**
   * @description Scroll scene: the path is live (steps hidden until reached); at progress 0 nothing
   *   is shown and the line not drawn, at 1 every step is shown and the line drawn whole; a step
   *   stays shown when scrolling back (one-shot).
   * @input motion allowed; scene rendered at 0, 1, then 0 again.
   * @output .steps-path--live; 0 × .step--on and dashoffset = length at 0; 5 × .step--on and
   *   dashoffset ≈ 0 at 1; still 5 after going back to 0.
   */
  it('draws the line and shows the steps while scrolling', () => {
    const motion = new FakeWebMotion();
    const fixture = create(motion);
    const el = fixture.nativeElement as HTMLElement;
    const line = el.querySelector('.steps-line-draw') as SVGPathElement;
    expect(el.querySelector('.steps-path')!.classList).toContain('steps-path--live');
    motion.scrollTo(0);
    expect(el.querySelectorAll('.step--on').length).toBe(0);
    const length = parseFloat(line.style.strokeDasharray);
    expect(length).toBeGreaterThan(0);
    expect(parseFloat(line.style.strokeDashoffset)).toBeCloseTo(length, 0);
    motion.scrollTo(1);
    expect(el.querySelectorAll('.step--on').length).toBe(5);
    expect(parseFloat(line.style.strokeDashoffset)).toBeLessThan(length * 0.05);
    motion.scrollTo(0);
    expect(el.querySelectorAll('.step--on').length).toBe(5);
  });

  /**
   * @description Reduced motion: no live scene – every step visible, the line drawn whole.
   * @input reduced motion.
   * @output no .steps-path--live; 5 steps; dashoffset 0 (or no line in a layout-less test).
   */
  it('shows all steps without motion', () => {
    const reduced = new FakeWebMotion();
    reduced.reduced = true;
    const fixture = create(reduced);
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('.steps-path')!.classList).not.toContain('steps-path--live');
    expect(el.querySelectorAll('li.step').length).toBe(5);
    const offset = (el.querySelector('.steps-line-draw') as SVGPathElement).style.strokeDashoffset;
    expect(offset === '' || parseFloat(offset) < 0.5).toBeTrue();
  });

  /**
   * @description Heading as a station on the line (chapter number, title, lead) and the station
   *   at the end that leads on; without them neither is rendered.
   * @input chapter '01', heading 'Together', lead 'From the first contact', next 'Go on'; then a
   *   path without them.
   * @output .steps-chip-num '01', h2 'Together', lead text, .steps-station 'Go on' and
   *   .steps-path--leads-on; the plain path has no .steps-head / .steps-station.
   */
  it('renders the heading station and the station that leads on', () => {
    const ctx = createPublicPageContext({ translations: {} });
    TestBed.configureTestingModule({ imports: [ScrollStepsComponent], providers: [...ctx.providers, { provide: WebMotionService, useValue: new FakeWebMotion() }] });
    const fixture = TestBed.createComponent(ScrollStepsComponent);
    Object.assign(fixture.componentInstance, { steps: STEPS, chapter: '01', heading: 'Together', lead: 'From the first contact', next: 'Go on' });
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    expect(el.querySelector('.steps-chip-num')!.textContent).toBe('01');
    expect(el.querySelector('.steps-head h2')!.textContent).toBe('Together');
    expect(el.querySelector('.steps-head-lead')!.textContent).toBe('From the first contact');
    expect(el.querySelector('.steps-station')!.textContent).toContain('Go on');
    expect(el.querySelector('.steps-path')!.classList).toContain('steps-path--leads-on');

    const plain = TestBed.createComponent(ScrollStepsComponent);
    plain.componentInstance.steps = STEPS;
    plain.detectChanges();
    expect((plain.nativeElement as HTMLElement).querySelector('.steps-head, .steps-station')).toBeNull();
  });

  /**
   * @description Order on the line: the heading shows from the start, the station only when the
   *   tip reaches it; the dot is shown only while the path is being drawn (not before, not at
   *   the end - the next path's dot takes over).
   * @input heading 'Together' and next 'Go on'; scene rendered at 0, 0.5, then 1.
   * @output 0: .steps-head--on, no .steps-station--on, dot opacity 0; 0.5: dot opacity 1;
   *   1: .steps-station--on, dot opacity 0.
   */
  it('reveals the heading and the station in order and shows the dot only while drawing', () => {
    const motion = new FakeWebMotion();
    const ctx = createPublicPageContext({ translations: {} });
    TestBed.configureTestingModule({ imports: [ScrollStepsComponent], providers: [...ctx.providers, { provide: WebMotionService, useValue: motion }] });
    const fixture = TestBed.createComponent(ScrollStepsComponent);
    Object.assign(fixture.componentInstance, { steps: STEPS, chapter: '01', heading: 'Together', next: 'Go on' });
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const dot = el.querySelector('.steps-line-dot') as SVGCircleElement;
    motion.scrollTo(0);
    expect(el.querySelector('.steps-head')!.classList).toContain('steps-head--on');
    expect(el.querySelector('.steps-station')!.classList).not.toContain('steps-station--on');
    expect(dot.style.opacity).toBe('0');
    motion.scrollTo(0.5);
    expect(dot.style.opacity).toBe('1');
    motion.scrollTo(1);
    expect(el.querySelector('.steps-station')!.classList).toContain('steps-station--on');
    expect(dot.style.opacity).toBe('0');
  });
});
