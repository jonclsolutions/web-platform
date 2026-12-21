/**
 * @file about-us.component.spec.ts
 * @path src/app/apps/web/public/about-us/about-us.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of AboutUsComponent: nothing before the texts, then every section of the
 *   `about_us` section in its order (story, figures, service rows, client groups, milestones, CTA), the
 *   pictures of the media slots about.story / about.service_1-3 with their yellow defaults, figures readable once for
 *   screen readers.
 * @dependencies
 * - createPublicPageContext, MEDIA_SLOT_ATTRIBUTE.
 */

import { TestBed } from '@angular/core/testing';

import { AboutUsComponent } from './about-us.component';
import { createPublicPageContext } from '../../../../../testing/public-test-helpers';
import { MEDIA_SLOT_ATTRIBUTE } from '../../../../public/media/media.models';

/** @description A complete `about_us` section (short texts). */
const ABOUT_US = {
  header: 'About',
  hero_sub: 'Software company',
  story: { heading: 'Story heading', p1: 'Story one', p2: 'Story two' },
  stats: { heading: 'In numbers', s1: { num: '4', label: 'years' }, s2: { num: '3', label: 'projects' }, s3: { num: '6', label: 'apps' } },
  services: {
    heading: 'What we do', sub: 'Three areas',
    c1: { title: 'Build', text: 'Build text' }, c2: { title: 'Audit', text: 'Audit text' }, c3: { title: 'Optimise', text: 'Optimise text' },
  },
  approach: {
    heading: 'How we work', sub: 'Principles',
    a1: { title: 'Clear', text: 't1', chip_1: 'Idea', chip_2: 'Web' }, a2: { title: 'Secure', text: 't2', chip_1: 'Routine' },
    a3: { title: 'Lasting', text: 't3' }, a4: { title: 'Care', text: 't4', chip_1: 'Audit', chip_2: 'Better' },
  },
  milestones: {
    heading: 'Journey',
    m1: { year: '2022', title: 'Founded', text: 'x' }, m2: { year: '2023', title: 'First delivery', text: 'x' },
    m3: { year: '2025', title: 'Website', text: 'x' }, m4: { year: 'Today', title: 'Own systems', text: 'x' },
  },
  cta: { ref_text: 'See projects', ref_btn: 'References', contact_text: 'Ready?', contact_btn: 'Contact us' },
};

describe('AboutUsComponent', () => {
  /** @description Creates the page with the public page context. */
  function create() {
    const ctx = createPublicPageContext();
    TestBed.configureTestingModule({ imports: [AboutUsComponent], providers: ctx.providers });
    const fixture = TestBed.createComponent(AboutUsComponent);
    fixture.detectChanges();
    return { ctx, fixture, root: fixture.nativeElement as HTMLElement };
  }

  /**
   * @description Nothing before the texts; then every section with its texts in order.
   * @input No translations; then the complete about_us section.
   * @output Empty page; hero, story, 3 figures, 3 service rows (picture left / right / left, no link to /services), 4 numbered
   *   client groups in the bento (with their chips), 4 milestones on the growth curve (the last one
   *   "now"), CTA links to /references and /contact.
   */
  it('renders every section of the page from the texts', () => {
    const { ctx, fixture, root } = create();
    expect(root.textContent).not.toContain('About');

    ctx.setTranslations({ about_us: ABOUT_US });
    fixture.detectChanges();
    const text = root.textContent ?? '';
    for (const expected of ['Software company', 'Story heading', 'Story one', 'Story two', 'Three areas', 'Principles', 'See projects', 'Contact us']) {
      expect(text).toContain(expected);
    }

    const titles = (selector: string) => Array.from(root.querySelectorAll(selector)).map(el => el.textContent?.trim());
    expect(titles('.about-stat-label')).toEqual(['years', 'projects', 'apps']);
    expect(titles('.about-service-title')).toEqual(['Build', 'Audit', 'Optimise']);
    expect(titles('.about-service-desc')).toEqual(['Build text', 'Audit text', 'Optimise text']);
    const rows = Array.from(root.querySelectorAll('.about-service-row'));
    expect(rows.map(row => row.classList.contains('about-service-row--reverse'))).toEqual([true, false, true]);
    expect(titles('.bento-index')).toEqual(['01', '02', '03', '04']);
    expect(titles('.bento-title')).toEqual(['Clear', 'Secure', 'Lasting', 'Care']);
    expect(titles('.bento-chip')).toEqual(['Idea', 'Web', 'Routine', 'Audit', 'Better']);
    expect(titles('.growth-year')).toEqual(['2022', '2023', '2025', 'Today']);
    expect(root.querySelectorAll('.growth-item--now').length).toBe(1);
    expect(root.querySelector('.growth-item--now .growth-title')?.textContent).toContain('Own systems');

    const links = Array.from(root.querySelectorAll('a')).map(a => a.getAttribute('href') ?? '');
    expect(links.some(href => href.endsWith('/services'))).toBeFalse();
    expect(links.some(href => href.endsWith('/references'))).toBeTrue();
    expect(links.some(href => href.endsWith('/contact'))).toBeTrue();
  });

  /**
   * @description The pictures are the media slots about.story and about.service_1-3 with the yellow
   *   placeholders by default;
   *   the figures show the final value, hidden from screen readers, which read the whole figure once.
   * @input The complete about_us section.
   * @output img with the slot marker and src about-story.svg, empty alt; 3 service pictures
   *   web:about.service_1-3 with about-service.svg; numbers 4 / 3 / 6 with
   *   aria-hidden; screen-reader texts "4 years" …; the figures have a hidden heading.
   */
  it('shows the pictures of the media slots and accessible figures', () => {
    const { ctx, fixture, root } = create();
    ctx.setTranslations({ about_us: ABOUT_US });
    fixture.detectChanges();
    TestBed.tick(); // the slot marker is written after the render (afterRenderEffect)

    const img = root.querySelector('.about-story-media img') as HTMLImageElement;
    expect(img.getAttribute('src')).toBe('assets/images/about/about-story.svg');
    expect(img.getAttribute('alt')).toBe('');
    expect(img.getAttribute(MEDIA_SLOT_ATTRIBUTE)).toBe('web:about.story');
    const services = Array.from(root.querySelectorAll('.about-service-media img'));
    expect(services.map(el => el.getAttribute(MEDIA_SLOT_ATTRIBUTE))).toEqual(['web:about.service_1', 'web:about.service_2', 'web:about.service_3']);
    expect(services.map(el => el.getAttribute('src'))).toEqual([1, 2, 3].map(n => `assets/images/about/about-service-${n}.svg`));
    expect(services.every(el => el.getAttribute('alt') === '')).toBeTrue();

    const nums = Array.from(root.querySelectorAll('.about-stat-num'));
    expect(nums.map(n => n.textContent)).toEqual(['4', '3', '6']);
    expect(nums.every(n => n.getAttribute('aria-hidden') === 'true')).toBeTrue();
    const spoken = Array.from(root.querySelectorAll('.about-stat .about-sr-only')).map(el => el.textContent?.trim());
    expect(spoken).toEqual(['4 years', '3 projects', '6 apps']);
    expect(root.querySelector('#about-stats-heading')?.textContent).toBe('In numbers');
  });
});
