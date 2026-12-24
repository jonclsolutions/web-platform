/**
 * @file contact-network.component.spec.ts
 * @path src/app/apps/web/public/contact/contact-network/contact-network.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ContactNetworkComponent: the company chip and the chips of the ways
 *   to reach us (links, form button) with a branch each; the branch of the form ends at the card
 *   heading; without motion the network is drawn at once; with motion it draws when it shows; the
 *   form chip is a plain label.
 * @dependencies FakeWebMotion (motion test double)
 */
import { TestBed } from '@angular/core/testing';
import { ContactNetworkComponent, NetworkItem } from './contact-network.component';
import { WebMotionService } from '../../motion/web-motion.service';
import { FakeWebMotion } from '../../motion/motion.testing';

/** The ways to reach us of a full contact. */
const ITEMS: NetworkItem[] = [
  { key: 'email', icon: 'mail', label: 'hi@acme.cz', href: 'mailto:hi@acme.cz' },
  { key: 'phone', icon: 'phone', label: '+420 1', href: 'tel:+4201' },
  { key: 'form', icon: 'chat', label: 'Write' },
];

describe('ContactNetworkComponent', () => {
  /** A form card with a radio and an e-mail field (the branch target). */
  let card: HTMLElement;

  beforeEach(() => {
    card = document.createElement('div');
    card.innerHTML = '<h2 class="card-title" style="margin-left:40px">Write us</h2><input type="radio"><input id="mail" type="email"><textarea></textarea>';
    card.style.cssText = 'position:fixed;left:900px;top:0;width:300px;height:400px';
    document.body.appendChild(card);
  });

  afterEach(() => card.remove());

  /**
   * @description Creates the component with the items, the card and the motion double.
   * @param motion Motion test double.
   * @returns The fixture, rendered.
   */
  function create(motion: FakeWebMotion) {
    TestBed.configureTestingModule({ imports: [ContactNetworkComponent], providers: [{ provide: WebMotionService, useValue: motion }] });
    const fixture = TestBed.createComponent(ContactNetworkComponent);
    Object.assign(fixture.componentInstance, { hub: 'ACME', items: ITEMS, target: card });
    fixture.detectChanges();
    return fixture;
  }

  /**
   * @description Hub, the chips in order (links with their href, the form chip a plain label),
   *   one measured branch per chip.
   * @input ITEMS, reduced motion.
   * @output hub 'ACME'; a[mailto], a[tel], span 'Write' (no button); 3 branches with path data.
   */
  it('renders the hub, the chips and a branch each', () => {
    const motion = new FakeWebMotion();
    motion.reduced = true;
    const el = create(motion).nativeElement as HTMLElement;
    expect(el.querySelector('.net-hub')!.textContent?.trim()).toBe('ACME');
    const chips = el.querySelectorAll('.net-chip');
    expect(Array.from(chips).map(c => c.tagName)).toEqual(['A', 'A', 'SPAN']);
    expect(el.querySelector('.net button')).toBeNull();
    expect(chips[0].getAttribute('href')).toBe('mailto:hi@acme.cz');
    expect(chips[1].getAttribute('href')).toBe('tel:+4201');
    const branches = el.querySelectorAll('.net-branch:not(.net-branch--form)');
    expect(branches.length).toBe(3);
    expect(Array.from(branches).every(b => /^M/.test(b.getAttribute('d') ?? ''))).toBeTrue();
  });

  /**
   * @description Without motion: drawn at once (no live state); the branch of the form (wide
   *   window) ends just before the card heading and the dot rides the same path.
   * @input reduced motion, card with a heading.
   * @output .net--on, no .net--live; form branch with corners (Q) ending 10 px before the heading;
   *   the dot's offset-path = that branch.
   */
  it('is drawn at once without motion and leads to the card heading', () => {
    const motion = new FakeWebMotion();
    motion.reduced = true;
    const fixture = create(motion);
    const el = fixture.nativeElement as HTMLElement;
    const net = el.querySelector('.net')!;
    expect(net.classList).toContain('net--on');
    expect(net.classList).not.toContain('net--live');
    if (window.innerWidth >= 769) {
      const d = el.querySelector('.net-branch--form')!.getAttribute('d') ?? '';
      expect(d).toContain('Q');
      const end = d.trim().split(' L').pop()!.split(' ').map(Number);
      const wrapLeft = net.getBoundingClientRect().left;
      const titleLeft = card.querySelector('.card-title')!.getBoundingClientRect().left;
      expect(end[0]).toBeCloseTo(titleLeft - wrapLeft - 10, 0);
      // browsers rewrite the path (spaces, trailing zeros) - the expected one goes through the same
      const probe = document.createElement('div');
      probe.style.setProperty('offset-path', `path("${d.trim()}")`);
      const expected = probe.style.getPropertyValue('offset-path');
      expect(expected).toContain('path(');
      expect((el.querySelector('.net-dot') as HTMLElement).style.getPropertyValue('offset-path')).toBe(expected);
    }
  });

  /**
   * @description With motion: hidden (live) until it shows, then drawn two frames later.
   * @input motion allowed; revealAll; two animation frames.
   * @output .net--live without .net--on; then .net--on.
   */
  it('draws when it shows', async () => {
    const motion = new FakeWebMotion();
    const net = (create(motion).nativeElement as HTMLElement).querySelector('.net')!;
    expect(net.classList).toContain('net--live');
    expect(net.classList).not.toContain('net--on');
    motion.revealAll();
    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(() => setTimeout(resolve))));
    expect(net.classList).toContain('net--on');
  });
});
