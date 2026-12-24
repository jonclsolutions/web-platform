/**
 * @file services-map.component.spec.ts
 * @path src/app/apps/web/public/services/services-map/services-map.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ServicesMapComponent: a chip per service with a branch, web
 *   application open at first, switching by a click (aria-expanded, the detail), the audit with its
 *   button instead of the list, the link to the scope table, drawn at once without motion and
 *   hidden until it shows with motion.
 * @dependencies FakeWebMotion (motion test double), provideRouter
 */
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { ServiceItem, ServicesMapComponent } from './services-map.component';
import { WebMotionService } from '../../motion/web-motion.service';
import { FakeWebMotion } from '../../motion/motion.testing';

/** The services (as the Services page builds them). */
const ITEMS: ServiceItem[] = [
  { key: 'web-presentation', icon: 'globe', name: 'Web', description: 'Site', includes: ['Code'], tags: [] },
  { key: 'web-app', icon: 'layout', name: 'Web app', description: 'Portal', includes: ['Code', 'Roles', 'SEO (by project)'], tags: [] },
  { key: 'desktop', icon: 'monitor', name: 'Desktop', description: 'Tool', includes: ['Code'], tags: ['Windows', 'macOS', 'Linux'] },
  { key: 'mobile', icon: 'phone', name: 'Mobile', description: 'App', includes: ['Code'], tags: ['iOS', 'Android'] },
  { key: 'audit', icon: 'search', name: 'Audit', description: 'We go through it', includes: [], tags: [], cta: { label: 'Ask', type: 'audit' } },
];

describe('ServicesMapComponent', () => {
  /**
   * @description Creates the component with the services and the motion double.
   * @param motion Motion test double.
   * @param scope Scope table element (optional).
   * @returns The fixture, rendered.
   */
  function create(motion: FakeWebMotion, scope: HTMLElement | null = null) {
    TestBed.configureTestingModule({
      imports: [ServicesMapComponent],
      providers: [provideRouter([]), { provide: WebMotionService, useValue: motion }],
    });
    const fixture = TestBed.createComponent(ServicesMapComponent);
    fixture.componentRef.setInput('hub', 'Our services');
    fixture.componentRef.setInput('items', ITEMS);
    fixture.componentRef.setInput('more', 'What it includes');
    fixture.componentRef.setInput('scope', scope);
    fixture.detectChanges();
    return fixture;
  }

  /** Reduced-motion double (drawn at once). */
  function still(): FakeWebMotion {
    const motion = new FakeWebMotion();
    motion.reduced = true;
    return motion;
  }

  /**
   * @description Hub, one button and one branch per service; the web application is open at first
   *   (aria-expanded, the lime chip, its detail with the includes and the link).
   * @input ITEMS, reduced motion.
   * @output hub 'Our services'; 5 buttons with aria-controls -> the panel; only 'Web app'
   *   expanded; panel h3 'Web app', 3 includes, a 'What it includes' button; 5 + 1 branches.
   */
  it('opens the web application at first', () => {
    const el = create(still()).nativeElement as HTMLElement;
    expect(el.querySelector('.smap-hub-chip')!.textContent?.trim()).toBe('Our services');
    const chips = Array.from(el.querySelectorAll<HTMLButtonElement>('button.smap-chip'));
    expect(chips.length).toBe(5);
    const panel = el.querySelector('.smap-panel')!;
    expect(chips.every(c => c.getAttribute('aria-controls') === panel.id)).toBeTrue();
    expect(chips.map(c => c.getAttribute('aria-expanded'))).toEqual(['false', 'true', 'false', 'false', 'false']);
    expect(chips[1].classList).toContain('smap-chip--on');
    expect(panel.getAttribute('aria-labelledby')).toBe(chips[1].id);
    expect(panel.querySelector('h3')!.textContent?.trim()).toBe('Web app');
    expect(panel.querySelectorAll('.smap-includes li').length).toBe(3);
    expect(panel.querySelector('.smap-more')).toBeNull(); // no scope table given
    expect(el.querySelectorAll('.smap-branch').length).toBe(6);
  });

  /**
   * @description A click switches the detail: tags for desktop; the audit shows its button
   *   (contact, topic audit) instead of the list.
   * @input click 'Desktop', then 'Audit'.
   * @output Desktop expanded, tags Windows / macOS / Linux; Audit: a.smap-cta 'Ask' with
   *   href /contact?type=audit, no .smap-includes.
   */
  it('switches the detail on a click', () => {
    const fixture = create(still());
    const el = fixture.nativeElement as HTMLElement;
    const chips = () => Array.from(el.querySelectorAll<HTMLButtonElement>('button.smap-chip'));
    chips()[2].click();
    fixture.detectChanges();
    expect(chips()[2].getAttribute('aria-expanded')).toBe('true');
    expect(chips()[1].getAttribute('aria-expanded')).toBe('false');
    expect(Array.from(el.querySelectorAll('.smap-tags li')).map(li => li.textContent?.trim())).toEqual(['Windows', 'macOS', 'Linux']);
    chips()[4].click();
    fixture.detectChanges();
    const cta = el.querySelector<HTMLAnchorElement>('a.smap-cta')!;
    expect(cta.textContent?.trim()).toBe('Ask');
    expect(cta.getAttribute('href')).toBe('/contact?type=audit');
    expect(el.querySelector('.smap-includes')).toBeNull();
  });

  /**
   * @description The audit with its own list shows the list and the button under it.
   * @input the audit with two includes, chosen at first.
   * @output 2 .smap-includes li followed by a.smap-cta.
   */
  it('shows the list of the audit above its button', () => {
    const fixture = create(still());
    fixture.componentRef.setInput('items', ITEMS.map(item => item.key === 'audit' ? { ...item, includes: ['Security', 'Report'] } : item));
    fixture.componentInstance.choose('audit');
    fixture.detectChanges();
    const list = (fixture.nativeElement as HTMLElement).querySelector('.smap-includes')!;
    expect(list.querySelectorAll('li').length).toBe(2);
    expect(list.nextElementSibling?.classList).toContain('smap-cta');
  });

  /**
   * @description The link scrolls to the scope table.
   * @input a scope element; click on .smap-more.
   * @output scrollIntoView called once.
   */
  it('scrolls to the scope table', () => {
    const scope = document.createElement('section');
    const spy = spyOn(scope, 'scrollIntoView');
    const el = create(still(), scope).nativeElement as HTMLElement;
    el.querySelector<HTMLButtonElement>('.smap-more')!.click();
    expect(spy).toHaveBeenCalledTimes(1);
  });

  /**
   * @description Without motion drawn at once; with motion hidden until it shows, then drawn.
   * @input reduced; then motion allowed + revealAll + two frames.
   * @output .smap--on without .smap--live; then .smap--live, later .smap--on.
   */
  it('draws once when it shows', async () => {
    const drawn = create(still()).nativeElement.querySelector('.smap') as HTMLElement;
    expect(drawn.classList).toContain('smap--on');
    expect(drawn.classList).not.toContain('smap--live');
    TestBed.resetTestingModule();
    const motion = new FakeWebMotion();
    const map = create(motion).nativeElement.querySelector('.smap') as HTMLElement;
    expect(map.classList).toContain('smap--live');
    expect(map.classList).not.toContain('smap--on');
    motion.revealAll();
    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(() => setTimeout(resolve))));
    expect(map.classList).toContain('smap--on');
  });
});
