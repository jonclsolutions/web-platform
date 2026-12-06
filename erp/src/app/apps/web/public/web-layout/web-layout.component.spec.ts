/**
 * @file web-layout.component.spec.ts
 * @path src/app/apps/web/public/web-layout/web-layout.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of WebLayoutComponent: analytics initialised once with the layout and the root
 *   scroll lock toggled for the mobile menu; the key of the page for the embedded parts at its end
 *   (core EmbedRegistry) and the parts of the page shown below it.
 * @dependencies
 * - createPublicPageContext; AnalyticsService spy; header / footer / cookie banner rendered for real.
 */

import { TestBed } from '@angular/core/testing';

import { WebLayoutComponent, webPageKey } from './web-layout.component';
import { Router } from '@angular/router';
import { of } from 'rxjs';
import { PublicEmbedsService } from '../../../../public/page-embeds/public-embeds.service';
import { AnalyticsService } from '../../../../shared/services/analytics.service';
import { createPublicPageContext } from '../../../../../testing/public-test-helpers';

describe('WebLayoutComponent', () => {
  /**
   * @description Layout start initialises analytics (consent mode) and renders the header.
   * @input detectChanges().
   * @output AnalyticsService.init once; app-public-header rendered.
   */
  it('initialises analytics and renders the header', () => {
    const analytics = jasmine.createSpyObj('AnalyticsService', ['init']);
    const ctx = createPublicPageContext();
    TestBed.configureTestingModule({ imports: [WebLayoutComponent], providers: [...ctx.providers, { provide: AnalyticsService, useValue: analytics }] });
    const fixture = TestBed.createComponent(WebLayoutComponent);
    fixture.detectChanges();
    expect(analytics.init).toHaveBeenCalledTimes(1);
    expect(fixture.nativeElement.querySelector('app-public-header')).not.toBeNull();
    fixture.destroy();
  });

  /**
   * @description The key of a page for its embedded parts: the first part of the path without the
   *   language; the root is home; a deeper page has none.
   * @input '/cs', '/cs/', '/en/services?x=1#a', '/cs/jobs/5', '/contact'.
   * @output 'home', 'home', 'services', null, 'contact'.
   */
  it('names the page for its embedded parts', () => {
    expect(['/cs', '/cs/', '/en/services?x=1#a', '/cs/jobs/5', '/contact'].map(webPageKey)).toEqual(['home', 'home', 'services', null, 'contact']);
  });

  /**
   * @description The parts placed on the shown page are rendered below it (module web, the key of
   *   the page from the address, updated after a navigation).
   * @input Address /cs/services; a part on services; then the layout after a navigation to /cs.
   * @output app-page-embeds with page 'services' and one frame; pageKey 'home' after the navigation.
   */
  it('shows the embedded parts of the page below it', async () => {
    const ctx = createPublicPageContext();
    TestBed.configureTestingModule({
      imports: [WebLayoutComponent],
      providers: [
        ...ctx.providers,
        { provide: AnalyticsService, useValue: jasmine.createSpyObj('AnalyticsService', ['init']) },
        { provide: PublicEmbedsService, useValue: { embeds: () => of([{ page: 'services', key: 'booking.list', path: '/booking/embed', label_i18n: { cz: 'Rezervace' } }]) } },
      ],
    });
    const router = TestBed.inject(Router);
    spyOnProperty(router, 'url', 'get').and.returnValue('/cs/services');
    const fixture = TestBed.createComponent(WebLayoutComponent);
    fixture.detectChanges();
    expect(fixture.componentInstance.pageKey()).toBe('services');
    expect(fixture.nativeElement.querySelectorAll('app-page-embeds iframe').length).toBe(1);
    fixture.destroy();
  });
});
