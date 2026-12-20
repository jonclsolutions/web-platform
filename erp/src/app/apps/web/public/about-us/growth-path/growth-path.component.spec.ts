/**
 * @file growth-path.component.spec.ts
 * @path src/app/apps/web/public/about-us/growth-path/growth-path.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of GrowthPathComponent: the milestones under the chart (the last one
 *   "now"); the curve draws itself with the scroll and lights each milestone it reaches; without
 *   motion the curve is whole and every milestone lit.
 * @dependencies FakeWebMotion (motion test double)
 */
import { TestBed } from '@angular/core/testing';
import { GrowthPathComponent } from './growth-path.component';
import { WebMotionService } from '../../motion/web-motion.service';
import { FakeWebMotion } from '../../motion/motion.testing';

/** Texts of `about_us.milestones`. */
const TEXTS = {
  m1: { year: '2022', title: 'Founded', text: 'a' },
  m2: { year: '2023', title: 'First', text: 'b' },
  m3: { year: '2025', title: 'Web', text: 'c' },
  m4: { year: 'Today', title: 'Own', text: 'd' },
};

describe('GrowthPathComponent', () => {
  /**
   * @description Creates the component (1000 px wide) with the motion double.
   * @param motion Motion test double.
   * @returns The fixture, rendered and with its scene started.
   */
  function create(motion: FakeWebMotion) {
    TestBed.configureTestingModule({ imports: [GrowthPathComponent], providers: [{ provide: WebMotionService, useValue: motion }] });
    const fixture = TestBed.createComponent(GrowthPathComponent);
    (fixture.nativeElement as HTMLElement).style.width = '1000px';
    fixture.componentInstance.texts = TEXTS;
    fixture.detectChanges();
    return fixture;
  }

  /**
   * @description Labels in time order, the last one "now"; a point and a drop line per milestone.
   * @input TEXTS.
   * @output years 2022 … Today, 1 × .growth-item--now (Own), 4 points (last --now), 4 drop paths.
   */
  it('renders the milestones under the chart', () => {
    const el = create(new FakeWebMotion()).nativeElement as HTMLElement;
    expect(Array.from(el.querySelectorAll('.growth-year')).map(y => y.textContent)).toEqual(['2022', '2023', '2025', 'Today']);
    expect(el.querySelector('.growth-item--now h3')!.textContent).toBe('Own');
    expect(el.querySelectorAll('.growth-point').length).toBe(4);
    expect(el.querySelectorAll('.growth-point--now').length).toBe(1);
    expect(Array.from(el.querySelectorAll('.growth-drop')).every(d => /^M/.test(d.getAttribute('d') ?? ''))).toBeTrue();
  });

  /**
   * @description Scroll: at 0 nothing lit, dot hidden; at 0.5 the first two milestones are lit and
   *   the dot rides the curve; at 1 all are lit, the curve drawn whole and the dot gone.
   * @input motion allowed; scene at 0, 0.5, 1.
   * @output .growth--live; 0: 0 items on, dot 0; 0.5: 2 on, dot 1; 1: 4 on, dashoffset ≈ 0, dot 0.
   */
  it('draws the curve and lights the milestones it reaches', () => {
    const motion = new FakeWebMotion();
    const el = create(motion).nativeElement as HTMLElement;
    const dot = el.querySelector('.growth-dot') as SVGCircleElement;
    const line = el.querySelector('.growth-line') as SVGPathElement;
    expect(el.querySelector('.growth')!.classList).toContain('growth--live');
    motion.scrollTo(0);
    expect(el.querySelectorAll('.growth-item--on').length).toBe(0);
    expect(dot.style.opacity).toBe('0');
    motion.scrollTo(0.5);
    expect(el.querySelectorAll('.growth-item--on').length).toBe(2);
    expect(dot.style.opacity).toBe('1');
    motion.scrollTo(1);
    expect(el.querySelectorAll('.growth-item--on').length).toBe(4);
    expect(el.querySelectorAll('.growth-point--on').length).toBe(4);
    expect(parseFloat(line.style.strokeDashoffset)).toBeLessThan(1);
    expect(dot.style.opacity).toBe('0');
  });

  /**
   * @description Reduced motion: no live scene, every milestone lit.
   * @input motion.reduced = true.
   * @output no .growth--live, 4 items on.
   */
  it('shows everything without motion', () => {
    const motion = new FakeWebMotion();
    motion.reduced = true;
    const el = create(motion).nativeElement as HTMLElement;
    expect(el.querySelector('.growth')!.classList).not.toContain('growth--live');
    expect(el.querySelectorAll('.growth-item--on').length).toBe(4);
  });
});
