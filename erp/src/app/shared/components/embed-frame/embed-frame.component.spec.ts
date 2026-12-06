/**
 * @file embed-frame.component.spec.ts
 * @path src/app/shared/components/embed-frame/embed-frame.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of EmbedFrameComponent: an iframe of a path of the site with its title
 *   and the minimum height; the height follows only a message of the own origin from its own
 *   window; a move inside the frame shows its top only when it is above the screen (audit B1);
 *   another site / a climbing path gives no frame; the listener is removed with it.
 * @dependencies TestBed (the component alone)
 */

import { TestBed } from '@angular/core/testing';
import { EMBED_MIN_HEIGHT, EMBED_TOP_MARGIN, EmbedFrameComponent } from './embed-frame.component';
import { EMBED_HEIGHT_MESSAGE, EMBED_NAVIGATED_MESSAGE } from '../../utils/embed-height';

describe('EmbedFrameComponent', () => {
  const render = (src: string) => {
    const fixture = TestBed.createComponent(EmbedFrameComponent);
    fixture.componentRef.setInput('src', src);
    fixture.componentRef.setInput('title', 'Rezervace – Kurz');
    fixture.detectChanges();
    return fixture;
  };

  /**
   * @description The frame of a path: title, lazy, the minimum height; a height of its own window
   *   and origin is taken; of another origin / another window / not a height is ignored.
   * @input src '/cs/booking/embed/kurz'; messages: own (640), other origin, other window, wrong type.
   * @output iframe src ends with the path, title, height 360 px → 640 px; the rest ignored.
   */
  it('shows a path of the site and follows its height', () => {
    const fixture = render('/cs/booking/embed/kurz');
    const frame = fixture.nativeElement.querySelector('iframe') as HTMLIFrameElement;
    expect(frame.getAttribute('src')).toBe('/cs/booking/embed/kurz');
    expect(frame.title).toBe('Rezervace – Kurz');
    expect(frame.getAttribute('loading')).toBe('lazy');
    expect(frame.style.height).toBe(`${EMBED_MIN_HEIGHT}px`);

    const component = fixture.componentInstance;
    const message = (data: unknown, origin = window.location.origin, source: unknown = frame.contentWindow) =>
      component.onMessage({ data, origin, source } as MessageEvent);
    message({ type: EMBED_HEIGHT_MESSAGE, height: 640 });
    message({ type: EMBED_HEIGHT_MESSAGE, height: 900 }, 'https://evil.test');
    message({ type: EMBED_HEIGHT_MESSAGE, height: 900 }, window.location.origin, window);
    message({ type: 'x', height: 900 });
    fixture.detectChanges();
    expect(frame.style.height).toBe('640px');
  });

  /**
   * @description Never another site: an address with a host, a protocol-relative one or a climbing
   *   path gives no frame (and no message is taken without it).
   * @input 'https://evil.test/x', '//evil.test', '/cs/../admin'.
   * @output No iframe; a message changes nothing.
   */
  it('refuses an address outside the site', () => {
    for (const src of ['https://evil.test/x', '//evil.test', '/cs/../admin']) {
      const fixture = render(src);
      expect(fixture.nativeElement.querySelector('iframe')).withContext(src).toBeNull();
      fixture.componentInstance.onMessage({ data: { type: EMBED_HEIGHT_MESSAGE, height: 500 }, origin: window.location.origin, source: null } as MessageEvent);
      expect(fixture.componentInstance.height()).toBe(EMBED_MIN_HEIGHT);
      fixture.destroy();
    }
  });

  /**
   * @description The window listener is added with the frame and removed with it.
   * @input Create and destroy.
   * @output addEventListener / removeEventListener('message', the same function).
   */
  it('listens only while it exists', () => {
    const add = spyOn(window, 'addEventListener').and.callThrough();
    const remove = spyOn(window, 'removeEventListener').and.callThrough();
    const fixture = render('/cs/booking/embed');
    const listener = add.calls.all().find(call => call.args[0] === 'message')!.args[1];
    fixture.destroy();
    expect(remove).toHaveBeenCalledWith('message', listener);
  });

  /**
   * @description A move to another page inside the frame: its top above the screen (or under the
   *   fixed header) is brought into view, smoothly unless less motion is asked; a frame shown from
   *   its top stays; another window cannot move the page.
   * @input top -282 (motion), top -10 (reduced motion), top 200; the message from another window.
   * @output scrollIntoView start smooth; start auto; not called; not called.
   */
  it('shows the top of the frame after a move inside it', () => {
    const fixture = render('/cs/booking/embed');
    const frame = fixture.nativeElement.querySelector('iframe') as HTMLIFrameElement;
    const scroll = spyOn(frame, 'scrollIntoView');
    let top = -282;
    spyOn(frame, 'getBoundingClientRect').and.callFake(() => ({ top } as DOMRect));
    const reduced = spyOn(window, 'matchMedia').and.returnValue({ matches: false } as MediaQueryList);
    const move = (source: unknown = frame.contentWindow) =>
      fixture.componentInstance.onMessage({ data: { type: EMBED_NAVIGATED_MESSAGE }, origin: window.location.origin, source } as MessageEvent);

    move();
    expect(scroll).toHaveBeenCalledOnceWith({ block: 'start', behavior: 'smooth' });
    reduced.and.returnValue({ matches: true } as MediaQueryList);
    top = EMBED_TOP_MARGIN - 10;
    move();
    expect(scroll.calls.mostRecent().args[0]).toEqual({ block: 'start', behavior: 'auto' });
    scroll.calls.reset();
    top = 200;
    move();
    move(window);
    expect(scroll).not.toHaveBeenCalled();
    expect(fixture.componentInstance.height()).toBe(EMBED_MIN_HEIGHT);
  });
});
