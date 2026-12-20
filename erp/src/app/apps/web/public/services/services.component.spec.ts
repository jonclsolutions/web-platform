/**
 * @file services.component.spec.ts
 * @path src/app/apps/web/public/services/services.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ServicesComponent: the cooperation and the development steps built
 *   from the translations (cooperation first, hint between them), the pricing matrix (packages,
 *   features, cell types), tooltips; the images of the media slots (default kept, an uploaded image
 *   shown). The scroll scene itself: scroll-steps.component.spec.ts.
 * @dependencies
 * - createPublicPageContext, PublicMediaService (override), FakeWebMotion (motion test double).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';

import { STEP_KEYS, ServicesComponent } from './services.component';
import { WebMotionService } from '../motion/web-motion.service';
import { FakeWebMotion } from '../motion/motion.testing';
import { PublicPageContext, createPublicPageContext } from '../../../../../testing/public-test-helpers';
import { PublicMediaService } from '../../../../public/media/public-media.service';
import { environment } from '../../../../../environments/environment';

describe('ServicesComponent', () => {
  let ctx: PublicPageContext;
  let fixture: ComponentFixture<ServicesComponent>;
  const services = {
    steps: { lead: 'From the first talk', analysis_title: 'Analysis', analysis_text: 'We talk first', support_title: 'Support' },
    pricing: {
      note: 'Prices without VAT',
      packages: [{ id: 'basic', name: 'Basic' }, { id: 'pro', name: 'Pro', highlight: true, description: 'Most used' }],
      features: [{ key: 'seo', label: 'SEO', tooltip: 'Search engines', values: { basic: false, pro: true } }, { key: 'pages', label: 'Pages', values: { basic: '5', pro: null } }]
    },
    info_header_2: 'Development',
    colab: { colab_procces_header: 'Together', item_1: { header: 'Call', text: 'We talk' }, item_2: { header: 'Offer' }, next_hint: 'Development follows' }
  };

  let motion: FakeWebMotion;

  beforeEach(() => {
    ctx = createPublicPageContext({ translations: { services } });
    motion = new FakeWebMotion();
    TestBed.configureTestingModule({ imports: [ServicesComponent], providers: [...ctx.providers, { provide: WebMotionService, useValue: motion }] });
    fixture = TestBed.createComponent(ServicesComponent);
    fixture.detectChanges();
  });

  /**
   * @description Eight development steps in a fixed order with translated title / text ('' when
   *   missing), number, media slot and default illustration; the lead; pricing and workflow rendered.
   * @input Translations above.
   * @output keys analysis … support; '01' 'Analysis' / 'We talk first', slot services.step_1,
   *   assets/images/services/steps/step-1.svg; missing texts ''; 13 li.step (5 cooperation + 8);
   *   lead, 'Most used' rendered.
   */
  it('builds the development steps and renders pricing', () => {
    const page = fixture.componentInstance;
    expect(page.steps.map(st => st.key)).toEqual([...STEP_KEYS]);
    expect(page.steps[0]).toEqual({ key: 'analysis', number: '01', slot: 'services.step_1', image: 'assets/images/services/steps/step-1.svg', title: 'Analysis', text: 'We talk first' });
    expect([page.steps[1].title, page.steps[1].text]).toEqual(['', '']);
    expect(page.steps[7].number).toBe('08');
    expect(fixture.nativeElement.querySelectorAll('li.step').length).toBe(13);
    expect(fixture.nativeElement.textContent).toContain('From the first talk');
    expect(page.pricingPackages.length).toBe(2);
    expect(page.pricingFeatures.length).toBe(2);
    const text = fixture.nativeElement.textContent;
    expect(text).toContain('Most used');
    expect(text).toContain('Prices without VAT');
  });

  /**
   * @description The cooperation (chapter 01, 5 steps from t.colab, station to the development)
   *   comes before the development steps (chapter 02, connected to it); the former 8-step
   *   cooperation list is gone.
   * @input Translations above (item_1 'Call' / 'We talk', item_2 header only, next_hint).
   * @output cooperationSteps 01-05 with slots services.cooperation_1-5 and their illustrations;
   *   2 app-scroll-steps (5 and 8 li.step), the cooperation first; chips 01 / 02; the station
   *   'Development follows' only at the end of path 1; path 2 connected; no .wf-track.
   */
  it('renders the cooperation before the development steps', () => {
    const page = fixture.componentInstance;
    expect(page.cooperationSteps.map(st => st.number)).toEqual(['01', '02', '03', '04', '05']);
    expect(page.cooperationSteps[0]).toEqual({ key: 'cooperation_1', number: '01', slot: 'services.cooperation_1', image: 'assets/images/services/cooperation/step-1.svg', title: 'Call', text: 'We talk' });
    expect([page.cooperationSteps[1].title, page.cooperationSteps[1].text]).toEqual(['Offer', '']);
    const root = fixture.nativeElement as HTMLElement;
    const paths = root.querySelectorAll('app-scroll-steps');
    expect(paths.length).toBe(2);
    expect(paths[0].querySelectorAll('li.step').length).toBe(5);
    expect(paths[1].querySelectorAll('li.step').length).toBe(8);
    // headings as stations on the line: chapter 01 / 02; the station that leads on ends path 1
    expect(Array.from(paths).map(pth => pth.querySelector('.steps-chip-num')?.textContent)).toEqual(['01', '02']);
    expect(paths[0].querySelector('.steps-station')!.textContent).toContain('Development follows');
    expect(paths[1].querySelector('.steps-station')).toBeNull();
    expect(paths[1].querySelector('.steps-path')!.classList).toContain('steps-path--connected');
    expect(root.querySelector('.wf-track')).toBeNull();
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
   * @description The main image, the 5 cooperation and the 8 step illustrations are media slots of
   *   the 'web' module: the default files stay without an upload, an uploaded image replaces its src.
   * @input render; override services.step_2.
   * @output 14 marked slots (main, cooperation_1-5, step_1-8); step 2 src from the storage; step 1
   *   keeps its default asset.
   */
  it('marks the images as media slots and shows an uploaded one', async () => {
    await fixture.whenStable();
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const slots = () => Array.from(el.querySelectorAll('[data-jsw-media]')) as HTMLImageElement[];
    expect(slots().map(e => e.getAttribute('data-jsw-media')))
      .toEqual(['web:services.main', ...[1, 2, 3, 4, 5].map(n => `web:services.cooperation_${n}`), ...STEP_KEYS.map((_k, i) => `web:services.step_${i + 1}`)]);
    const step1 = slots()[6].getAttribute('src');
    expect(step1).toBe('assets/images/services/steps/step-1.svg');

    TestBed.inject(PublicMediaService).override('web', 'services.step_2',
      { type: 'image', path: 'media/web/step-2.webp', variants: [{ width: 640, path: 'media/web/step-2.webp' }], poster_path: null, width: 640, height: 560 });
    fixture.detectChanges();
    expect(slots()[7].getAttribute('src')).toBe(`${environment.public_storage_url}/media/web/step-2.webp`);
    expect(slots()[6].getAttribute('src')).toBe(step1);
  });
});
