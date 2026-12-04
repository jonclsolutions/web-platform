/**
 * @file portal-login.component.spec.ts
 * @path src/app/apps/project-portal/public/portal-login/portal-login.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of PortalLoginComponent: the shared sign-in layout (tagline of the
 *   company or the portal text, language switcher of the portal texts, card), the sign-in with a
 *   password, the e-mailed code, the error of a wrong password, a failed server told apart from a
 *   wrong entry (VP-18) and the result of the confirmation link of a new e-mail (VP-09).
 * @dependencies portal.testing.ts (setUpPortal: PublicDataService and localization stubs, Router
 *   spy); ActivatedRoute stub with the token.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap } from '@angular/router';

import { PortalLoginComponent } from './portal-login.component';
import { PortalTestContext, failWith, setUpPortal } from '../portal.testing';
import { ProjectPortalLocalizationService } from '../project-portal-localization.service';

describe('PortalLoginComponent', () => {
  let ctx: PortalTestContext;
  let fixture: ComponentFixture<PortalLoginComponent>;
  let component: PortalLoginComponent;
  const el = () => fixture.nativeElement as HTMLElement;

  /** Creates the login of project 'tok' with the query of the address. */
  function create(query: Record<string, string> = {}): void {
    ctx = setUpPortal({
      imports: [PortalLoginComponent],
      start: false,
      providers: [{ provide: ActivatedRoute, useValue: { snapshot: { paramMap: convertToParamMap({ token: 'tok' }), queryParamMap: convertToParamMap(query) } } }],
    });
    fixture = TestBed.createComponent(PortalLoginComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  }

  beforeEach(() => create());

  /**
   * @description The page uses the shared layout: tagline of the portal texts, the switcher with
   *   the portal languages (choosing one switches the portal texts), the form in the card.
   * @input Render; choose 'en' in the switcher.
   * @output .auth-hero-title 'login_hero_title'; meta robots 'noindex, nofollow' (VP-08); 2
   *   languages, current cz; form.auth-form inside
   *   .auth-card with the title 'login_title'; setLanguage('en').
   */
  it('renders the sign-in in the shared layout', () => {
    expect(el().querySelector('.auth-hero-title')!.textContent).toBe('login_hero_title');
    expect(document.querySelector('meta[name="robots"]')!.getAttribute('content')).toBe('noindex, nofollow');
    expect(component.languages.map(l => l.code)).toEqual(['cz', 'en']);
    expect(el().querySelector('.lang-trigger-code')!.textContent).toBe('CZ');
    expect(el().querySelector('.auth-card form.auth-form .card-title')!.textContent).toBe('login_title');

    component.selectLanguage('en');
    expect(TestBed.inject(ProjectPortalLocalizationService).setLanguage).toHaveBeenCalledWith('en');
  });

  /**
   * @description A password sign-in posts the credentials and opens the portal; a wrong password
   *   shows the error in the card.
   * @input jana / pw → ok; then → 401.
   * @output POST projects/public/tok/login {username, password}; navigate(['/projects', 'tok']);
   *   then .error-message 'error_invalid_login'.
   */
  it('signs in with a password', () => {
    component.loginUsername = 'jana';
    component.loginPassword = 'pw';
    component.login();
    expect(ctx.post).toHaveBeenCalledWith('projects/public/tok/login', { username: 'jana', password: 'pw' });
    expect(ctx.navigate).toHaveBeenCalledWith(['/projects', 'tok'], jasmine.objectContaining({ replaceUrl: true }));

    ctx.replies['/tok/login'] = failWith(401);
    component.login();
    fixture.detectChanges();
    expect(el().querySelector('.error-message')!.textContent).toBe('error_invalid_login');
  });

  /**
   * @description The code mode: the code is requested (neutral info), the code field appears and
   *   the code signs in.
   * @input mode code; identifier jana; request; code 123456; sign in.
   * @output POST …/login/code-request; .info-message 'login_code_sent'; .otp-input shown; POST
   *   …/login/code {identifier, code}; navigate to the portal.
   */
  it('signs in with an e-mailed code', () => {
    component.setLoginMode('code');
    component.loginUsername = 'jana';
    component.requestCode();
    fixture.detectChanges();
    expect(ctx.post).toHaveBeenCalledWith('projects/public/tok/login/code-request', { identifier: 'jana' });
    expect(el().querySelector('.info-message')!.textContent).toBe('login_code_sent');
    expect(el().querySelector('input.otp-input')).not.toBeNull();

    component.loginCode = '123 456';
    component.loginWithCode();
    expect(ctx.post).toHaveBeenCalledWith('projects/public/tok/login/code', { identifier: 'jana', code: '123456' });
    expect(ctx.navigate).toHaveBeenCalledWith(['/projects', 'tok'], jasmine.anything());
  });

  /**
   * @description The tagline is the company's (brand tagline in the language of the page, the
   *   general one without a translation); the portal text only when the company has none.
   * @input Configuration with brand_tagline_i18n {cz} + brand_tagline; language cz, then en; then
   *   only a blank tagline.
   * @output 'Firma CZ'; 'Firm'; 'login_hero_title'.
   */
  it('shows the tagline of the company', () => {
    ctx.siteSettings$.next({ settings: { brand_tagline: 'Firm', brand_tagline_i18n: { cz: 'Firma CZ' } } });
    fixture.detectChanges();
    expect(el().querySelector('.auth-hero-title')!.textContent).toBe('Firma CZ');
    ctx.language$.next('en');
    expect(component.tagline).toBe('Firm');
    ctx.siteSettings$.next({ settings: { brand_tagline: '  ' } });
    expect(component.tagline).toBe('login_hero_title');
  });

  /**
   * @description A failed server (5xx) or no connection (status 0) is not reported as a wrong
   *   entry (VP-18); 429 of a locked login name says to wait (VP-14) - for the password, the code
   *   request and the code.
   * @input login → 500, 0, 429; code request → 503, 500 with 404 kept; code → 502, 400.
   * @output 'error_server' ×2, 'error_too_many_attempts'; 'error_server'; 'error_server',
   *   'error_code_invalid'.
   */
  it('tells a failed server apart from a wrong entry', () => {
    component.loginUsername = 'jana';
    component.loginPassword = 'pw';
    for (const [status, key] of [[500, 'error_server'], [0, 'error_server'], [429, 'error_too_many_attempts']] as const) {
      ctx.replies['/tok/login'] = failWith(status);
      component.login();
      expect(component.loginError).withContext(String(status)).toBe(key);
    }

    component.setLoginMode('code');
    component.loginUsername = 'jana';
    ctx.replies['/login/code-request'] = failWith(503);
    component.requestCode();
    expect(component.loginError).toBe('error_server');
    ctx.replies['/login/code-request'] = failWith(404);
    component.requestCode();
    expect(component.loginError).toBe('error_project_not_found');

    component.loginCode = '123456';
    ctx.replies['/login/code'] = failWith(502);
    component.loginWithCode();
    expect(component.loginError).toBe('error_server');
    ctx.replies['/login/code'] = failWith(400);
    component.loginWithCode();
    expect(component.loginError).toBe('error_code_invalid');
  });

  /**
   * @description The confirmation link of a new e-mail returns to the login with its result:
   *   `?email=confirmed` shows the info, `?email=invalid` the error; another value shows nothing.
   * @input Query email=confirmed; email=invalid; email=other.
   * @output .info-message 'login_email_confirmed'; .error-message 'login_email_link_invalid';
   *   no info / error.
   */
  it('shows the result of the e-mail confirmation link', () => {
    TestBed.resetTestingModule();
    create({ email: 'confirmed' });
    expect(el().querySelector('.info-message')!.textContent).toBe('login_email_confirmed');
    TestBed.resetTestingModule();
    create({ email: 'invalid' });
    expect(el().querySelector('.error-message')!.textContent).toBe('login_email_link_invalid');
    TestBed.resetTestingModule();
    create({ email: 'other' });
    expect([component.loginInfo, component.loginError]).toEqual([null, null]);
  });

  /**
   * @description A session ended by the supplier (instant updates) opens the login with
   *   `?ended=1`: the page says why (audit R-08); another value says nothing.
   * @input Query ended=1; ended=0.
   * @output .info-message 'login_session_ended'; no info.
   */
  it('says why the login opened after an ended session', () => {
    TestBed.resetTestingModule();
    create({ ended: '1' });
    expect(el().querySelector('.info-message')!.textContent).toBe('login_session_ended');
    TestBed.resetTestingModule();
    create({ ended: '0' });
    expect(component.loginInfo).toBeNull();
  });
});
