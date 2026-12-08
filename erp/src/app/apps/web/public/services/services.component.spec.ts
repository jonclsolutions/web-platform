/**
 * @file services.component.spec.ts
 * @path src/app/apps/web/public/services/services.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ServicesComponent: feature cards built from the translations, the pricing
 *   matrix (packages, features, cell types), tooltips and the workflow steps (one list with lines); the images of the
 *   media slots (default kept, an uploaded image shown).
 * @dependencies
 * - createPublicPageContext, PublicMediaService (override).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';

import { ServicesComponent } from './services.component';
import { PublicPageContext, createPublicPageContext } from '../../../../../testing/public-test-helpers';
import { PublicMediaService } from '../../../../public/media/public-media.service';
import { environment } from '../../../../../environments/environment';

describe('ServicesComponent', () => {
  let ctx: PublicPageContext;
  let fixture: ComponentFixture<ServicesComponent>;
  const services = {
    cards: { custom_title: 'Custom', custom_text: 'Built for you', support_title: 'Support' },
    pricing: {
      note: 'Prices without VAT',
      packages: [{ id: 'basic', name: 'Basic' }, { id: 'pro', name: 'Pro', highlight: true, description: 'Most used' }],
      features: [{ key: 'seo', label: 'SEO', tooltip: 'Search engines', values: { basic: false, pro: true } }, { key: 'pages', label: 'Pages', values: { basic: '5', pro: null } }]
    },
    colab: { item_1: 'Call', item_2: 'Offer' }
  };

  beforeEach(() => {
    ctx = createPublicPageContext({ translations: { services } });
    TestBed.configureTestingModule({ imports: [ServicesComponent], providers: ctx.providers });
    fixture = TestBed.createComponent(ServicesComponent);
    fixture.detectChanges();
  });

  /**
   * @description Eight cards in a fixed order with translated title / text ('' when missing);
   *   pricing and workflow rendered.
   * @input Translations above.
   * @output keys custom … support; 'Custom' / 'Built for you'; missing texts ''; 'Most used', 'Call' rendered.
   */
  it('builds the feature cards and renders pricing', () => {
    const page = fixture.componentInstance;
    expect(page.featureCards.map(c => c.key)).toEqual(['custom', 'auth', 'seo', 'hosting', 'integrations', 'security', 'admin', 'support']);
    expect([page.featureCards[0].title, page.featureCards[0].text]).toEqual(['Custom', 'Built for you']);
    expect([page.featureCards[1].title, page.featureCards[1].text]).toEqual(['', '']);
    expect(page.pricingPackages.length).toBe(2);
    expect(page.pricingFeatures.length).toBe(2);
    expect(page.workflowSteps.slice(0, 3)).toEqual(['Call', 'Offer', undefined]);
    const text = fixture.nativeElement.textContent;
    expect(text).toContain('Most used');
    expect(text).toContain('Prices without VAT');
  });

  /**
   * @description The cooperation steps are one list for every width: 8 steps with an icon, the
   *   number 01-08 and a line to the next step (none after the last one).
   * @input Translations above (item_1 'Call', item_2 'Offer', the rest missing).
   * @output 8 li.wf-step with an svg; numbers 01 … 08; 7 horizontal and 7 vertical lines; no
   *   former desktop / mobile copy.
   */
  it('renders the cooperation steps once with lines between them', () => {
    const root = fixture.nativeElement as HTMLElement;
    const steps = root.querySelectorAll('ol.wf-track > li.wf-step');
    expect(steps.length).toBe(8);
    expect(root.querySelectorAll('.wf-node svg').length).toBe(8);
    expect(Array.from(root.querySelectorAll('.wf-num')).map(n => n.textContent)).toEqual(['01', '02', '03', '04', '05', '06', '07', '08']);
    expect(root.querySelectorAll('.wf-line--x').length).toBe(7);
    expect(root.querySelectorAll('.wf-line--y').length).toBe(7);
    expect(steps[7].querySelector('.wf-line')).toBeNull();
    expect(root.querySelector('.wf-desktop, .wf-mobile')).toBeNull();
  });

  /**
   * @description Cell types: true → yes, false / null / undefined → no, text → text; tooltip
   *   toggles per row; without translations pricing is empty.
   * @input featureCellType(true/false/null/undefined/'5'); toggleTooltip('seo') ×2 and 'pages'; t null.
   * @output yes, no, no, no, text; 'seo' → null → 'pages'; [] / [].
   */
  it('classifies pricing cells and toggles tooltips', () => {
    const page = fixture.componentInstance;
    expect([true, false, null, undefined, '5'].map(v => page.featureCellType(v))).toEqual(['yes', 'no', 'no', 'no', 'text']);
    page.toggleTooltip('seo');
    expect(page.activeTooltipKey).toBe('seo');
    page.toggleTooltip('seo');
    expect(page.activeTooltipKey).toBeNull();
    page.toggleTooltip('pages');
    expect(page.activeTooltipKey).toBe('pages');

    page.t = null;
    expect(page.pricingPackages).toEqual([]);
    expect(page.pricingFeatures).toEqual([]);
  });

  /**
   * @description The main image and the 4 card images are media slots of the 'web' module: the
   *   default files stay without an upload, an uploaded card image replaces its src.
   * @input render; override services.card_2.
   * @output 5 marked slots; card 2 src from the storage; card 1 keeps its default asset.
   */
  it('marks the images as media slots and shows an uploaded one', () => {
    const el: HTMLElement = fixture.nativeElement;
    const slots = () => Array.from(el.querySelectorAll('[data-jsw-media]')) as HTMLImageElement[];
    expect(slots().map(e => e.getAttribute('data-jsw-media')))
      .toEqual(['web:services.main', 'web:services.card_1', 'web:services.card_2', 'web:services.card_3', 'web:services.card_4']);
    const card1 = slots()[1].getAttribute('src');

    TestBed.inject(PublicMediaService).override('web', 'services.card_2',
      { type: 'image', path: 'media/web/card-2.webp', variants: [{ width: 600, path: 'media/web/card-2.webp' }], poster_path: null, width: 600, height: 540 });
    fixture.detectChanges();
    expect(slots()[2].getAttribute('src')).toBe(`${environment.public_storage_url}/media/web/card-2.webp`);
    expect(slots()[1].getAttribute('src')).toBe(card1);
  });
});
