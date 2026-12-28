/**
 * @file support.component.spec.ts
 * @path src/app/admin/core-pages/support/support.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of SupportComponent (Core → Hlášení chyb): storing, testing and removing the
 *   key.
 * @dependencies src/testing/admin-test-helpers.ts.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { SupportComponent } from './support.component';
import { SupportLinkService } from './support-link.service';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('SupportComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<SupportComponent>;
  let page: SupportComponent;
  let link: jasmine.SpyObj<SupportLinkService>;
  const KEY = `abc_${'0'.repeat(24)}_${'a'.repeat(64)}`;
  const el = () => fixture.nativeElement as HTMLElement;
  const data = () => ctx.dataHandler as any;

  beforeEach(async () => {
    ctx = createAdminTestContext({ granted: 'all' });
    ctx.i18n.getMergedSection.and.returnValue(new Proxy({}, { get: (_, key) => key === 'test_ok' ? 'Projekt: {project}' : String(key) }));
    data().getQuietly.and.returnValue(of({ has_key: false, key_changed_at: null }));
    link = jasmine.createSpyObj('SupportLinkService', ['load']);
    await TestBed.configureTestingModule({ imports: [SupportComponent], providers: [...ctx.providers, { provide: SupportLinkService, useValue: link }] }).compileComponents();
    fixture = TestBed.createComponent(SupportComponent);
    page = fixture.componentInstance;
    fixture.detectChanges();
  });

  afterEach(() => fixture.destroy());

  /**
   * @description A wrong key is refused here; a stored one is tried at once, the field is emptied and
   *   the menu item shown.
   * @input 'abc'; the key with spaces.
   * @output error_key without a request; PUT { key }, then POST test; '' and link.load(); 'Projekt: E-shop'.
   */
  it('stores and tries the key', () => {
    page.key.set('abc');
    page.save();
    expect([page.error(), data().putQuietly.calls.count()]).toEqual(['error_key', 0]);
    data().putQuietly.and.returnValue(of({ has_key: true, key_changed_at: '2026-12-27T10:00:00+01:00' }));
    data().post.and.returnValue(of({ result: 'ok', project: 'E-shop' }));
    page.key.set(` ${KEY} `);
    page.save();
    fixture.detectChanges();
    expect(data().putQuietly).toHaveBeenCalledOnceWith('core/support/settings', { key: KEY });
    expect(data().post).toHaveBeenCalledOnceWith('core/support/test', {});
    expect([page.key(), link.load.calls.count(), el().querySelector('.sup-ok')!.textContent]).toEqual(['', 1, 'Projekt: E-shop']);
    expect(el().querySelectorAll('.sup-actions button').length).toBe(2);
  });

  /**
   * @description A refused key says so; a failed save keeps the typed key.
   * @input The test refused; PUT 422; PUT 500.
   * @output test_refused; error_key; error_save; the key kept.
   */
  it('says what is wrong', () => {
    data().post.and.returnValue(of({ result: 'refused', project: '' }));
    page.tryConnection();
    fixture.detectChanges();
    expect(el().querySelector('.ss-note--fail')!.textContent).toBe('test_refused');
    page.key.set(KEY);
    for (const [status, text] of [[422, 'error_key'], [500, 'error_save']] as const) {
      data().putQuietly.and.returnValue(throwError(() => ({ status })));
      page.save();
      expect([page.error(), page.key(), page.busy()]).toEqual([text, KEY, false]);
    }
  });

  /**
   * @description Removing asks first; the item disappears.
   * @input Refused; confirmed.
   * @output No request; PUT { key: null } and link.load().
   */
  it('removes the key', async () => {
    ctx.confirm.open.and.resolveTo(false);
    await page.remove();
    expect(data().putQuietly).not.toHaveBeenCalled();
    ctx.confirm.open.and.resolveTo(true);
    data().putQuietly.and.returnValue(of({ has_key: false, key_changed_at: null }));
    await page.remove();
    expect(data().putQuietly).toHaveBeenCalledOnceWith('core/support/settings', { key: null });
    expect(link.load).toHaveBeenCalledTimes(1);
  });
});
