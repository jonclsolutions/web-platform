/**
 * @file system-map.component.spec.ts
 * @path src/app/apps/web/public/home/system-map/system-map.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of SystemMapComponent: the chip and the 8 feature cards from the texts
 *   (4 on each side) with a measured branch each; without motion drawn and lit at once; with
 *   motion hidden until it shows, then drawn, the branches staggered row by row.
 * @dependencies FakeWebMotion (motion test double)
 */
import { TestBed } from '@angular/core/testing';
import { SystemMapComponent } from './system-map.component';
import { WebMotionService } from '../../motion/web-motion.service';
import { FakeWebMotion } from '../../motion/motion.testing';

/** Texts of the section (home.sys_features). */
const TEXTS = {
  hub: 'Your system', hub_note: 'All included',
  auth: { label: 'Auth', desc: 'Roles' }, attack_protection: { label: 'Attacks', desc: 'XSS' },
  seo: { label: 'Logging', desc: 'Audit' }, middleware: { label: 'Admin', desc: 'Panel' },
  integrations: { label: 'API', desc: 'ERP' }, responsive: { label: 'Responsive', desc: 'Mobile' },
  documentation: { label: 'Docs', desc: 'Manual' }, support: { label: 'Support', desc: 'Care' },
};

describe('SystemMapComponent', () => {
  /**
   * @description Creates the component with the texts and the motion double.
   * @param motion Motion test double.
   * @returns The fixture, rendered.
   */
  function create(motion: FakeWebMotion) {
    TestBed.configureTestingModule({ imports: [SystemMapComponent], providers: [{ provide: WebMotionService, useValue: motion }] });
    const fixture = TestBed.createComponent(SystemMapComponent);
    fixture.componentRef.setInput('texts', TEXTS);
    fixture.detectChanges();
    return fixture;
  }

  /**
   * @description Chip, note and the cards in reading order (security / administration first),
   *   the right side marked; one branch with path data and one end dot per card.
   * @input TEXTS, reduced motion.
   * @output hub 'Your system' + 'All included'; 8 li (h3 + p); labels in FEATURES order; cards
   *   5–8 .map-card--right; 8 branches 'M…', 8 end dots with cx / cy.
   */
  it('renders the chip and the 8 cards with a branch each', () => {
    const motion = new FakeWebMotion();
    motion.reduced = true;
    const el = create(motion).nativeElement as HTMLElement;
    expect(el.querySelector('.map-hub-chip')!.textContent?.trim()).toBe('Your system');
    expect(el.querySelector('.map-hub-note')!.textContent?.trim()).toBe('All included');
    const cards = Array.from(el.querySelectorAll('ul.map-list > li.map-card'));
    expect(cards.map(c => c.querySelector('h3')!.textContent?.trim()))
      .toEqual(['Auth', 'Attacks', 'Logging', 'Admin', 'API', 'Responsive', 'Docs', 'Support']);
    expect(cards[0].querySelector('p')!.textContent?.trim()).toBe('Roles');
    expect(cards.map(c => c.classList.contains('map-card--right'))).toEqual([false, false, false, false, true, true, true, true]);
    const branches = Array.from(el.querySelectorAll('.map-branch'));
    expect(branches.length).toBe(8);
    expect(branches.every(b => /^M/.test(b.getAttribute('d') ?? ''))).toBeTrue();
    expect(Array.from(el.querySelectorAll('.map-end')).every(c => c.hasAttribute('cx') && c.hasAttribute('cy'))).toBeTrue();
  });

  /**
   * @description Without motion: drawn and lit at once; texts missing = empty, no error.
   * @input reduced motion; then texts null.
   * @output .map--on, no .map--live; labels ''.
   */
  it('is drawn at once without motion and survives missing texts', () => {
    const motion = new FakeWebMotion();
    motion.reduced = true;
    const fixture = create(motion);
    const map = (fixture.nativeElement as HTMLElement).querySelector('.map')!;
    expect(map.classList).toContain('map--on');
    expect(map.classList).not.toContain('map--live');
    fixture.componentRef.setInput('texts', null);
    fixture.detectChanges();
    expect(map.querySelector('h3')!.textContent?.trim()).toBe('');
  });

  /**
   * @description With motion: hidden (live) until it shows, then drawn two frames later; the
   *   branches are staggered row by row (--i), both sides of a row together.
   * @input motion allowed; revealAll; two animation frames.
   * @output .map--live without .map--on; then .map--on; --i of the cards: rows 0–3 on each side
   *   in the wide layout, 0–7 in one column.
   */
  it('draws when it shows, row by row', async () => {
    const motion = new FakeWebMotion();
    const el = create(motion).nativeElement as HTMLElement;
    const map = el.querySelector('.map')!;
    expect(map.classList).toContain('map--live');
    expect(map.classList).not.toContain('map--on');
    motion.revealAll();
    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(() => setTimeout(resolve))));
    expect(map.classList).toContain('map--on');
    const order = Array.from(el.querySelectorAll<HTMLElement>('.map-card')).map(c => c.style.getPropertyValue('--i'));
    const wide = window.innerWidth >= 1024;
    expect(order).toEqual(wide ? ['0', '1', '2', '3', '0', '1', '2', '3'] : ['0', '1', '2', '3', '4', '5', '6', '7']);
  });
});
