/**
 * @file release-notes.service.spec.ts
 * @path src/app/admin/components/releases/release-notes.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ReleaseNotesService: one load of `core/releases`, the failed state,
 *   and the per-module notice - nothing on the first visit, only the unseen releases that changed
 *   the module, gone after markSeen.
 * @dependencies src/testing/admin-test-helpers.ts (DataHandler spy).
 */

import { TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { RELEASE_SEEN_KEY, ReleaseNotes, ReleaseNotesService, changeCountKey } from './release-notes.service';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('ReleaseNotesService', () => {
  let ctx: AdminTestContext;
  let service: ReleaseNotesService;
  const notes: ReleaseNotes = {
    current: 'v3',
    releases: [
      { version: 'v3', date: '2026-03-01', changes: [{ type: 'fixed', area: 'shop', part: 'admin', text: 'Shop fix' }] },
      { version: 'v2', date: '2026-02-01', changes: [{ type: 'added', area: 'core', part: 'admin', text: 'Core feature' }] },
      { version: 'v1', date: '2026-01-01', changes: [{ type: 'added', area: 'core', part: 'admin', text: 'Old' }] },
    ],
  };
  const get = () => (ctx.dataHandler as any).get as jasmine.Spy;
  /** localStorage key of the seen version of a module for the signed-in user of the stub. */
  const key = (module: string) => `${RELEASE_SEEN_KEY}${ctx.auth.getUserId()}.${module}`;
  const clearSeen = () => Object.keys(localStorage).filter(k => k.startsWith(RELEASE_SEEN_KEY)).forEach(k => localStorage.removeItem(k));

  beforeEach(() => {
    clearSeen();
    ctx = createAdminTestContext({ granted: [] });
    TestBed.configureTestingModule({ providers: ctx.providers });
    get().and.returnValue(of(notes));
    service = TestBed.inject(ReleaseNotesService);
  });

  afterEach(clearSeen);

  /**
   * @description The notes load once; a failure sets `failed`.
   * @input load() twice; a new service with a failing request.
   * @output 1 request to core/releases, current 'v3'; failed true.
   */
  it('loads once', () => {
    service.load();
    service.load();
    expect(get().calls.count()).toBe(1);
    expect(get()).toHaveBeenCalledWith('core/releases');
    expect(service.current()).toBe('v3');

    get().and.returnValue(throwError(() => new Error('down')));
    const other = TestBed.runInInjectionContext(() => new ReleaseNotesService());
    other.load();
    expect(other.failed()).toBeTrue();
  });

  /**
   * @description First visit: nothing, the running version is remembered (for the signed-in
   *   user). After an update only the releases since the seen version that changed the module;
   *   markSeen hides them.
   * @input load(); unseenFor('core') (first); seen core = v1, shop = v2, web = v1; markSeen('core').
   * @output []; core: [v2] (v3 did not change the core); shop: [v3]; web: []; core after markSeen: [].
   */
  it('shows the unseen releases of a module only', () => {
    service.load();
    expect(service.unseenFor('core')).toEqual([]);
    expect(localStorage.getItem(key('core'))).toBe('v3');

    localStorage.setItem(key('core'), 'v1');
    localStorage.setItem(key('shop'), 'v2');
    localStorage.setItem(key('web'), 'v1');
    service.markSeen('nothing');
    expect(service.unseenFor('core').map(r => r.version)).toEqual(['v2']);
    expect(service.unseenFor('shop').map(r => r.version)).toEqual(['v3']);
    expect(service.unseenFor('shop')[0].changes.map(c => c.text)).toEqual(['Shop fix']);
    expect(service.unseenFor('web')).toEqual([]);

    service.markSeen('core');
    expect(service.unseenFor('core')).toEqual([]);
  });

  /**
   * @description A seen version that is not among the releases (a rollback to an older release,
   *   a development version) shows nothing - never the whole history - and remembers the running
   *   one.
   * @input seen core = v4 (newer than the running v3); seen shop = 'dev'.
   * @output unseenFor core [] and seen v3; shop [] and seen v3.
   */
  it('shows nothing after a rollback', () => {
    service.load();
    localStorage.setItem(key('core'), 'v4');
    localStorage.setItem(key('shop'), 'dev');
    expect(service.unseenFor('core')).toEqual([]);
    expect(localStorage.getItem(key('core'))).toBe('v3');
    expect(service.unseenFor('shop')).toEqual([]);
    expect(localStorage.getItem(key('shop'))).toBe('v3');
  });

  /**
   * @description The seen version is per user: another admin of the same browser keeps his own;
   *   the key without the user (older versions) is read as the start.
   * @input legacy key core = v1; user A reads core, marks it seen; user B (another id) reads core.
   * @output A: [v2] then seen v3 under A's key; B: [v2] from the legacy key (A's mark is not his).
   */
  it('keeps the seen version per user', () => {
    service.load();
    localStorage.setItem(RELEASE_SEEN_KEY + 'core', 'v1');
    expect(service.unseenFor('core').map(r => r.version)).toEqual(['v2']);
    service.markSeen('core');
    expect(localStorage.getItem(key('core'))).toBe('v3');

    ctx.auth.getUserId.and.returnValue('someone-else');
    service.markSeen('nothing');
    expect(service.unseenFor('core').map(r => r.version)).toEqual(['v2']);
  });

  /**
   * @description The form of the word "change" for a count (Czech: 1 / 2-4 / 0, 5+).
   * @input 0, 1, 2, 4, 5, 21.
   * @output many, one, few, few, many, many.
   */
  it('picks the form of the word for a count', () => {
    expect([0, 1, 2, 4, 5, 21].map(changeCountKey)).toEqual(['change_many', 'change_one', 'change_few', 'change_few', 'change_many', 'change_many']);
  });
});
