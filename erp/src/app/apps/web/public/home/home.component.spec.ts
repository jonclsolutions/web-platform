/**
 * @file home.component.spec.ts
 * @path src/app/apps/web/public/home/home.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of HomeComponent and the tech-stack marquee helper: the marquee rows are
 *   repeated to a minimum length and doubled for a seamless loop; the page renders its texts and
 *   every tech card (logo or placeholder); the hero headline split into
 *   words and the static hero for reduced motion; the pinned hero scene on any screen width; the
 *   decorative layers of the pinned hero let clicks through to the hero CTAs; the images / the
 *   demo video of the media slots (the default without an upload, the uploaded video played on a click).
 * @dependencies
 * - createPublicPageContext, FakeWebMotion (motion test double), PublicMediaService (override).
 */

import { TestBed } from '@angular/core/testing';

import { HomeComponent } from './home.component';
import { TECH_STACK_ROW_BOTTOM, TECH_STACK_ROW_TOP, buildMarqueeLoop } from './tech-stack.config';
import { createPublicPageContext } from '../../../../../testing/public-test-helpers';
import { WebMotionService } from '../motion/web-motion.service';
import { FakeWebMotion } from '../motion/motion.testing';
import { PublicMediaService } from '../../../../public/media/public-media.service';
import { environment } from '../../../../../environments/environment';

