/**
 * @file media-slot.directive.spec.ts
 * @path src/app/public/media/media-slot.directive.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of MediaSlotDirective and the helpers of media.models: the slot is
 *   marked for the visual editor, the template default stays without a stored medium, an image
 *   gets the stored src + srcset (widths), a video its src + poster, and null restores the defaults.
 * @dependencies
 * - PublicMediaService stub (a signal map per module); mediaUrl / mediaSrcset from media.models.
 */

import { Component, Signal, WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';

import { MediaSlotDirective } from './media-slot.directive';
import { PublicMediaService } from './public-media.service';
import { MediaMap, MediaPayload, mediaSrcset, mediaUrl } from './media.models';
import { environment } from '../../../environments/environment';

const STORAGE = environment.public_storage_url;

@Component({
  standalone: true,
  imports: [MediaSlotDirective],
  template: `
    <img appMediaSlot="home.hero" mediaModule="web" src="assets/hero.webp" srcset="assets/hero-800.webp 800w, assets/hero.webp 1600w" alt="">
    <video appMediaSlot="home.demo_video" mediaModule="web" poster="assets/poster.webp"></video>
  `,
})
class HostComponent {}

describe('MediaSlotDirective', () => {
  let map: WritableSignal<MediaMap>;

  beforeEach(() => {
    map = signal<MediaMap>({});
    TestBed.configureTestingModule({
      imports: [HostComponent],
      providers: [{ provide: PublicMediaService, useValue: { media: (): Signal<MediaMap> => map } }],
    });
  });

  /** Renders the host and gives its img and video. */
  function render(): { img: HTMLImageElement; video: HTMLVideoElement; detect: () => void } {
    const fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();
    TestBed.tick(); // the slot is applied after the render (afterRenderEffect)
    const el: HTMLElement = fixture.nativeElement;
    return { img: el.querySelector('img')!, video: el.querySelector('video')!, detect: () => { fixture.detectChanges(); TestBed.tick(); } };
  }

  const image: MediaPayload = {
    type: 'image', path: 'media/web/home-hero-a-1600.webp', poster_path: null, width: 1600, height: 971,
    variants: [{ width: 800, path: 'media/web/home-hero-a-800.webp' }, { width: 1600, path: 'media/web/home-hero-a-1600.webp' }],
  };

  /**
   * @description Without a stored medium the template stays exactly as written; the slot is marked
   *   with module:key for the visual editor.
   * @input render with an empty map.
   * @output data-jsw-media 'web:home.hero' / 'web:home.demo_video'; src, srcset, poster unchanged.
   */
  it('marks the slot and keeps the template default', () => {
    const { img, video } = render();
    expect(img.getAttribute('data-jsw-media')).toBe('web:home.hero');
    expect(video.getAttribute('data-jsw-media')).toBe('web:home.demo_video');
    expect(img.getAttribute('src')).toBe('assets/hero.webp');
    expect(img.getAttribute('srcset')).toBe('assets/hero-800.webp 800w, assets/hero.webp 1600w');
    expect(video.getAttribute('poster')).toBe('assets/poster.webp');
    expect(video.hasAttribute('src')).toBeFalse();
  });

  /**
   * @description A stored image replaces src and srcset (all widths); removing it restores the defaults.
   * @input map with home.hero; then the empty map.
   * @output storage src + srcset "… 800w, … 1600w"; then the template values again.
   */
  it('shows a stored image and restores the default', () => {
    const { img, detect } = render();
    map.set({ 'home.hero': image });
    detect();
    expect(img.getAttribute('src')).toBe(`${STORAGE}/media/web/home-hero-a-1600.webp`);
    expect(img.getAttribute('srcset')).toBe(`${STORAGE}/media/web/home-hero-a-800.webp 800w, ${STORAGE}/media/web/home-hero-a-1600.webp 1600w`);

    map.set({});
    detect();
    expect(img.getAttribute('src')).toBe('assets/hero.webp');
    expect(img.getAttribute('srcset')).toBe('assets/hero-800.webp 800w, assets/hero.webp 1600w');
  });

  /**
   * @description A stored video gets its src and poster; without a stored poster the template
   *   poster stays; one variant of an image gives no srcset.
   * @input map with a video (poster) → video without a poster.
   * @output src + poster from storage; then the template poster.
   */
  it('shows a stored video with its poster', () => {
    const { video, detect } = render();
    map.set({ 'home.demo_video': { type: 'video', path: 'media/web/demo.mp4', variants: [], poster_path: 'media/web/demo.webp', width: 1280, height: 720 } });
    detect();
    expect(video.getAttribute('src')).toBe(`${STORAGE}/media/web/demo.mp4`);
    expect(video.getAttribute('poster')).toBe(`${STORAGE}/media/web/demo.webp`);

    map.set({ 'home.demo_video': { type: 'video', path: 'media/web/demo2.mp4', variants: [], poster_path: null, width: 1280, height: 720 } });
    detect();
    expect(video.getAttribute('src')).toBe(`${STORAGE}/media/web/demo2.mp4`);
    expect(video.getAttribute('poster')).toBe('assets/poster.webp');
  });

  /**
   * @description The URL helpers: storage paths get the storage URL, absolute URLs stay; a single
   *   variant gives no srcset.
   * @input mediaUrl('media/x.webp'), mediaUrl('https://cdn/x.webp'), mediaUrl(''), mediaSrcset of one variant.
   * @output storage URL; unchanged; ''; ''.
   */
  it('builds the URLs of the stored files', () => {
    expect(mediaUrl('media/x.webp')).toBe(`${STORAGE}/media/x.webp`);
    expect(mediaUrl('https://cdn/x.webp')).toBe('https://cdn/x.webp');
    expect(mediaUrl('')).toBe('');
    expect(mediaSrcset({ ...image, variants: [image.variants[0]] })).toBe('');
  });

  /**
   * @description An uploaded file is flagged (`data-jsw-media-stored` - the CSS of the page crops
   *   it into the frame of the default); a stored file that cannot be loaded (deleted on the
   *   server) falls back to the default instead of a broken image, and a new upload is shown again.
   * @input map with home.hero; an error event of the img; a new stored image.
   * @output flag present; after the error the template src / srcset and no flag; then the new src.
   */
  it('flags an uploaded file and falls back to the default when it fails to load', () => {
    const { img, detect } = render();
    map.set({ 'home.hero': image });
    detect();
    expect(img.hasAttribute('data-jsw-media-stored')).toBeTrue();

    img.dispatchEvent(new Event('error'));
    detect();
    expect(img.getAttribute('src')).toBe('assets/hero.webp');
    expect(img.getAttribute('srcset')).toBe('assets/hero-800.webp 800w, assets/hero.webp 1600w');
    expect(img.hasAttribute('data-jsw-media-stored')).toBeFalse();

    map.set({ 'home.hero': { ...image, path: 'media/web/home-hero-b-1600.webp', variants: [] } });
    detect();
    expect(img.getAttribute('src')).toBe(`${STORAGE}/media/web/home-hero-b-1600.webp`);
    expect(img.hasAttribute('srcset')).toBeFalse();
  });
});
