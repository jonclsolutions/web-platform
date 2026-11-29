/**
 * @file new-version-bar.component.spec.ts
 * @path src/app/admin/components/releases/new-version-bar.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of NewVersionBarComponent: starts the watch, shows nothing while the tab
 *   is current, the light red bar with the text and the reload button once outdated.
 * @dependencies admin test context (i18n returns the key path), NewVersionService stub.
 */

import { TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';

import { NewVersionBarComponent } from './new-version-bar.component';
import { NewVersionService } from './new-version.service';
import { createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('NewVersionBarComponent', () => {
  /**
   * @description Nothing until outdated; then role=alert with the text and Reload, which reloads.
   * @input outdated false; then true; click the button.
   * @output start() called; no .nv-bar; then text 'releases.new_version_text', button
   *   'releases.new_version_reload'; reload() called.
   */
  it('offers the reload once a new version runs', () => {
    const ctx = createAdminTestContext({ granted: [] });
    const stub = { outdated: signal(false), start: jasmine.createSpy('start'), reload: jasmine.createSpy('reload') };
    TestBed.configureTestingModule({ imports: [NewVersionBarComponent], providers: [...ctx.providers, { provide: NewVersionService, useValue: stub }] });
    const fixture = TestBed.createComponent(NewVersionBarComponent);
    fixture.detectChanges();
    expect(stub.start).toHaveBeenCalled();
    expect(fixture.nativeElement.querySelector('.nv-bar')).toBeNull();

    stub.outdated.set(true);
    fixture.detectChanges();
    const bar: HTMLElement = fixture.nativeElement.querySelector('.nv-bar');
    expect(bar.getAttribute('role')).toBe('alert');
    expect(bar.querySelector('.nv-text')!.textContent!.trim()).toBe('releases.new_version_text');
    const button = bar.querySelector('.nv-reload') as HTMLButtonElement;
    expect(button.textContent!.trim()).toBe('releases.new_version_reload');
    button.click();
    expect(stub.reload).toHaveBeenCalled();
  });
});
