/**
 * @file languages.component.spec.ts
 * @path src/app/admin/core-pages/languages/languages.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of LanguagesComponent (Core → Jazyky): the list with where each central
 *   language is offered (links to the windows "Jazyky" of the applications), adding a language,
 *   renaming / the flag, deleting a language, the load error and the permissions.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (DataHandler spy, alert spy, i18n stub returning the key
 *   path, permission stub), ResourceCacheService (real), the registered applications (APPS).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';

import { CoreLanguage, LanguagesComponent } from './languages.component';
import { ResourceCacheService } from '../../../core/services/resource-cache.service';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';
import { APPS } from '../../../apps/apps.registry';

describe('LanguagesComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<LanguagesComponent>;
  let component: LanguagesComponent;

  // two installed applications with their own languages (any - the core depends on none of them)
  const [first, second] = APPS.filter(app => !!app.languagesPage);
  const languages = (): CoreLanguage[] => [
    { code: 'cz', name: 'Čeština', isBuiltIn: true, iconUrl: '/storage/cz.png', apps: [{ module: first.id, active: true }, { module: second.id, active: true }] },
    { code: 'de', name: 'Deutsch', isBuiltIn: false, iconUrl: null, apps: [{ module: first.id, active: false }] },
  ];

  const setup = async (granted: string[] | 'all' = 'all') => {
    ctx = createAdminTestContext({ granted });
    (ctx.dataHandler as any).getQuietly.and.callFake((url: string) => (url === 'core/languages' ? of(languages()) : throwError(() => ({ status: 404 }))));
    await TestBed.configureTestingModule({ imports: [LanguagesComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(LanguagesComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  };

  afterEach(() => fixture?.destroy());

  /**
   * @description The list: every central language, the built-in one marked; where it is offered in
   *   each application with its own languages (on / off / not offered) - a link to the window
   *   "Jazyky" of the application (`?languages=open`).
   * @input core/languages cz (the first and the second installed application with own languages
   *   on), de (the first off)
   * @output 2 rows; cz states first on, second on; de first off, second none; links to
   *   /admin/<first>/<its languages page>?languages=open; edit / delete buttons (no delete for cz)
   */
  it('lists the central languages with where they are offered', async () => {
    await setup();
    const rows = fixture.nativeElement.querySelectorAll('.lang-row');
    expect(rows.length).toBe(2);
    const [cz, de] = component.languages!;
    // the applications of this test (another installed application with its own languages is listed too)
    const states = (language: typeof cz) => component.appsOf(language).filter(a => a.id === first.id || a.id === second.id).map(a => [a.id, a.state]);
    expect(states(cz)).toEqual([[first.id, 'on'], [second.id, 'on']]);
    expect(states(de)).toEqual([[first.id, 'off'], [second.id, 'none']]);
    const link = rows[1].querySelector('a.lang-app') as HTMLAnchorElement;
    expect(link.getAttribute('href')).toBe(`/admin/${first.id}/${first.languagesPage}?languages=open`);
    expect(rows[0].querySelectorAll('.am-btn--danger').length).toBe(0);
    expect(rows[1].querySelectorAll('.am-btn--danger').length).toBe(1);
    expect(component.offeredIn(de)).toBe(`admin-layout.${first.nameKey}`);
  });

  /**
   * @description Adding: a code of 2 letters and a name are required, a code already there is
   *   refused in the window; a valid language is sent as FormData; the API refusing the code
   *   shows the translated message; after a change the cached `*:languages` lists are dropped.
   * @input openAdd(); code 'd'; code 'de'; code 'sk' without a name; 'sk' + 'Slovenčina'
   *   (POST ok); then 422 {errors.code: ['…already exists.']}
   * @output code_format_error; code_exists_error; name_required_error; postQuietly('core/languages',
   *   FormData code sk, name Slovenčina); window closed, list reloaded, success alert, the cached
   *   key 'x:languages' dropped; then code_exists_error and the window open
   */
  it('adds a language', async () => {
    await setup();
    const cache = TestBed.inject(ResourceCacheService);
    let loads = 0;
    cache.get('x:languages', () => of(++loads)).subscribe();
    component.openAdd();
    component.newCode = 'd';
    component.submitAdd();
    expect(component.formError).toBe('core-languages.code_format_error');
    component.newCode = 'de';
    component.newName = 'Deutsch';
    component.submitAdd();
    expect(component.formError).toBe('core-languages.code_exists_error');
    component.newCode = 'sk';
    component.newName = ' ';
    component.submitAdd();
    expect(component.formError).toBe('core-languages.name_required_error');

    const post = (ctx.dataHandler as any).postQuietly as jasmine.Spy;
    post.and.returnValue(of({}));
    component.newName = 'Slovenčina';
    component.submitAdd();
    const [url, fd] = post.calls.mostRecent().args;
    expect(url).toBe('core/languages');
    expect([(fd as FormData).get('code'), (fd as FormData).get('name'), (fd as FormData).get('icon')]).toEqual(['sk', 'Slovenčina', null]);
    expect(component.addOpen).toBeFalse();
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'core-languages.added_message', 'success');
    cache.get('x:languages', () => of(++loads)).subscribe();
    expect(loads).toBe(2);

    component.openAdd();
    component.newCode = 'hu';
    component.newName = 'Magyar';
    post.and.returnValue(throwError(() => ({ status: 422, error: { errors: { code: ["The language 'hu' already exists."] } } })));
    component.submitAdd();
    expect(component.formError).toBe('core-languages.code_exists_error');
    expect(component.addOpen).toBeTrue();
  });

  /**
   * @description The code field keeps only lowercase letters, at most 2; a flag must be a raster
   *   image of at most 512 kB.
   * @input inputs 'DE1x', 'ď'; an SVG; a 600 kB PNG
   * @output 'de', ''; icon_invalid_error twice, no icon chosen
   */
  it('keeps the code and the flag valid', async () => {
    await setup();
    const field = document.createElement('input');
    const type = (value: string) => { field.value = value; component.onCodeInput({ target: field } as unknown as Event); };
    type('DE1x');
    expect(component.newCode).toBe('de');
    type('ď');
    expect(component.newCode).toBe('');
    const file = (type: string, size: number) => { const f = new File(['x'], 'f', { type }); Object.defineProperty(f, 'size', { value: size }); return f; };
    component.onIconSelected('new', { target: { files: [file('image/svg+xml', 10)], value: 'x' } } as any);
    expect(component.formError).toBe('core-languages.icon_invalid_error');
    component.onIconSelected('new', { target: { files: [file('image/png', 600 * 1024)], value: 'x' } } as any);
    expect(component.newIcon).toBeNull();
  });

  /**
   * @description Editing: a new name is saved (PUT), removing the flag posts an empty icon form,
   *   nothing changed closes without a request.
   * @input openEdit(cz); no change; then name 'Česky' + remove the flag
   * @output no request; putQuietly('core/languages/cz', {name: 'Česky'}) and postQuietly
   *   ('core/languages/cz/icon', empty FormData); success alert
   */
  it('renames a language and removes its flag', async () => {
    await setup();
    const [cz] = component.languages!;
    component.openEdit(cz);
    component.submitEdit();
    expect((ctx.dataHandler as any).putQuietly).not.toHaveBeenCalled();
    expect(component.editing).toBeNull();

    (ctx.dataHandler as any).putQuietly.and.returnValue(of({}));
    (ctx.dataHandler as any).postQuietly.and.returnValue(of({}));
    component.openEdit(cz);
    component.editName = 'Česky';
    component.removeIcon = true;
    component.submitEdit();
    expect((ctx.dataHandler as any).putQuietly).toHaveBeenCalledWith('core/languages/cz', { name: 'Česky' });
    const [url, fd] = (ctx.dataHandler as any).postQuietly.calls.mostRecent().args;
    expect(url).toBe('core/languages/cz/icon');
    expect((fd as FormData).get('icon')).toBeNull();
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'core-languages.saved_message', 'success');
  });

  /**
   * @description Deleting: never Czech; the window lists where the language is offered; confirming
   *   deletes it and reloads the list.
   * @input askDelete(cz); askDelete(de); render; confirmDelete()
   * @output deleting null; the window with 'core-languages.delete_apps'; delete('core/languages/de');
   *   deleting null; success alert
   */
  it('deletes a language', async () => {
    await setup();
    const [cz, de] = component.languages!;
    component.askDelete(cz);
    expect(component.deleting).toBeNull();
    component.askDelete(de);
    fixture.detectChanges();
    expect(document.body.textContent).toContain('core-languages.delete_apps');
    (ctx.dataHandler as any).delete.and.returnValue(of(null));
    component.confirmDelete();
    expect((ctx.dataHandler as any).delete).toHaveBeenCalledWith('core/languages/de');
    expect(component.deleting).toBeNull();
    expect(ctx.alert.open).toHaveBeenCalledWith('shared.success', 'core-languages.deleted_message', 'success');
  });

  /**
   * @description A failed load offers "Try again"; without the permissions only the list is shown.
   * @input getQuietly fails; then only core-languages-view
   * @output loadFailed and the retry button; no add / edit / delete buttons
   */
  it('shows a load error and respects the permissions', async () => {
    await setup(['core-languages-view']);
    expect(component.canCreate || component.canUpdate || component.canDelete).toBeFalse();
    expect(fixture.nativeElement.querySelectorAll('.lang-row .am-btn').length).toBe(0);

    (ctx.dataHandler as any).getQuietly.and.returnValue(throwError(() => ({ status: 500 })));
    component.load();
    fixture.detectChanges();
    expect(component.loadFailed).toBeTrue();
    expect(fixture.nativeElement.textContent).toContain('core-languages.retry_button');
  });
});
