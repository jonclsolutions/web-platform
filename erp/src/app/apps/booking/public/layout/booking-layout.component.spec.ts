/**
 * @file booking-layout.component.spec.ts
 * @path src/app/apps/booking/public/layout/booking-layout.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of BookingLayoutComponent: header with the logo and the contacts, the page
 *   outlet, footer in the look of the public website (large logo, operator with the tagline, the
 *   social networks and IČO / DIČ, links of the reservations, contacts with the address; bottom bar
 *   with the language switcher, the copyright of the year and the privacy policy); the head tags
 *   started once; no cookie bar; nothing empty without the texts and the company data.
 * @dependencies createPublicPageContext (area booking); SeoService spied.
 */

import { TestBed } from '@angular/core/testing';
import { of, throwError } from 'rxjs';
import { BookingLayoutComponent } from './booking-layout.component';
import { createPublicPageContext, textOf } from '../../../../../testing/public-test-helpers';
import { SeoService } from '../../../../shared/services/seo.service';
import { BOOKING_PUBLIC_AREA } from '../booking-public.routes';

describe('BookingLayoutComponent', () => {
  const TEXTS = {
    header: { title: 'Rezervace', logo_alt: 'Logo firmy', home_aria: 'Přehled' },
    footer: {
      contact_header: 'Kontakt', links_header: 'Rezervace', all_link: 'Všechny rezervace', ico_label: 'IČO',
      dic_label: 'DIČ', privacy_link: 'Ochrana údajů', language_label: 'Jazyk', copyright_text: '© {year} Firma',
    },
  };
  const SETTINGS = {
    settings: {
      logo_path: 'logo.svg', company_name: 'Firma s.r.o.', address: 'Ulice 1, Praha', ico: '123', dic: 'CZ123',
      contact_email: 'info@firma.cz', contact_phone: '+420 777 123 456', brand_tagline_i18n: { cz: 'Slogan firmy' },
    },
    social_links: [{ id: 1, name: 'LinkedIn', url: 'https://linkedin.com/x', icon_path: 'icons/in.svg' }],
  };

  /**
   * @description With the texts and the company data: logo, title, contacts with a tel: link
   *   without spaces; the footer like the public website - large logo, company with the tagline,
   *   the social network, IČO / DIČ, the link of all reservations, contacts with the address, the
   *   copyright of this year and the privacy link (once - in the bottom bar); the module
   *   `booking` and the head tags started once; no cookie bar.
   * @input Texts header / footer, full company profile with one social network.
   * @output img /storage/logo.svg, 'Rezervace', tel:+420777123456; .bf-logo-img; 'Firma s.r.o.',
   *   'Slogan firmy', the LinkedIn link, 'IČO123', 'DIČ', link /booking, 'Ulice 1, Praha',
   *   '© <year> Firma'; one privacy link, on a new tab (_blank, noopener), the logo not lazy;
   *   setModule('booking'); init ×1.
   */
  it('renders the header and the footer of the public website', () => {
    const ctx = createPublicPageContext({ translations: TEXTS, settings: SETTINGS, area: BOOKING_PUBLIC_AREA });
    TestBed.configureTestingModule({ imports: [BookingLayoutComponent], providers: ctx.providers });
    const init = spyOn(TestBed.inject(SeoService), 'init');
    const fixture = TestBed.createComponent(BookingLayoutComponent);
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;

    expect(ctx.localization.setModule).toHaveBeenCalledWith('booking');
    expect(init).toHaveBeenCalledTimes(1);
    expect(el.querySelector<HTMLImageElement>('.bk-logo')!.getAttribute('src')).toBe('/storage/logo.svg');
    expect(el.querySelector('.bk-logo')!.getAttribute('alt')).toBe('Logo firmy');
    expect(textOf(el, '.bk-brand-title')).toBe('Rezervace');
    expect(el.querySelector('.bk-header-contact a[href="tel:+420777123456"]')).not.toBeNull();
    expect(el.querySelector('.bk-header-contact a[href="mailto:info@firma.cz"]')).not.toBeNull();
    expect(el.querySelector('router-outlet')).not.toBeNull();

    expect(el.querySelector('.bf-logo-img')!.getAttribute('src')).toBe('assets/images/logos/logo_big.svg');
    expect(textOf(el, '.bf-brand-name')).toBe('Firma s.r.o.');
    expect(textOf(el, '.bf-tagline')).toBe('Slogan firmy');
    expect(el.querySelector('.bf-social-link')!.getAttribute('href')).toBe('https://linkedin.com/x');
    expect(textOf(el, '.bf-meta')).toContain('IČO123');
    expect(textOf(el, '.bf-meta')).toContain('DIČCZ123');
    const headings = Array.from(el.querySelectorAll('.bf-heading')).map(h => h.textContent!.trim());
    expect(headings).toEqual(['Rezervace', 'Kontakt']);
    const links = Array.from(el.querySelectorAll('.bf-col a.bf-link')).map(a => a.getAttribute('href'));
    expect(links).toContain('/booking');
    expect(links).toContain('mailto:info@firma.cz');
    expect(links).toContain('tel:+420777123456');
    expect(textOf(el, '.bf-address')).toBe('Ulice 1, Praha');
    expect(textOf(el, '.bf-copy')).toBe(`© ${new Date().getFullYear()} Firma`);
    expect(el.querySelector('.bf-bottom-link')!.getAttribute('href')).toContain('/booking/privacy-policy');
    const privacy = Array.from(el.querySelectorAll<HTMLAnchorElement>('a[href*="privacy-policy"]'));
    expect(privacy.length).toBe(1);
    expect(el.querySelector('.bf-logo-img')!.getAttribute('loading')).toBeNull();
    expect(privacy.every(a => a.target === '_blank' && a.rel === 'noopener')).toBeTrue();
    expect(el.querySelector('app-footer-language-switcher')).not.toBeNull();
    expect(el.querySelector('app-language-suggestion')).not.toBeNull();
    expect(el.querySelector('app-cookie-consent')).toBeNull();
    expect(ctx.publicData.get).toHaveBeenCalledWith('booking/public/status');
  });

  /**
   * @description The copyright line switched off on Texty rezervací is left out; an error of the
   *   status keeps it.
   * @input status show_footer_copyright false; then an error of the status.
   * @output no .bf-copy and copyright ''; then '© <year> Firma'.
   */
  it('leaves out the copyright switched off on the texts page', () => {
    let ctx = createPublicPageContext({ translations: TEXTS, settings: SETTINGS, area: BOOKING_PUBLIC_AREA });
    ctx.publicData.get.and.returnValue(of({ is_booking_active: true, show_footer_copyright: false }));
    TestBed.configureTestingModule({ imports: [BookingLayoutComponent], providers: ctx.providers });
    spyOn(TestBed.inject(SeoService), 'init');
    let fixture = TestBed.createComponent(BookingLayoutComponent);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.bf-copy')).toBeNull();
    expect(fixture.componentInstance.copyright).toBe('');
    fixture.destroy();
    TestBed.resetTestingModule();

    ctx = createPublicPageContext({ translations: TEXTS, settings: SETTINGS, area: BOOKING_PUBLIC_AREA });
    ctx.publicData.get.and.returnValue(throwError(() => new Error('down')));
    TestBed.configureTestingModule({ imports: [BookingLayoutComponent], providers: ctx.providers });
    spyOn(TestBed.inject(SeoService), 'init');
    fixture = TestBed.createComponent(BookingLayoutComponent);
    fixture.detectChanges();
    expect(textOf(fixture.nativeElement, '.bf-copy')).toBe(`© ${new Date().getFullYear()} Firma`);
  });

  /**
   * @description Without the company data and the texts: no logo, no title, no contacts, no
   *   company block, no social networks, no identification, no copyright line, no tagline, no
   *   column heading (no lonely divider line).
   * @input Texts without `footer` and without the title, empty company profile.
   * @output No .bk-logo, .bk-brand-title, .bk-header-contact, .bf-brand-name, .bf-tagline,
   *   .bf-social, .bf-meta, .bf-contact-item, .bf-copy, .bf-heading; copyright '' and tagline ''.
   */
  it('leaves out what is not filled in', () => {
    const ctx = createPublicPageContext({ translations: { header: {} }, settings: { settings: {}, social_links: [] }, area: BOOKING_PUBLIC_AREA });
    TestBed.configureTestingModule({ imports: [BookingLayoutComponent], providers: ctx.providers });
    spyOn(TestBed.inject(SeoService), 'init');
    const fixture = TestBed.createComponent(BookingLayoutComponent);
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;

    for (const selector of ['.bk-logo', '.bk-brand-title', '.bk-header-contact', '.bf-brand-name', '.bf-tagline', '.bf-social', '.bf-meta', '.bf-contact-item', '.bf-copy', '.bf-heading']) {
      expect(el.querySelector(selector)).withContext(selector).toBeNull();
    }
    expect(fixture.componentInstance.copyright).toBe('');
    expect(fixture.componentInstance.tagline).toBe('');
  });

  /**
   * @description Only the IČO and only the e-mail: the DIČ row and the phone row are left out.
   * @input Company with ico and contact_email only.
   * @output One .bf-meta-item; one .bf-contact-item (mailto).
   */
  it('shows only the filled identification and contacts', () => {
    const ctx = createPublicPageContext({ translations: TEXTS, settings: { settings: { ico: '123', contact_email: 'a@b.cz' }, social_links: [] }, area: BOOKING_PUBLIC_AREA });
    TestBed.configureTestingModule({ imports: [BookingLayoutComponent], providers: ctx.providers });
    spyOn(TestBed.inject(SeoService), 'init');
    const fixture = TestBed.createComponent(BookingLayoutComponent);
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;

    expect(el.querySelectorAll('.bf-meta-item').length).toBe(1);
    expect(el.querySelectorAll('.bf-contact-item').length).toBe(1);
    expect(el.querySelector('.bf-contact-item a')!.getAttribute('href')).toBe('mailto:a@b.cz');
  });
});
