/**
 * @file embed-frame.component.ts
 * @path src/app/shared/components/embed-frame/embed-frame.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Frame of an embedded part of the site (EmbedRegistry - e.g. the reservation form on
 *   a page of the website): an iframe of the own site whose height follows the height reported by
 *   the embedded page (embed-height.ts) - no second scroll bar; until the first report a minimum
 *   height. A move to another page inside the frame brings the top of the frame into view when
 *   it is above the screen (under a fixed header of the page - EMBED_TOP_MARGIN; audit B1).
 *   Messages are taken only from the own origin and from the window of this frame.
 * @usage <app-embed-frame src="/cs/booking/embed/konzultace" title="Rezervace – Konzultace" />
 * @dependencies embed-height.ts; DomSanitizer (the address is checked to be a path of the site)
 */

import { ChangeDetectionStrategy, Component, DestroyRef, ElementRef, computed, inject, input, signal } from '@angular/core';
import { DomSanitizer, SafeResourceUrl } from '@angular/platform-browser';
import { embedHeightOf, isEmbedNavigation } from '../../utils/embed-height';

/** Height before the first report (px). */
export const EMBED_MIN_HEIGHT = 360;

/** Room above the frame when its top is brought into view - a fixed header of the page (px). */
export const EMBED_TOP_MARGIN = 96;

/** A path of the own site (no scheme, host, `//`, `..`). */
const SITE_PATH = /^\/(?!\/)[a-z0-9/_-]*$/i;

@Component({
  selector: 'app-embed-frame',
  standalone: true,
  template: `
    @if (url(); as safe) {
      <iframe class="ef-frame" [src]="safe" [title]="title()" [style.height.px]="height()"
              loading="lazy" referrerpolicy="same-origin"></iframe>
    }
  `,
  styles: [`
    :host { display: block; }
    .ef-frame { display: block; width: 100%; border: 0; background: transparent; color-scheme: normal; scroll-margin-top: 96px; } /* = EMBED_TOP_MARGIN */
  `],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class EmbedFrameComponent {
  /** Path of the embedded page on this site (with its language - `/cs/booking/embed`). */
  readonly src = input.required<string>();
  /** Title of the frame (screen readers). */
  readonly title = input.required<string>();

  /** Height of the frame. */
  readonly height = signal(EMBED_MIN_HEIGHT);

  private readonly host = inject(ElementRef<HTMLElement>);
  private readonly sanitizer = inject(DomSanitizer);

  /** Trusted address of a path of the site, null for anything else (never another site). */
  readonly url = computed<SafeResourceUrl | null>(() => {
    const src = this.src();
    return SITE_PATH.test(src) && !src.includes('..') ? this.sanitizer.bypassSecurityTrustResourceUrl(src) : null;
  });

  constructor() {
    const listener = (event: MessageEvent) => this.onMessage(event);
    window.addEventListener('message', listener);
    inject(DestroyRef).onDestroy(() => window.removeEventListener('message', listener));
  }

  /**
   * @description A height from the window of this frame (own origin only) sets the frame; a move
   *   to another page inside it shows the top of the frame.
   * @param event Message of a window.
   */
  onMessage(event: MessageEvent): void {
    const frame = (this.host.nativeElement as HTMLElement).querySelector('iframe');
    if (event.origin !== window.location.origin || !frame || event.source !== frame.contentWindow) return;
    if (isEmbedNavigation(event.data)) {
      this.revealTop(frame);
      return;
    }
    const height = embedHeightOf(event.data);
    if (height !== null) this.height.set(height);
  }

  /**
   * @description Brings the top of the frame into view when it is above the screen or under the
   *   fixed header (the visitor would see the middle of the new page); a frame shown from its
   *   top stays where it is. Without motion when the visitor asks for less motion.
   * @param frame The iframe.
   */
  private revealTop(frame: HTMLIFrameElement): void {
    if (frame.getBoundingClientRect().top >= EMBED_TOP_MARGIN) return;
    const calm = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    frame.scrollIntoView({ block: 'start', behavior: calm ? 'auto' : 'smooth' });
  }
}
