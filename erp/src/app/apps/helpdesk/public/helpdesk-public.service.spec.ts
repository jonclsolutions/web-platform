/**
 * @file helpdesk-public.service.spec.ts
 * @path src/app/apps/helpdesk/public/helpdesk-public.service.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the public API of the Helpdesk and its routes: the installation without
 *   the application, the entry, the body of a report, the keys of the refusals.
 * @dependencies src/testing/public-test-helpers.ts.
 */

import { TestBed } from '@angular/core/testing';
import { Observable, firstValueFrom, of, throwError } from 'rxjs';

import { HelpdeskPublicService, emptyDraft, helpdeskErrorKey } from './helpdesk-public.service';
import { HELPDESK_PUBLIC_ROUTES, helpdeskInstalledGuard } from './helpdesk-public.routes';
import { PublicPageContext, createPublicPageContext } from '../../../../testing/public-test-helpers';
import { SEO_NOINDEX_DATA } from '../../../shared/utils/seo-route-data';

describe('HelpdeskPublicService', () => {
  let ctx: PublicPageContext;
  let service: HelpdeskPublicService;

  beforeEach(() => {
    ctx = createPublicPageContext();
    TestBed.configureTestingModule({ providers: ctx.providers });
    service = TestBed.inject(HelpdeskPublicService);
  });

  /**
   * @description The routes match only where the API has the application; asked once.
   * @input Status 404; a fresh service with 200; with 500.
   * @output false (one request for two questions); true; true.
   */
  it('matches the routes only where the application is on', async () => {
    const guard = () => firstValueFrom(TestBed.runInInjectionContext(() => helpdeskInstalledGuard({} as any, [])) as Observable<boolean>);
    ctx.publicData.get.and.returnValue(throwError(() => ({ status: 404 })));
    expect([await guard(), await guard()]).toEqual([false, false]);
    expect(ctx.publicData.get).toHaveBeenCalledTimes(1);
    for (const answer of [of({ is_active: true }), throwError(() => ({ status: 500 }))]) {
      (service as any).installed$ = null;
      ctx.publicData.get.and.returnValue(answer as any);
      expect(await guard()).toBeTrue();
    }
    const [route] = HELPDESK_PUBLIC_ROUTES;
    expect(route.canMatch).toEqual([helpdeskInstalledGuard]);
    expect(route.data?.[SEO_NOINDEX_DATA]).toBeTrue();
    expect(route.children!.map(child => child.path)).toEqual(['', 'privacy-policy', '**']);
  });

  /**
   * @description No entry (401) is null, another failure an error.
   * @input 401; 500.
   * @output null; the error.
   */
  it('reads the entry', async () => {
    ctx.publicData.get.and.returnValue(throwError(() => ({ status: 401 })));
    expect(await firstValueFrom(service.session())).toBeNull();
    ctx.publicData.get.and.returnValue(throwError(() => ({ status: 500 })));
    await expectAsync(firstValueFrom(service.session())).toBeRejected();
  });

  /**
   * @description The body of a report: the filled values only, trimmed, the language, the files.
   * @input A draft with spaces, an empty place, a general question, one file.
   * @output type, description, name, lang, attachments[]; no project, impact, place.
   */
  it('sends a report', () => {
    ctx.publicData.post.and.returnValue(of({ number: 'HD-1' }) as any);
    service.send({ ...emptyDraft(), project: '', type: 'question', description: ' Kolik to stojí? ', name: ' Petr ', place: '  ' }, [new File(['x'], 'a.png')]).subscribe();
    const [path, body] = ctx.publicData.post.calls.mostRecent().args as [string, FormData];
    expect(path).toBe('helpdesk/public/tickets');
    expect([...new Set([...(body as any).keys()])]).toEqual(['type', 'description', 'name', 'lang', 'attachments[]']);
    expect([body.get('description'), body.get('name'), body.get('lang')]).toEqual(['Kolik to stojí?', 'Petr', 'cz']);
  });

  /**
   * @description Every refusal has its text.
   * @input The refusals of the API and of the captcha.
   * @output Their keys.
   */
  it('names the refusals', () => {
    const of422 = (field: string) => ({ status: 422, error: { errors: { [field]: ['x'] } } });
    expect([
      { name: 'CaptchaUnavailableError' }, { status: 422, error: { captcha_required: true } }, { status: 422, error: { error_code: 'CODE_UNKNOWN' } },
      { status: 422, error: { error_code: 'LINK_INVALID' } }, { status: 0 }, { status: 401 }, { status: 413 }, { status: 429 }, of422('attachments.0'), of422('email'), of422('type'), { status: 500 },
    ].map(helpdeskErrorKey)).toEqual(['captcha', 'captcha', 'code', 'link', 'network', 'expired', 'too_large', 'too_many_requests', 'attachments', 'email', 'check_fields', 'generic']);
  });
});
