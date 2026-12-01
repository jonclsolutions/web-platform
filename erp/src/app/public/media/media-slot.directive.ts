/**
 * @file media-slot.directive.ts
 * @path src/app/public/media/media-slot.directive.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description An image of a public page the admin may change (a media slot): while the slot has
 *   a stored image the element shows it (`src` + `srcset` of its widths), otherwise the default of
 *   the template stays untouched - the layout and the CSS of the page never change. A `<video>`
 *   gets its stored file and poster. The element is marked with its slot (`data-jsw-media`) so the
 *   visual editor of the admin can outline and select it, and with `data-jsw-media-stored` while
 *   it shows an uploaded file - the CSS of the page fits such a file into the frame of the default
 *   (`object-fit: cover`), whatever its shape.
 * @usage `<img appMediaSlot="home.hero" mediaModule="web" [src]="default" [srcset]="defaultSrcset" sizes="…">`
 * @dependencies PublicMediaService, media.models
 * @note The files are set after the template has set its own bindings in the same render
 *   (afterRenderEffect) - with the media already known (publicMediaGuard) the browser only ever
 *   requests the right file. A stored file that fails to load (deleted on the server) falls back
 *   to the default instead of a broken image.
 */

import { DestroyRef, Directive, ElementRef, Renderer2, afterRenderEffect, computed, inject, input } from '@angular/core';
import { PublicMediaService } from './public-media.service';
import { MEDIA_SLOT_ATTRIBUTE, MEDIA_STORED_ATTRIBUTE, MediaPayload, mediaSrcset, mediaUrl } from './media.models';

@Directive({
  selector: '[appMediaSlot]',
  standalone: true,
})
export class MediaSlotDirective {
  private readonly element = inject(ElementRef<HTMLElement>);
  private readonly renderer = inject(Renderer2);
  private readonly service = inject(PublicMediaService);

  /** Key of the slot (`home.hero`). */
  readonly appMediaSlot = input.required<string>();
  /** Application of the slot (`web`). */
  readonly mediaModule = input.required<string>();

  /** The stored medium of the slot (null = the default of the template). */
  private readonly media = computed(() => this.service.media(this.mediaModule())()[this.appMediaSlot()] ?? null);
  /** The default of the template (`src`, `srcset`, `poster`) - put back when the slot returns to it. */
  private defaults: { src: string | null; srcset: string | null; poster: string | null } | null = null;
  /** The stored file that failed to load (shown as the default until another one comes). */
  private broken: string | null = null;

  constructor() {
    afterRenderEffect({
      write: () => {
        this.renderer.setAttribute(this.element.nativeElement, MEDIA_SLOT_ATTRIBUTE, `${this.mediaModule()}:${this.appMediaSlot()}`);
        this.apply(this.media());
      },
    });
    const unlisten = this.renderer.listen(this.element.nativeElement, 'error', () => this.onError());
    inject(DestroyRef).onDestroy(unlisten);
  }

  /**
   * @description Shows the stored medium, or the default of the template.
   * @param media Stored medium, null = the default.
   */
  private apply(media: MediaPayload | null): void {
    const el = this.element.nativeElement;
    if (media && media.path === this.broken) media = null;
    if (!this.defaults) {
      if (!media) return; // nothing to change yet - the template shows its default
      this.defaults = { src: el.getAttribute('src'), srcset: el.getAttribute('srcset'), poster: el.getAttribute('poster') };
    }
    this.set(MEDIA_STORED_ATTRIBUTE, media ? '' : null, true);
    if (el instanceof HTMLVideoElement) {
      this.set('poster', media?.poster_path ? mediaUrl(media.poster_path) : this.defaults.poster);
      this.set('src', media ? mediaUrl(media.path) : this.defaults.src);
      return;
    }
    // the srcset first: the browser picks from it, the src is the fallback
    this.set('srcset', media ? (mediaSrcset(media) || null) : this.defaults.srcset);
    this.set('src', media ? mediaUrl(media.path) : this.defaults.src);
  }

  /** @description A stored file that cannot be loaded: back to the default of the template. */
  private onError(): void {
    const media = this.media();
    if (!media || !this.defaults || this.broken === media.path) return;
    this.broken = media.path;
    this.apply(null);
  }

  /**
   * @description Sets an attribute (null removes it).
   * @param name Attribute.
   * @param value Value.
   * @param allowEmpty An empty value is kept (a flag attribute).
   */
  private set(name: string, value: string | null, allowEmpty = false): void {
    const el = this.element.nativeElement;
    if (value === null || (value === '' && !allowEmpty)) {
      if (el.hasAttribute(name)) this.renderer.removeAttribute(el, name);
    } else if (el.getAttribute(name) !== value) {
      // an unchanged src is not set again - the browser would request the file once more
      this.renderer.setAttribute(el, name, value);
    }
  }
}
