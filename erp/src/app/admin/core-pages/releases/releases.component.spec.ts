/**
 * @file releases.component.spec.ts
 * @path src/app/admin/core-pages/releases/releases.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ReleasesComponent (page Core → Releases): running version, the
 *   releases with their changes (newest expanded, toggling), the filter by area (from `?area=`
 *   too), the empty and the failed state.
 * @dependencies src/testing/admin-test-helpers.ts (DataHandler spy, i18n and permission stubs).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap } from '@angular/router';
import { BehaviorSubject, of, throwError } from 'rxjs';

import { ReleasesComponent } from './releases.component';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';
import { requiresApps } from '../../../../testing/requires-apps';

describe('ReleasesComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ReleasesComponent>;
  let query: BehaviorSubject<any>;
  const notes = {
    current: 'v2',
    releases: [
      { version: 'v2', date: '2026-02-01', changes: [
        { type: 'security', area: 'core', part: 'admin', text: 'Core security', ref: '#5' },
        { type: 'fixed', area: 'shop', part: 'public', text: 'Shop fix' },
      ] },
      { version: 'v1', date: '2026-01-01', changes: [{ type: 'added', area: 'core', part: 'admin', text: 'Core old' }] },
    ],
  };

  const setup = async (answer: any, area: string | null = null) => {
    ctx = createAdminTestContext({ granted: ['view-eshop', 'shop-orders-view'] });
    (ctx.dataHandler as any).get.and.returnValue(answer);
    query = new BehaviorSubject(convertToParamMap(area ? { area } : {}));
    await TestBed.configureTestingModule({
      imports: [ReleasesComponent],
      providers: [...ctx.providers, { provide: ActivatedRoute, useValue: { queryParamMap: query } }],
    }).compileComponents();
    fixture = TestBed.createComponent(ReleasesComponent);
    fixture.detectChanges();
  };

  afterEach(() => fixture?.destroy());

  /**
   * @description The running version (no subtitle), both releases, the newest open with its
   *   changes grouped by type (heading with the count; area, public part, text, ticket); a click
   *   opens the older one and closes the newest.
   * @input Notes v2 / v1; click both heads.
   * @output 'v2' in the header, no subtitle; 2 releases, v2 with the running badge and the groups
   *   security (1) then fixed (1); v1 closed; after the clicks v2 closed, v1 open.
   */
  it('lists the releases with the newest open', async () => {
    requiresApps('shop');
    await setup(of(notes));
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelector('.rl-current')!.textContent).toContain('v2');
    const releases = el.querySelectorAll('.rl-release');
    expect(releases.length).toBe(2);
    expect(releases[0].querySelector('.rl-badge')).not.toBeNull();
    expect(el.querySelector('p.ph-subtitle')).toBeNull();
    const groups = Array.from(releases[0].querySelectorAll('.rl-group'));
    expect(groups.map(g => g.className.includes('rl-group--security') ? 'security' : g.className.includes('rl-group--fixed') ? 'fixed' : '?')).toEqual(['security', 'fixed']);
    expect(groups[0].querySelector('.rl-group-title')!.textContent!.replace(/\s+/g, ' ').trim()).toBe('releases.group_security 1');
    const changes = releases[0].querySelectorAll('.rl-change');
    expect(changes.length).toBe(2);
    expect(changes[0].querySelector('.rl-ref')!.textContent!.trim()).toBe('#5');
    expect(changes[1].querySelector('.rl-area')!.textContent).toContain('releases.part_public');
    expect(releases[1].querySelector('.rl-groups')).toBeNull();

    (releases[0].querySelector('.rl-release-head') as HTMLButtonElement).click();
    (releases[1].querySelector('.rl-release-head') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(releases[0].querySelector('.rl-groups')).toBeNull();
    expect(releases[1].querySelector('.rl-groups')).not.toBeNull();
  });

  /**
   * @description Filter: the buttons all / core / the user's applications; `?area=shop` shows
   *   only the release that changed the shop; an unknown area falls back to all.
   * @input ?area=shop; then ?area=blog.
   * @output Buttons all, core, shop (tabs with the phone drop-down); one release v2 with
   *   'Shop fix'; then both releases.
   */
  it('filters by area', async () => {
    requiresApps('shop');
    await setup(of(notes), 'shop');
    const el: HTMLElement = fixture.nativeElement;
    expect(fixture.componentInstance.areas.map(a => a.id)).toEqual(['all', 'core', 'shop']);
    expect(el.querySelectorAll('.rl-release').length).toBe(1);
    expect(el.querySelector('.rl-text')!.textContent).toContain('Shop fix');
    expect(el.querySelector('.rl-filter .rbb-btn.active .rbb-label')!.textContent!.trim()).toBe('admin-layout.module_shop');
    expect(el.querySelector('.rl-filter .rbb-select-trigger')).not.toBeNull();

    query.next(convertToParamMap({ area: 'blog' }));
    fixture.detectChanges();
    expect(fixture.componentInstance.area).toBe('all');
    expect(el.querySelectorAll('.rl-release').length).toBe(2);
  });

  /**
   * @description The expanded releases are kept by version: opening v2 and then filtering to the
   *   core (where v2 becomes the first) keeps v2 open and v1 closed; the newest release of all
   *   (v3, shop only) was the one open at first. The count uses the right form of the word.
   * @input v3 (shop), v2 (2 core changes), v1 (1 core change); open v2; ?area=core.
   * @output at first only v3 open; core filter: v2 open, v1 closed; counts '2 releases.change_few'
   *   and '1 releases.change_one'.
   */
  it('keeps the expanded releases by version', async () => {
    requiresApps('shop');
    await setup(of({ current: 'v3', releases: [
      { version: 'v3', date: '2026-03-01', changes: [{ type: 'fixed', area: 'shop', part: 'admin', text: 'Shop' }] },
      { version: 'v2', date: '2026-02-01', changes: [{ type: 'fixed', area: 'core', part: 'admin', text: 'A' }, { type: 'added', area: 'core', part: 'admin', text: 'B' }] },
      { version: 'v1', date: '2026-01-01', changes: [{ type: 'added', area: 'core', part: 'admin', text: 'Old' }] },
    ] }));
    const el: HTMLElement = fixture.nativeElement;
    const open = () => Array.from(el.querySelectorAll('.rl-release--open .rl-version')).map(v => v.textContent!.trim());
    expect(open()).toEqual(['v3']);
    (el.querySelectorAll('.rl-release-head')[1] as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(open()).toEqual(['v3', 'v2']);

    query.next(convertToParamMap({ area: 'core' }));
    fixture.detectChanges();
    expect(open()).toEqual(['v2']);
    expect(Array.from(el.querySelectorAll('.rl-count')).map(c => c.textContent!.trim())).toEqual(['2 releases.change_few', '1 releases.change_one']);
  });

  /**
   * @description Empty and failed states.
   * @input No releases; a failing request.
   * @output .rl-empty with 'releases.empty'; .rl-error with 'releases.failed'.
   */
  it('shows the empty and the failed state', async () => {
    await setup(of({ current: 'dev', releases: [] }));
    expect(fixture.nativeElement.querySelector('.rl-empty')!.textContent.trim()).toBe('releases.empty');
    fixture.destroy();
    TestBed.resetTestingModule();
    await setup(throwError(() => new Error('down')));
    expect(fixture.nativeElement.querySelector('.rl-error')!.textContent.trim()).toBe('releases.failed');
  });
});
