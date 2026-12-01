/**
 * @file public-media.service.spec.ts
 * @path src/app/public/media/public-media.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of PublicMediaService: one load of the stored media per module, the
 *   signal of a slot, a failed load keeps the defaults, the preview overrides of the visual editor
 *   (kept when the load answers later), refused module names, the readiness the route guard waits
 *   for (publicMediaGuard, with its timeout).
 * @dependencies
 * - HttpTestingController.
 */

import { TestBed, fakeAsync, flushMicrotasks, tick } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';

import { PublicMediaService } from './public-media.service';
import { publicMediaGuard } from './public-media.guard';
import { MediaPayload } from './media.models';
import { environment } from '../../../environments/environment';

const API = environment.base_api_url;

/** A stored image. */
const image = (path: string): MediaPayload => ({ type: 'image', path, variants: [{ width: 800, path }], poster_path: null, width: 800, height: 400 });

describe('PublicMediaService', () => {
  let http: HttpTestingController;
  let service: PublicMediaService;

  beforeEach(() => {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
    http = TestBed.inject(HttpTestingController);
    service = TestBed.inject(PublicMediaService);
  });
  afterEach(() => http.verify());

  /**
   * @description The media of a module are loaded once (shared by every slot of the module) and
   *   a slot signal gives its medium or null (the default of the template).
   * @input media('web') twice, slot('web','home.hero'), slot('web','home.story_1'); response with home.hero.
   * @output one GET public/media/web; hero = the stored image; story_1 null.
   */
  it('loads the media of a module once and gives the medium of a slot', () => {
    const all = service.media('web');
    service.media('web');
    const hero = service.slot('web', 'home.hero');
    const story = service.slot('web', 'home.story_1');
    expect(hero()).toBeNull();

    http.expectOne(`${API}/public/media/web`).flush({ data: { 'home.hero': image('media/web/home-hero.webp') } });
    expect(hero()?.path).toBe('media/web/home-hero.webp');
    expect(story()).toBeNull();
    expect(Object.keys(all())).toEqual(['home.hero']);
  });

  /**
   * @description A failed load is quiet: the page keeps its default images.
   * @input media('shop'); response 500.
   * @output empty map, no error thrown.
   */
  it('keeps the defaults when the load fails', () => {
    const all = service.media('shop');
    http.expectOne(`${API}/public/media/shop`).flush('x', { status: 500, statusText: 'Error' });
    expect(all()).toEqual({});
  });

  /**
   * @description The visual editor previews a change before the load answers: the override stays
   *   (the load only fills the rest); null removes the medium (back to the default).
   * @input slot signal; override(home.hero, new); response with an older hero and story_1; override(story_1, null).
   * @output hero = the override; story_1 from the response, then null.
   */
  it('keeps the overrides of the editor and removes a medium with null', () => {
    const hero = service.slot('web', 'home.hero');
    const story = service.slot('web', 'home.story_1');
    service.override('web', 'home.hero', image('media/web/new.webp'));
    http.expectOne(`${API}/public/media/web`).flush({ data: { 'home.hero': image('media/web/old.webp'), 'home.story_1': image('media/web/s.webp') } });
    expect(hero()?.path).toBe('media/web/new.webp');
    expect(story()?.path).toBe('media/web/s.webp');

    service.override('web', 'home.story_1', null);
    expect(story()).toBeNull();
  });

  /**
   * @description A module name the API would refuse is not requested at all.
   * @input media('../x').
   * @output no request; empty map.
   */
  it('does not request an invalid module name', () => {
    expect(service.media('../x')()).toEqual({});
    http.expectNone(() => true);
  });

  /**
   * @description The pages wait for the media before they render (publicMediaGuard): ready after
   *   the answer, also after a failed one; a slow API lets the page go after the timeout.
   * @input whenReady('web') answered; whenReady('shop') failed; whenReady('slow', 800) unanswered + 800 ms.
   * @output ready() false → true; resolved for each; the slow one only after the timeout; a known
   *   one at once.
   */
  it('tells when the media are known, at most after the timeout', fakeAsync(() => {
    const emitted: string[] = [];
    expect(service.ready('web')()).toBeFalse();
    void TestBed.runInInjectionContext(() => (publicMediaGuard('web')({} as any, {} as any) as Promise<boolean>).then(() => emitted.push('web')));
    void service.whenReady('shop').then(() => emitted.push('shop'));
    void service.whenReady('slow').then(() => emitted.push('slow'));
    http.expectOne(`${API}/public/media/web`).flush({ data: {} });
    http.expectOne(`${API}/public/media/shop`).flush('x', { status: 500, statusText: 'Error' });
    flushMicrotasks();
    expect(service.ready('web')()).toBeTrue();
    expect(emitted).toEqual(['web', 'shop']);

    tick(PublicMediaService.READY_TIMEOUT_MS);
    expect(emitted).toEqual(['web', 'shop', 'slow']);
    http.expectOne(`${API}/public/media/slow`).flush({ data: {} });
    // known already: at once
    let known = false;
    void service.whenReady('web').then(() => (known = true));
    flushMicrotasks();
    expect(known).toBeTrue();
  }));
});
