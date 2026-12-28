/**
 * @file audience-bento.component.spec.ts
 * @path src/app/apps/web/public/about-us/audience-bento/audience-bento.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of AudienceBentoComponent: the four client groups as bento cards with
 *   their chips; the journey draws itself with the scroll, lights the cards and chips it reaches
 *   (one current chip in the bento, none in one column); without motion everything is lit.
 * @dependencies FakeWebMotion (motion test double)
 */
import { TestBed } from '@angular/core/testing';
import { AudienceBentoComponent } from './audience-bento.component';
import { WebMotionService } from '../../motion/web-motion.service';
import { FakeWebMotion } from '../../motion/motion.testing';

/** Texts of `about_us.approach` (a3 without chips, a2 with one missing in the middle). */
const TEXTS = {
  a1: { title: 'Solo', text: 'Text 1', chip_1: 'Idea', chip_2: 'Web' },
  a2: { title: 'Small', text: 'Text 2', chip_1: 'Routine', chip_3: 'Online' },
  a3: { title: 'Mid', text: 'Text 3', chip_1: 'Teams', chip_2: 'Data', chip_3: 'Tools' },
  a4: { title: 'Existing', text: 'Text 4', chip_1: 'Audit', chip_2: 'Better' },
};

describe('AudienceBentoComponent', () => {
  /**
   * @description Creates the component at the given width with the motion double.
   * @param motion Motion test double.
   * @param width Width of the host in px (≥ 1000 = bento, less = one column).
   * @returns The fixture, rendered and with its scene started.
   */
  function create(motion: FakeWebMotion, width = 1100) {
    TestBed.configureTestingModule({ imports: [AudienceBentoComponent], providers: [{ provide: WebMotionService, useValue: motion }] });
    const fixture = TestBed.createComponent(AudienceBentoComponent);
    (fixture.nativeElement as HTMLElement).style.width = `${width}px`;
    fixture.componentInstance.texts = TEXTS;
    fixture.detectChanges();
    return fixture;
  }

  /** @description Classes of the elements as a list of booleans. */
  const has = (els: NodeListOf<Element>, cls: string) => Array.from(els).map(el => el.classList.contains(cls));

  /**
   * @description Cards in the order of the journey: number, title, text, chips (a missing label
   *   is left out); the 2nd and 3rd card are wide.
   * @input TEXTS.
   * @output 4 cards 01–04, titles Solo … Existing, wide [false, true, true, false]; chips Idea, Web,
   *   Routine, Online, Teams, Data, Tools, Audit, Better.
   */
  it('renders the client groups with their chips', () => {
    const el = create(new FakeWebMotion()).nativeElement as HTMLElement;
    const cards = el.querySelectorAll('.bento-card');
    expect(Array.from(cards).map(c => c.querySelector('.bento-index')!.textContent)).toEqual(['01', '02', '03', '04']);
    expect(Array.from(cards).map(c => c.querySelector('h3')!.textContent)).toEqual(['Solo', 'Small', 'Mid', 'Existing']);
    expect(cards[2].querySelector('.bento-text')!.textContent).toBe('Text 3');
    expect(has(cards, 'bento-card--wide')).toEqual([false, true, true, false]);
    expect(Array.from(el.querySelectorAll('.bento-chip')).map(c => c.textContent?.trim()))
      .toEqual(['Idea', 'Web', 'Routine', 'Online', 'Teams', 'Data', 'Tools', 'Audit', 'Better']);
  });

  /**
   * @description Bento: at 0 nothing is lit and the dot is hidden; halfway it rides the line and
   *   some cards are lit; at 1 every card and chip is lit, the last chip is the current one, the
   *   dot is gone.
   * @input motion allowed, width 1100; scene at 0, 0.5, 1.
   * @output .bento--live; 0: no .bento-card--on, dot opacity 0; 0.5: dot 1, 1–3 cards on; 1: 4 cards
   *   on, 9 chips on, only "Better" --now, dot 0.
   */
  it('draws the journey and lights the cards in order', () => {
    const motion = new FakeWebMotion();
    const el = create(motion).nativeElement as HTMLElement;
    const dot = el.querySelector('.bento-dot') as SVGCircleElement;
    expect(el.querySelector('.bento')!.classList).toContain('bento--live');
    expect(el.querySelector('.bento-track')!.getAttribute('d')).toMatch(/^M/);
    motion.scrollTo(0);
    expect(el.querySelectorAll('.bento-card--on').length).toBe(0);
    expect(dot.style.opacity).toBe('0');
    motion.scrollTo(0.5);
    expect(dot.style.opacity).toBe('1');
    const half = el.querySelectorAll('.bento-card--on').length;
    expect(half).toBeGreaterThan(0);
    expect(half).toBeLessThan(4);
    motion.scrollTo(1);
    expect(el.querySelectorAll('.bento-card--on').length).toBe(4);
    expect(el.querySelectorAll('.bento-chip--on').length).toBe(9);
    expect(Array.from(el.querySelectorAll('.bento-chip--now')).map(c => c.textContent?.trim())).toEqual(['Better']);
    expect(dot.style.opacity).toBe('0');
  });

  /**
   * @description One column (narrow): the cards and chips light up, but no chip is "current".
   * @input motion allowed, width 600; scene at 1.
   * @output 4 cards on, 9 chips on, no .bento-chip--now.
   */
  it('lights the chips without a current one in one column', () => {
    const motion = new FakeWebMotion();
    const el = create(motion, 600).nativeElement as HTMLElement;
    motion.scrollTo(1);
    expect(el.querySelectorAll('.bento-card--on').length).toBe(4);
    expect(el.querySelectorAll('.bento-chip--on').length).toBe(9);
    expect(el.querySelectorAll('.bento-chip--now').length).toBe(0);
  });

  /**
   * @description Reduced motion: no live scene, every card lit and the line drawn whole.
   * @input motion.reduced = true.
   * @output no .bento--live, 4 cards on, mask stroke offset 0.
   */
  it('shows everything without motion', () => {
    const motion = new FakeWebMotion();
    motion.reduced = true;
    const el = create(motion).nativeElement as HTMLElement;
    expect(el.querySelector('.bento')!.classList).not.toContain('bento--live');
    expect(el.querySelectorAll('.bento-card--on').length).toBe(4);
    expect(parseFloat((el.querySelector('.bento-reveal') as SVGPathElement).style.strokeDashoffset)).toBeCloseTo(0, 0);
  });

  /**
   * @description Without chip texts (not loaded / missing) the line runs beside the cards and the
   *   cards still light up - they never stay dimmed.
   * @input texts without chip_N, width 1100; scene at 1.
   * @output no .bento-chip, a drawn line, 4 cards on.
   */
  it('lights the cards also without chips', () => {
    const motion = new FakeWebMotion();
    TestBed.configureTestingModule({ imports: [AudienceBentoComponent], providers: [{ provide: WebMotionService, useValue: motion }] });
    const fixture = TestBed.createComponent(AudienceBentoComponent);
    (fixture.nativeElement as HTMLElement).style.width = '1100px';
    fixture.componentInstance.texts = { a1: { title: 'A' }, a2: { title: 'B' }, a3: { title: 'C' }, a4: { title: 'D' } };
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    motion.scrollTo(1);
    expect(el.querySelectorAll('.bento-chip').length).toBe(0);
    expect(el.querySelector('.bento-track')!.getAttribute('d')).toMatch(/^M/);
    expect(el.querySelectorAll('.bento-card--on').length).toBe(4);
  });

  /**
   * @description Regression: the line must not run over the chips of a waiting (dimmed) card - the card
   *   makes no stacking context of its own and its chips have a solid background.
   * @input Width 1100, the scene at 0 (cards waiting).
   * @output Opacity of the card 1, of its text 0.5; background of the chip without transparency; the
   *   chip above the line.
   */
  it('keeps the chips of a waiting card above the line', async () => {
    const el = create(new FakeWebMotion()).nativeElement as HTMLElement;
    const card = el.querySelector('.bento--live .bento-card:not(.bento-card--on)') as HTMLElement;
    await Promise.all(card.getAnimations({ subtree: true }).map(animation => { animation.finish(); return animation.finished; }));
    const chip = getComputedStyle(card.querySelector('.bento-chip')!);
    expect([getComputedStyle(card).opacity, getComputedStyle(card).zIndex]).toEqual(['1', 'auto']);
    expect(getComputedStyle(card.querySelector('.bento-text')!).opacity).toBe('0.5');
    expect(chip.backgroundColor).not.toMatch(/rgba|\/|transparent/);
    expect(+chip.zIndex).toBeGreaterThan(+getComputedStyle(el.querySelector('.bento-line')!).zIndex);
  });
});
