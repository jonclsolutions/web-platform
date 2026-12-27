/**
 * @file services-shelf.component.spec.ts
 * @path src/app/apps/web/public/services/services-shelf/services-shelf.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ServicesShelfComponent: a button with a model per service, the detail
 *   of the chosen one with its button to the contact, the lazy library (loaded once it shows, its failure keeps the texts) and the start of the motion.
 * @dependencies FakeWebMotion (motion test double), provideRouter
 */
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { FakeWebMotion } from '../../motion/motion.testing';
import { WebMotionService } from '../../motion/web-motion.service';
import { ZdogModule } from '../models/service-models';
import { ServiceOffer, ServicesShelfComponent } from './services-shelf.component';

/** The services (as the Services page builds them). */
const ITEMS: ServiceOffer[] = [
  { key: 'web-presentation', model: 'web', name: 'Web', title: 'A site', text: 'Texts', includes: ['Pages', 'Form'],
    facts: [{ label: 'Price', value: 'from 1', note: 'without VAT' }, { label: 'Time', value: '1 week' }], cta: { label: 'Ask' } },
  { key: 'monitoring', model: 'server', name: 'Monitoring', title: 'We watch', text: 'Reports', includes: ['Disk'], facts: [],
    cta: { label: 'Arrange', type: 'support' } },
];

describe('ServicesShelfComponent', () => {
  /** Elements the component shares with the test. */
  interface Setup { fixture: ComponentFixture<ServicesShelfComponent>; el: HTMLElement; loader: jasmine.Spy }

  /**
   * @description Creates the shelf with the services, the motion double and a watched loader.
   * @param motion Motion test double.
   * @param load Result of the library loader (default: the real library).
   */
  function create(motion: FakeWebMotion, load?: () => Promise<ZdogModule>): Setup {
    TestBed.configureTestingModule({
      imports: [ServicesShelfComponent],
      providers: [provideRouter([]), { provide: WebMotionService, useValue: motion }],
    });
    const fixture = TestBed.createComponent(ServicesShelfComponent);
    const loader = jasmine.createSpy('zdogLoader', load ?? fixture.componentInstance.zdogLoader).and.callThrough();
    fixture.componentInstance.zdogLoader = loader;
    fixture.componentRef.setInput('items', ITEMS);
    fixture.detectChanges();
    return { fixture, el: fixture.nativeElement as HTMLElement, loader };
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
   * @description A button with a decorative model per service; the first service is open with its facts, list and button.
   * @input ITEMS, reduced motion.
   * @output 2 models (canvas in aria-hidden); aria-expanded true / false,
   *   aria-controls = ids of the panels; one visible panel: h3, 2 facts (one note), 2 rows, /contact.
   */
  it('opens the first service', () => {
    const { el } = create(still());
    const models = Array.from(el.querySelectorAll<HTMLButtonElement>('.shelf-item'));
    expect(models.map(item => item.textContent?.trim())).toEqual(['Web', 'Monitoring']);
    expect(models.every(item => item.querySelector('[aria-hidden="true"] canvas'))).toBeTrue();
    expect(models.map(item => item.getAttribute('aria-expanded'))).toEqual(['true', 'false']);
    const panels = Array.from(el.querySelectorAll('.shelf-panel'));
    expect(panels[0].id).toBe(models[0].getAttribute('aria-controls')!);
    expect(el.querySelectorAll('.shelf-panel--on').length).toBe(1);
    expect(panels[0].classList).toContain('shelf-panel--on');
    expect(panels[0].querySelector('h3')!.textContent).toBe('A site');
    expect(panels[0].querySelectorAll('.shelf-facts dt').length).toBe(2);
    expect(panels[0].querySelectorAll('.shelf-facts small').length).toBe(1);
    expect(panels[0].querySelectorAll('.shelf-includes li').length).toBe(2);
    // reading order (and the order on phones): the text, the offer with its button, the list
    expect(Array.from(panels[0].children).map(part => part.classList[0])).toEqual(['shelf-main', 'shelf-offer', 'shelf-includes']);
    expect(panels[0].querySelector('.shelf-offer .shelf-cta')).not.toBeNull();
    expect(panels[0].querySelector('.shelf-cta')!.getAttribute('href')).toBe('/contact');
  });

  /**
   * @description A click opens another service; the branch leads from its model.
   * @input click 'Monitoring'.
   * @output its detail is the only visible one, branch at index 1, button /contact?type=support.
   */
  it('switches the detail', () => {
    const { fixture, el } = create(still());
    el.querySelectorAll<HTMLButtonElement>('.shelf-item')[1].click();
    fixture.detectChanges();
    expect(el.querySelectorAll('.shelf-panel--on').length).toBe(1);
    expect(el.querySelector('.shelf-panel--on h3')!.textContent).toBe('We watch');
    expect(el.querySelector<HTMLElement>('.shelf-link')!.style.getPropertyValue('--at')).toBe('1');
    expect(el.querySelector('.shelf-panel--on .shelf-cta')!.getAttribute('href')).toBe('/contact?type=support');
  });

  /**
   * @description The library is loaded only when the shelf gets into the window; with reduced motion
   *   the models are drawn at once in their final pose.
   * @input reduced motion; before and after revealAll().
   * @output the watched elements differ (the shared observer keeps one callback per element);
   *   loader 0 -> 1 calls; no .shelf--live; both canvases painted.
   */
  it('loads the library when it shows and draws without motion', async () => {
    const motion = still();
    const watch = spyOn(motion, 'whenVisible').and.callThrough();
    const { el, loader } = create(motion);
    const own = watch.calls.allArgs().map(args => args[0]).filter(node => node.matches('.shelf, .shelf-row, .shelf-panels'));
    expect(own.length).toBe(3);
    expect(new Set(own).size).toBe(3);
    expect(loader).not.toHaveBeenCalled();
    motion.revealAll();
    await loader.calls.mostRecent().returnValue;
    await new Promise(resolve => setTimeout(resolve));
    expect(loader).toHaveBeenCalledTimes(1);
    expect(el.querySelector('.shelf')!.classList).not.toContain('shelf--live');
    expect(Array.from(el.querySelectorAll('canvas')).every(painted)).toBeTrue();
  });

  /**
   * @description With motion the branch and the detail wait and show together with the models.
   * @input motion allowed; revealAll().
   * @output .shelf--live without .shelf--on and the detail hidden; then with it and the detail rises.
   */
  it('starts the motion when it shows', () => {
    const motion = new FakeWebMotion();
    const shelf = create(motion).el.querySelector('.shelf')!;
    const details = shelf.querySelector<HTMLElement>('.shelf-panels')!;
    expect(getComputedStyle(details).opacity).toBe('0');
    expect(shelf.classList).toContain('shelf--live');
    expect(shelf.classList).not.toContain('shelf--on');
    motion.revealAll();
    expect(shelf.classList).toContain('shelf--on');
    expect(details.style.opacity).not.toBe('');
  });

  /**
   * @description Without the library (failed download) everything can still be read and chosen.
   * @input a loader that rejects; click 'Monitoring'.
   * @output its detail opens, no error.
   */
  it('works without the pictures', async () => {
    const motion = new FakeWebMotion();
    const { fixture, el } = create(motion, () => Promise.reject(new Error('offline')));
    motion.revealAll();
    await fixture.whenStable();
    el.querySelectorAll<HTMLButtonElement>('.shelf-item')[1].click();
    fixture.detectChanges();
    expect(el.querySelector('.shelf-panel--on h3')!.textContent).toBe('We watch');
  });
});