describe('HomeComponent', () => {
  /**
   * @description Marquee loop: empty → []; short rows repeated until ≥ minPerCopy, then doubled.
   * @input [] ; 3 items with min 10; 12 items with min 10.
   * @output []; 24 items (12 per copy); 24 items (one copy of 12, doubled).
   */
  it('builds seamless marquee loops', () => {
    const items = [{ name: 'A', logo: null }, { name: 'B', logo: 'b.svg' }, { name: 'C', logo: null }];
    expect(buildMarqueeLoop([])).toEqual([]);
    const loop = buildMarqueeLoop(items);
    expect(loop.length).toBe(24);
    expect(loop.slice(0, 12)).toEqual(loop.slice(12));
    expect(buildMarqueeLoop(Array(12).fill(items[0])).length).toBe(24);
  });

  /**
   * @description Page: all tech items listed once in the static list, rows looped; texts rendered.
   * @input home translations with hero / faq.
   * @output techStackAll = top + bottom rows; loops are buildMarqueeLoop of each row; 'Question 1' rendered.
   */
  it('renders the home page with the tech stack', () => {
    const ctx = createPublicPageContext({ translations: { home: { hero: { cta_primary: 'Start' }, faq: { heading: 'FAQ', q1: 'Question 1' }, cta: { contact: { btn: 'Write' } } } } });
    TestBed.configureTestingModule({ imports: [HomeComponent], providers: ctx.providers });
    const fixture = TestBed.createComponent(HomeComponent);
    fixture.detectChanges();
    const page = fixture.componentInstance;
    expect(page.techStackAll).toEqual([...TECH_STACK_ROW_TOP, ...TECH_STACK_ROW_BOTTOM]);
    expect(page.techStackTopLoop).toEqual(buildMarqueeLoop(TECH_STACK_ROW_TOP));
    expect(page.techStackBottomLoop).toEqual(buildMarqueeLoop(TECH_STACK_ROW_BOTTOM));
    expect(fixture.nativeElement.textContent).toContain('Question 1');
    expect(fixture.nativeElement.textContent).toContain(TECH_STACK_ROW_TOP[0].name);
  });

  /**
   * @description The hero headline is written word by word (line break kept); with reduced motion
   *   the hero is not pinned.
   * @input hero.heading 'We build\nproducts'; reduced = true.
   * @output 3 words, one <br>; the hero without the pinned class.
   */
  it('renders the hero headline by words and a static hero for reduced motion', () => {
    const motion = new FakeWebMotion();
    motion.reduced = true;
    const ctx = createPublicPageContext({ translations: { home: { hero: { heading: 'We build\nproducts' } } } });
    TestBed.configureTestingModule({ imports: [HomeComponent], providers: [...ctx.providers, { provide: WebMotionService, useValue: motion }] });
    const fixture = TestBed.createComponent(HomeComponent);
    fixture.detectChanges();
    const heading = fixture.nativeElement.querySelector('.hero-heading') as HTMLElement;
    expect(heading.querySelectorAll('.rv-word').length).toBe(3);
    expect(heading.querySelectorAll('br').length).toBe(1);
    expect(fixture.componentInstance.heroPinned).toBeFalse();
    expect((fixture.nativeElement.querySelector('.hero') as HTMLElement).classList).not.toContain('hero--pinned');
  });

  /**
   * @description With motion allowed the hero is pinned on every screen width (phones included):
   *   at the start the screen is tilted and the text visible, at the end the screen is flat and the
   *   text gone. Phones use their measured geometry, wide screens the desktop pose – both end flat.
   * @input motion allowed; translations with the hero heading; scene progress 0, then 1.
   * @output heroPinned true; tilt > 20° and text opacity 1 at 0; tilt 0° and text opacity 0 at 1.
   */
  it('runs the pinned hero scene whenever motion is allowed', async () => {
    const motion = new FakeWebMotion();
    const ctx = createPublicPageContext({ translations: { home: { hero: { heading: 'We build products' } } } });
    TestBed.configureTestingModule({ imports: [HomeComponent], providers: [...ctx.providers, { provide: WebMotionService, useValue: motion }] });
    const fixture = TestBed.createComponent(HomeComponent);
    fixture.detectChanges();
    await Promise.resolve(); // the scene starts in a microtask after the view query
    const root = fixture.nativeElement as HTMLElement;
    const device = root.querySelector('.hero-device') as HTMLElement;
    const content = root.querySelector('.hero-content') as HTMLElement;
    expect(fixture.componentInstance.heroPinned).toBeTrue();
    motion.scrollTo(0);
    const tilt = () => parseFloat(/rotateX\(([-\d.]+)deg\)/.exec(device.style.transform)?.[1] ?? 'NaN');
    expect(tilt()).toBeGreaterThan(20);
    expect(Number(content.style.opacity)).toBe(1);
    motion.scrollTo(1);
    expect(tilt()).toBe(0);
    expect(Number(content.style.opacity)).toBe(0);
  });

  /**
   * @description Pinned hero: the device frame wrapper is absolutely positioned over the hero text
   *   (from the top of the stage), so it and the scroll hint must not take pointer events – the
   *   CTAs below them have to stay clickable.
   * @input heroPinned = true (desktop pose), component styles attached to the document.
   * @output .hero--pinned on the section; pointer-events 'none' on .hero-device-in and .hero-hint;
   *   'auto' on both CTA links.
   */
  it('keeps the hero CTAs clickable under the pinned device frame', () => {
    const ctx = createPublicPageContext({ translations: { home: { hero: { cta_primary: 'Contact', cta_secondary: 'Services' } } } });
    TestBed.configureTestingModule({ imports: [HomeComponent], providers: [...ctx.providers, { provide: WebMotionService, useValue: new FakeWebMotion() }] });
    const fixture = TestBed.createComponent(HomeComponent);
    // heroPinned is readonly (decided once from the viewport); the headless test window is narrow.
    (fixture.componentInstance as unknown as { heroPinned: boolean }).heroPinned = true;
    fixture.detectChanges();
    const root = fixture.nativeElement as HTMLElement;
    expect((root.querySelector('.hero') as HTMLElement).classList).toContain('hero--pinned');
    expect(getComputedStyle(root.querySelector('.hero-device-in') as HTMLElement).pointerEvents).toBe('none');
    expect(getComputedStyle(root.querySelector('.hero-hint') as HTMLElement).pointerEvents).toBe('none');
    const links = Array.from(root.querySelectorAll<HTMLElement>('.hero-cta-row a'));
    expect(links.length).toBe(2);
    links.forEach(link => expect(getComputedStyle(link).pointerEvents).toBe('auto'));
  });

  /**
   * @description The images and the demo video are media slots of the 'web' module: without an
   *   upload the page is as before (the placeholder of the video with its label); an uploaded
   *   video shows its poster with the play button only, a click plays it with the controls.
   * @input render; override home.demo_video (video + poster); click the placeholder (play spied).
   * @output 4 slots marked (hero, 2 stories, video); the label of the placeholder; then src +
   *   poster from the storage, no label, a button; after the click no placeholder, controls, play().
   */
  it('marks the media slots and plays an uploaded demo video', () => {
    const ctx = createPublicPageContext({ translations: { home: { sys_features: { demo_video_placeholder: 'Video soon', demo_video_label: 'Demo' } } } });
    TestBed.configureTestingModule({ imports: [HomeComponent], providers: ctx.providers });
    const fixture = TestBed.createComponent(HomeComponent);
    fixture.detectChanges();
    TestBed.tick(); // the slots are applied after the render (afterRenderEffect)
    const el: HTMLElement = fixture.nativeElement;
    expect(Array.from(el.querySelectorAll('[data-jsw-media]')).map(e => e.getAttribute('data-jsw-media')))
      .toEqual(['web:home.hero', 'web:home.story_1', 'web:home.story_2', 'web:home.demo_video']);
    expect(el.querySelector('.sys-demo-video-label_temp_new')?.textContent).toContain('Video soon');

    TestBed.inject(PublicMediaService).override('web', 'home.demo_video',
      { type: 'video', path: 'media/web/demo.mp4', variants: [], poster_path: 'media/web/demo.webp', width: 1280, height: 720 });
    fixture.detectChanges();
    TestBed.tick(); // the slots are applied after the render (afterRenderEffect)
    const video = el.querySelector('video.sys-demo-video-el_temp_new') as HTMLVideoElement;
    expect(video.getAttribute('src')).toBe(`${environment.public_storage_url}/media/web/demo.mp4`);
    expect(video.getAttribute('poster')).toBe(`${environment.public_storage_url}/media/web/demo.webp`);
    expect(el.querySelector('.sys-demo-video-label_temp_new')).toBeNull();
    expect(el.querySelector('button.sys-demo-play-btn_temp_new')).not.toBeNull();

    const play = spyOn(video, 'play').and.returnValue(Promise.resolve());
    (el.querySelector('.sys-demo-video-placeholder_temp_new') as HTMLElement).click();
    fixture.detectChanges();
    expect(play).toHaveBeenCalled();
    expect(video.hasAttribute('controls')).toBeTrue();
    expect(el.querySelector('.sys-demo-video-placeholder_temp_new')).toBeNull();
  });

  /**
   * @description The playing demo video can be enlarged: the same <video> moves into the lightbox
   *   (page scroll locked, focus on the close button) and back on Esc / the cross / a click beside it.
   * @input uploaded video, play; enlarge; Esc; enlarge again; the cross; enlarge; a click on the
   *   backdrop; enlarge and destroy the page.
   * @output no enlarge button before play; open: the video in .demo-lightbox-box, the lightbox open
   *   and not inert, <html> overflow hidden, the close button focused; closed: the video back in the
   *   section, overflow restored, the focus on the enlarge button; destroy while open restores too.
   */
  it('enlarges the playing demo video into a lightbox and back', () => {
    const ctx = createPublicPageContext({ translations: { home: { sys_features: { demo_video_label: 'Demo', demo_video_expand: 'Enlarge', demo_video_close: 'Close' } } } });
    TestBed.configureTestingModule({ imports: [HomeComponent], providers: ctx.providers });
    const fixture = TestBed.createComponent(HomeComponent);
    fixture.detectChanges();
    TestBed.inject(PublicMediaService).override('web', 'home.demo_video',
      { type: 'video', path: 'media/web/demo.mp4', variants: [], poster_path: null, width: 1920, height: 1080 });
    fixture.detectChanges();
    TestBed.tick();
    const el: HTMLElement = fixture.nativeElement;
    const html = document.documentElement;
    const section = el.querySelector('.sys-demo-video_temp_new') as HTMLElement;
    const video = el.querySelector('video.sys-demo-video-el_temp_new') as HTMLVideoElement;
    spyOn(video, 'play').and.returnValue(Promise.resolve());
    expect(el.querySelector('.sys-demo-expand')).toBeNull();
    (el.querySelector('.sys-demo-video-placeholder_temp_new') as HTMLElement).click();
    fixture.detectChanges();

    const lightbox = el.querySelector('.demo-lightbox') as HTMLElement;
    const box = el.querySelector('.demo-lightbox-box') as HTMLElement;
    const open = () => { (el.querySelector('.sys-demo-expand') as HTMLButtonElement).click(); fixture.detectChanges(); };
    const expectClosed = () => {
      expect(lightbox.classList).not.toContain('demo-lightbox--open');
      expect(lightbox.hasAttribute('inert')).toBeTrue();
      expect(video.parentElement).toBe(section);
      expect(html.style.overflow).toBe('');
    };
    expectClosed();
    expect(el.querySelector('.sys-demo-expand')?.getAttribute('aria-label')).toBe('Enlarge');

    open();
    expect(lightbox.classList).toContain('demo-lightbox--open');
    expect(lightbox.hasAttribute('inert')).toBeFalse();
    expect(video.parentElement).toBe(box);
    expect(html.style.overflow).toBe('hidden');
    expect(document.activeElement).toBe(el.querySelector('.demo-lightbox-close'));

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    fixture.detectChanges();
    expectClosed();
    expect(document.activeElement).toBe(el.querySelector('.sys-demo-expand'));

    open();
    (el.querySelector('.demo-lightbox-close') as HTMLButtonElement).click();
    fixture.detectChanges();
    expectClosed();

    open();
    video.click();                  // a click on the video itself keeps it open
    fixture.detectChanges();
    expect(video.parentElement).toBe(box);
    lightbox.click();               // beside the video
    fixture.detectChanges();
    expectClosed();

    open();
    fixture.destroy();
    expect(html.style.overflow).toBe('');
  });
});
