/**
 * @file services-branches.component.spec.ts
 * @path src/app/apps/web/public/services/services-branches/services-branches.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ServicesBranchesComponent: the heading and a card per service, the branches of
 *   the wide and the narrow layout, the lazy models and the start of the motion.
 * @dependencies FakeWebMotion (motion test double), provideRouter
 */
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { FakeWebMotion } from '../../motion/motion.testing';
import { WebMotionService } from '../../motion/web-motion.service';
import { ServiceOffer } from '../services-shelf/services-shelf.component';
import { ServicesBranchesComponent } from './services-branches.component';

/** The services (as the Services page builds them). */
const ITEMS: ServiceOffer[] = [
  { key: 'desktop', model: 'desktop', name: 'Desktop', title: 'Desktop', text: 'Tool', includes: ['Files', 'Offline'],
    facts: [{ label: 'Time', value: '1 month', note: 'by the scope' }], cta: { label: 'Ask' } },
  { key: 'mobile', model: 'mobile', name: 'Mobile', title: 'Mobile', text: 'App', includes: [], facts: [] },
  { key: 'audit', model: 'audit', name: 'Audit', title: 'Audit', text: 'Check', includes: ['Report'], facts: [], cta: { label: 'Ask', type: 'audit' } },
];

describe('ServicesBranchesComponent', () => {
  let host: HTMLElement | null = null;
  afterEach(() => { host?.remove(); });

  /**
   * @description Creates the block with the services in the page (the layout is measured).
   * @param motion Motion test double.
   * @param columns Columns of the cards (the test window has its own width).
   */
  function create(motion: FakeWebMotion, columns = 3): { fixture: ComponentFixture<ServicesBranchesComponent>; el: HTMLElement; loader: jasmine.Spy; watch: jasmine.Spy } {
    TestBed.configureTestingModule({
      imports: [ServicesBranchesComponent],
      providers: [provideRouter([]), { provide: WebMotionService, useValue: motion }],
    });
    TestBed.overrideComponent(ServicesBranchesComponent, { add: { styles: [`.branches-cards { grid-template-columns: repeat(${columns}, minmax(0, 1fr)) !important; }`] } });
    const watch = spyOn(motion, 'whenVisible').and.callThrough();
    const fixture = TestBed.createComponent(ServicesBranchesComponent);
    const loader = jasmine.createSpy('zdogLoader', fixture.componentInstance.zdogLoader).and.callThrough();
    fixture.componentInstance.zdogLoader = loader;
    fixture.componentRef.setInput('title', 'Further development');
    fixture.componentRef.setInput('items', ITEMS);
    host = fixture.nativeElement as HTMLElement;
    document.body.appendChild(host);
    host.style.width = '900px';
    fixture.detectChanges();
    return { fixture, el: host, loader, watch };
  }

  /** Reduced-motion double. */
  function still(): FakeWebMotion {
    const motion = new FakeWebMotion();
    motion.reduced = true;
    return motion;
  }

  /** Whether a canvas has a painted pixel. */
  function painted(canvas: HTMLCanvasElement): boolean {
    return canvas.getContext('2d')!.getImageData(0, 0, canvas.width, canvas.height).data.some((value, i) => i % 4 === 3 && value > 0);
  }

  /**
   * @description The heading and one card per service with its rows, facts and button.
   * @input ITEMS (the mobile application without rows, facts and a button).
   * @output the heading; 3 cards with a decorative model; links /contact and
   *   /contact?type=audit; the second card has no list and no foot.
   */
  it('renders the heading and the cards', () => {
    const { el } = create(still());
    expect(el.querySelector('h3.branches-title')!.textContent).toBe('Further development');
    const cards = Array.from(el.querySelectorAll('.branches-card'));
    expect(cards.map(card => card.querySelector('h4')!.textContent)).toEqual(['Desktop', 'Mobile', 'Audit']);
    expect(cards.every(card => card.querySelector('[aria-hidden="true"] canvas'))).toBeTrue();
    expect(cards[0].querySelectorAll('.branches-includes li').length).toBe(2);
    expect(cards[0].querySelector('.branches-facts small')!.textContent).toBe('by the scope');
    expect(cards[0].querySelector('a')!.getAttribute('href')).toBe('/contact');
    expect(cards[1].querySelector('.branches-includes, .branches-foot')).toBeNull();
    expect(cards[2].querySelector('a')!.getAttribute('href')).toBe('/contact?type=audit');
  });

  /**
   * @description Cards in one row: the outer branches run from the sides of the heading, the middle one from
   *   under it, all into the top of their cards.
   * @input 3 columns.
   * @output 3 different paths, the ends in the middle of the cards on their upper edge.
   */
  it('leads the branches to the cards in a row', () => {
    const { el } = create(still());
    const paths = Array.from(el.querySelectorAll('.branches-line')).map(path => path.getAttribute('d'));
    expect(new Set(paths).size).toBe(3);
    const title = el.querySelector<HTMLElement>('.branches-title')!;
    const starts = paths.map(path => Number(/^M([\d.]+)/.exec(path!)![1]));
    expect(starts[0]).toBeLessThan(title.offsetLeft);
    expect(starts[2]).toBeGreaterThan(title.offsetLeft + title.offsetWidth);
    expect(paths[1]).not.toContain('H');
    const wrap = el.querySelector('.branches')!.getBoundingClientRect();
    const ends = Array.from(el.querySelectorAll('.branches-end'));
    el.querySelectorAll('.branches-card').forEach((card, i) => {
      const box = card.getBoundingClientRect();
      expect(Number(ends[i].getAttribute('cx'))).toBeCloseTo((box.left + box.right) / 2 - wrap.left, -0.5);
      expect(Math.abs(Number(ends[i].getAttribute('cy')) - (box.top - wrap.top))).toBeLessThan(1.5);
    });
  });

  /**
   * @description Cards under each other: one trunk on the left, a branch goes on where the one before turned.
   * @input 1 column.
   * @output the ends on the left edge of the cards; the second path starts lower than the first one.
   */
  it('draws a tree when the cards are under each other', () => {
    const { el } = create(still(), 1);
    const wrap = el.querySelector('.branches')!.getBoundingClientRect();
    const start = (path: Element) => Number(/^M[\d.]+ ([\d.]+)/.exec(path.getAttribute('d')!)![1]);
    const paths = Array.from(el.querySelectorAll('.branches-line'));
    expect(start(paths[1])).toBeGreaterThan(start(paths[0]));
    const card = el.querySelector('.branches-card')!.getBoundingClientRect();
    expect(Math.abs(Number(el.querySelector('.branches-end')!.getAttribute('cx')) - (card.left - wrap.left))).toBeLessThan(1.5);
  });

  /**
   * @description The library is loaded when the block shows; with reduced motion the models are drawn
   *   in their final pose.
   * @input reduced motion, revealAll().
   * @output every watched element is another one (the shared observer keeps one callback per
   *   element); loader 0 -> 1 calls; no .branches--live; three painted canvases.
   */
  it('loads the models when it shows', async () => {
    const motion = still();
    const { el, loader, watch } = create(motion);
    const watched = watch.calls.allArgs().map(args => args[0]);
    expect(new Set(watched).size).toBe(watched.length);
    expect(loader).not.toHaveBeenCalled();
    motion.revealAll();
    await loader.calls.mostRecent().returnValue;
    await new Promise(resolve => setTimeout(resolve));
    expect(loader).toHaveBeenCalledTimes(1);
    expect(el.querySelector('.branches')!.classList).not.toContain('branches--live');
    expect(Array.from(el.querySelectorAll('canvas')).every(painted)).toBeTrue();
  });

  /**
   * @description With motion the heading, the branches and the cards wait and show all at once, as soon as the
   *   heading or the cards get into the window.
   * @input motion allowed; only the callback of the heading, then the one of the cards.
   * @output .branches--live without .branches--on (the cards hidden), then with it and every card rises.
   */
  it('draws the branches when it shows', () => {
    const motion = new FakeWebMotion();
    const { el, watch } = create(motion);
    const wrap = el.querySelector('.branches')!;
    const cards = Array.from(el.querySelectorAll<HTMLElement>('.branches-title, .branches-card'));
    const reveal = (selector: string) => watch.calls.allArgs().find(args => args[0].matches(selector))![2]();
    expect(cards.every(card => getComputedStyle(card).opacity === '0')).toBeTrue();
    expect(wrap.classList).toContain('branches--live');
    expect(wrap.classList).not.toContain('branches--on');
    reveal('.branches-title');
    expect(wrap.classList).toContain('branches--on');
    expect(cards.every(card => card.style.opacity !== '')).toBeTrue();
    expect(() => reveal('.branches-cards')).not.toThrow();
  });
});
