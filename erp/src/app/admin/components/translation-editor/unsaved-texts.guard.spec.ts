/**
 * @file unsaved-texts.guard.spec.ts
 * @path src/app/admin/components/translation-editor/unsaved-texts.guard.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the guard of the pages of the texts: it asks the page, a page without
 *   `confirmLeave` (or none) is left at once; while the page asks, the navigation is stopped at
 *   once and made again after "leave" (Back → history back, else the address), never twice; an
 *   upload of a medium in progress is asked about first (MediaUploadTracker).
 * @dependencies unsavedTextsGuard, Router, Location (spied), MediaUploadTracker, ConfirmDialogService (spied)
 */

import { Location } from '@angular/common';
import { TestBed, fakeAsync, flushMicrotasks } from '@angular/core/testing';
import { ActivatedRouteSnapshot, Router, RouterStateSnapshot } from '@angular/router';
import { AGREED_LEAVE_MS, LeaveConfirmable, resetUnsavedTextsGuard, unsavedTextsGuard } from './unsaved-texts.guard';
import { MediaUploadTracker } from '../media-slots/media-upload-tracker.service';
import { ConfirmDialogService } from '../../../core/services/confirm-dialog.service';
import { AdminLocalizationService } from '../../../core/services/admin-localization.service';

describe('unsavedTextsGuard', () => {
  let router: jasmine.SpyObj<Router>;
  let location: jasmine.SpyObj<Location>;
  let trigger: 'imperative' | 'popstate' = 'imperative';
  let confirm: jasmine.SpyObj<ConfirmDialogService>;

  beforeEach(() => {
    router = jasmine.createSpyObj<Router>('Router', ['navigateByUrl', 'getCurrentNavigation']);
    router.navigateByUrl.and.resolveTo(true);
    router.getCurrentNavigation.and.callFake(() => ({ trigger }) as any);
    location = jasmine.createSpyObj<Location>('Location', ['back']);
    confirm = jasmine.createSpyObj<ConfirmDialogService>('ConfirmDialogService', ['open']);
    TestBed.configureTestingModule({ providers: [
      { provide: Router, useValue: router }, { provide: Location, useValue: location },
      { provide: ConfirmDialogService, useValue: confirm },
      { provide: AdminLocalizationService, useValue: { getValue: (key: string) => key } },
    ] });
    trigger = 'imperative';
    resetUnsavedTextsGuard();
  });

  afterEach(() => resetUnsavedTextsGuard());

  const run = (component: unknown, url = '/admin/web/dashboard') => TestBed.runInInjectionContext(() =>
    unsavedTextsGuard(component as LeaveConfirmable, {} as ActivatedRouteSnapshot, {} as RouterStateSnapshot, { url } as RouterStateSnapshot));

  /**
   * @description A plain answer of the page decides; without the method / a page the way is free.
   * @input pages answering false, true; {}; null
   * @output false; true; true; true
   */
  it('asks the page before leaving it', () => {
    expect(run({ confirmLeave: () => false })).toBeFalse();
    expect(run({ confirmLeave: () => true })).toBeTrue();
    expect(run({})).toBeTrue();
    expect(run(null)).toBeTrue();
  });

  /**
   * @description While the page asks, the navigation stops at once (a second Back only asks again);
   *   "stay" does nothing, "leave" makes it again - by the address for a link, by history back for
   *   Back - and that one passes the guard once.
   * @input a link to the dashboard answered stay, then leave; Back answered leave
   * @output false at once; nothing on stay; navigateByUrl(dashboard) on leave, then the guard true
   *   once and asking again after; Back → false, location.back() on leave
   */
  it('stops the navigation while asking and makes it again after leave', fakeAsync(() => {
    let answer!: (leave: boolean) => void;
    const page = { confirmLeave: () => new Promise<boolean>(resolve => { answer = resolve; }) };
    expect(run(page)).toBeFalse();
    answer(false);
    flushMicrotasks();
    expect(router.navigateByUrl).not.toHaveBeenCalled();

    expect(run(page)).toBeFalse();
    answer(true);
    flushMicrotasks();
    expect(router.navigateByUrl).toHaveBeenCalledOnceWith('/admin/web/dashboard');
    expect(run(page)).toBeTrue();
    expect(run(page)).toBeFalse();
    answer(false);
    flushMicrotasks();

    trigger = 'popstate';
    expect(run(page)).toBeFalse();
    expect(run(page)).toBeFalse(); // a second Back with the window open: asks again, stays
    answer(true);
    flushMicrotasks();
    expect(location.back).toHaveBeenCalledTimes(1);
  }));

  /**
   * @description An agreed leave whose navigation never came (nowhere to go back to) does not let
   *   a later way out pass without asking.
   * @input a link answered leave; no check of the guard within AGREED_LEAVE_MS; a new way out
   * @output the later navigation is stopped (the page asks again)
   */
  it('forgets an agreed leave whose navigation never came', fakeAsync(() => {
    let answer!: (leave: boolean) => void;
    const page = { confirmLeave: () => new Promise<boolean>(resolve => { answer = resolve; }) };
    const now = spyOn(Date, 'now').and.returnValue(1_000_000);
    expect(run(page)).toBeFalse();
    answer(true);
    flushMicrotasks();
    now.and.returnValue(1_000_000 + AGREED_LEAVE_MS + 1);
    expect(run(page)).toBeFalse();
  }));

  /**
   * @description An upload of a medium in progress is asked about before the texts of the page:
   *   "stay" keeps the page (the page is not even asked), "leave" asks the page next; when the
   *   upload ends nothing about it is asked; the browser asks before closing the tab meanwhile.
   * @input an upload started; leave answered stay, then leave (page answers true); upload ended.
   * @output confirm(leave_title, leave_message, labels); no page question, no navigation; then the
   *   navigation after the page agreed; the beforeunload listener (prevents closing the tab)
   *   registered while uploading and removed once after; at the end the guard asks only the page.
   */
  it('asks about a running upload first', fakeAsync(() => {
    const tracker = TestBed.inject(MediaUploadTracker);
    // (a synthetic beforeunload would be taken by Karma for a page reload - the listener is checked)
    const added = spyOn(window, 'addEventListener').and.callThrough();
    const removed = spyOn(window, 'removeEventListener').and.callThrough();
    const end = tracker.start();
    const listener = added.calls.allArgs().find(args => args[0] === 'beforeunload')?.[1] as (event: Event) => void;
    expect(listener).toBeDefined();
    const unload = { preventDefault: jasmine.createSpy('preventDefault'), returnValue: undefined } as unknown as BeforeUnloadEvent;
    listener(unload);
    expect(unload.preventDefault).toHaveBeenCalled();
    const page = jasmine.createSpyObj<LeaveConfirmable>('page', ['confirmLeave']);
    page.confirmLeave.and.returnValue(true);

    confirm.open.and.returnValue(Promise.resolve(false));
    expect(run(page)).toBeFalse();
    flushMicrotasks();
    expect(confirm.open).toHaveBeenCalledWith('media-slots.leave_title', 'media-slots.leave_message',
      { confirm: 'media-slots.leave_confirm', cancel: 'media-slots.leave_cancel' });
    expect(page.confirmLeave).not.toHaveBeenCalled();
    expect(router.navigateByUrl).not.toHaveBeenCalled();

    confirm.open.and.returnValue(Promise.resolve(true));
    expect(run(page)).toBeFalse();
    flushMicrotasks();
    expect(page.confirmLeave).toHaveBeenCalledTimes(1);
    expect(router.navigateByUrl).toHaveBeenCalledWith('/admin/web/dashboard');
    resetUnsavedTextsGuard();

    end();
    end(); // safe twice
    expect(removed.calls.allArgs().filter(args => args[0] === 'beforeunload' && args[1] === listener).length).toBe(1);
    expect(tracker.active()).toBe(0);
    expect(run(page)).toBeTrue();
    expect(confirm.open).toHaveBeenCalledTimes(2);
  }));
});
