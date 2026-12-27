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
import { MISSING_TEXT } from '../../../../shared/utils/missing-text';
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
    offer: { header: 'What we build', lead: 'Sites and apps', next: { title: 'Further development' } },
    consultation: { audit_header: 'Audit', audit_text: 'We go through it', audit_button: 'Ask' },
    info_header_2: 'Development',
    hero_cta: 'Request a quote', hero_more: 'How we work',
    devices: { label: 'Devices', mobile: 'Mobile', tablet: 'Tablet', desktop: 'Desktop' },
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
   * @description The services under the devices: the shelf with the models in a fixed order and their
   *   own texts (t.offer.main), below the cards of the further development (t.offer.next; names from
   *   the scope table and the card of the audit), both before the cooperation steps.
   * @input own texts of all (a fact without a value, an empty row); pricing with web-app + desktop
   *   + mobile + an unknown type; consultation.
   * @output shelf web-presentation, web-app, eshop, monitoring (asks as support); cards desktop, mobile,
   *   audit (asks as audit); facts and rows without the empty ones; order shelf, cards, steps.
   */
  it('builds the services of the shelf and the further development', () => {
    const page = fixture.componentInstance;
    const own = (name: string, more = {}) => ({ name, title: `${name} title`, text: `${name} text`, includes: ['One', ''], button: 'Ask', ...more });
    const next = (text: string) => ({ text, includes: ['One'], facts: [{ label: 'Time', value: '1 month' }], button: 'Ask' });
    page.t = { ...page.t,
      offer: { ...page.t.offer, main: {
        'web-presentation': own('Web', { facts: [{ label: 'Price', value: 'from 1', note: 'without VAT' }, { label: 'Time', value: '' }] }),
        'web-app': own('App'), eshop: own('Shop'), monitoring: own('Monitoring'),
      }, next: { title: 'Further development', desktop: next('Tool'), mobile: next('Phone'), audit: next('Check') } },
      pricing: { packages: [{ id: 'web-app', name: 'Web app' }, { id: 'odd', name: 'Odd' }, { id: 'desktop', name: 'Desktop' }, { id: 'mobile', name: 'Mobile' }], features: [] } };
    (page as unknown as { onTranslationsLoaded(): void }).onTranslationsLoaded();
    expect(page.offerItems.map(item => `${item.key}:${item.model}`)).toEqual(['web-presentation:web', 'web-app:app', 'eshop:shop', 'monitoring:server']);
    expect(page.offerItems[0]).toEqual({ key: 'web-presentation', model: 'web', name: 'Web', title: 'Web title', text: 'Web text', includes: ['One'],
      facts: [{ label: 'Price', value: 'from 1', note: 'without VAT' }], cta: { label: 'Ask' } });
    expect(page.offerItems[3].cta).toEqual({ label: 'Ask', type: 'support' });
    expect(page.nextItems.map(item => `${item.key}:${item.name}`)).toEqual(['desktop:Desktop', 'mobile:Mobile', 'audit:Audit']);
    expect(page.nextItems[0].facts).toEqual([{ label: 'Time', value: '1 month' }]);
    expect(page.nextItems[2].cta).toEqual({ label: 'Ask', type: 'audit' });
    fixture.componentRef.changeDetectorRef.markForCheck();
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const blocks = Array.from(el.querySelectorAll('app-services-shelf, app-services-branches, app-scroll-steps')).map(node => node.tagName.toLowerCase());
    expect(blocks).toEqual(['app-services-shelf', 'app-services-branches', 'app-scroll-steps', 'app-scroll-steps']);
    expect(el.querySelector('.branches-title')!.textContent).toBe('Further development');
  });

  /**
   * @description A language without the texts of the offer: the project types fall back to the scope
   *   table (a card takes at most four rows, "label (value)" where it depends), the audit to its card;
   *   a service with no text anywhere is left out.
   * @input no own texts, eshop with MISSING_TEXT only; web-app and desktop in the table, five rows.
   * @output shelf only web-app 'Web app' / 'Portal' / five rows without a button; cards desktop with
   *   four rows and the audit with its text and button.
   */
  it('falls back to the scope table', () => {
    const page = fixture.componentInstance;
    const row = (label: string, desktop: string | boolean) => ({ key: label, label, values: { 'web-app': true, desktop } });
    page.t = { ...page.t,
      offer: { ...page.t.offer, main: { eshop: { name: MISSING_TEXT, text: MISSING_TEXT, includes: [MISSING_TEXT] } }, next: undefined },
      pricing: {
        packages: [{ id: 'web-app', name: 'Web app', description: 'Portal' }, { id: 'desktop', name: 'Desktop', description: 'Tool' }],
        features: [row('A', true), row('B', 'by project'), row('C', true), row('D', true), row('E', true)],
      } };
    (page as unknown as { onTranslationsLoaded(): void }).onTranslationsLoaded();
    expect(page.offerItems).toEqual([{ key: 'web-app', model: 'app', name: 'Web app', title: 'Web app', text: 'Portal', includes: ['A', 'B', 'C', 'D', 'E'], facts: [] }]);
    expect(page.nextItems.map(item => item.key)).toEqual(['desktop', 'audit']);
    expect(page.nextItems[0].includes).toEqual(['A', 'B (by project)', 'C', 'D']);
    expect(page.nextItems[1].text).toBe('We go through it');
    expect(page.nextItems[1].cta).toEqual({ label: 'Ask', type: 'audit' });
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
   * @output 15 marked slots (hero, main, cooperation_1-5, step_1-8); step 2 src from the storage; step 1
   *   keeps its default asset.
   */
  it('marks the images as media slots and shows an uploaded one', async () => {
    await fixture.whenStable();
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    const slots = () => Array.from(el.querySelectorAll('[data-jsw-media]')) as HTMLImageElement[];
    expect(slots().map(e => e.getAttribute('data-jsw-media')))
      .toEqual(['web:services.hero', 'web:services.main', ...[1, 2, 3, 4, 5].map(n => `web:services.cooperation_${n}`), ...STEP_KEYS.map((_k, i) => `web:services.step_${i + 1}`)]);
    const step1 = slots()[7].getAttribute('src');
    expect(step1).toBe('assets/images/services/steps/step-1.svg');

    TestBed.inject(PublicMediaService).override('web', 'services.step_2',
      { type: 'image', path: 'media/web/step-2.webp', variants: [{ width: 640, path: 'media/web/step-2.webp' }], poster_path: null, width: 640, height: 560 });
    fixture.detectChanges();
    expect(slots()[8].getAttribute('src')).toBe(`${environment.public_storage_url}/media/web/step-2.webp`);
    expect(slots()[7].getAttribute('src')).toBe(step1);
  });

  /**
   * @description Hero (variant C): the quote request leads to the contact, "how we work" scrolls to
   *   the cooperation steps without a navigation; the code card is decoration (aria-hidden).
   * @input render; click on the second action.
   * @output link /contact; scrollIntoView on #svc-cooperation, default prevented; picture aria-hidden.
   */
  it('links the hero actions to the contact and the cooperation steps', () => {
    const el: HTMLElement = fixture.nativeElement;
    const actions = el.querySelectorAll('.svc-hero-actions a');
    expect(actions.length).toBe(2);
    expect(actions[0].getAttribute('href')).toContain('/contact');
    const target = el.querySelector('#svc-cooperation') as HTMLElement;
    document.body.appendChild(el);
    const scroll = spyOn(target, 'scrollIntoView');
    const click = new MouseEvent('click', { cancelable: true });
    actions[1].dispatchEvent(click);
    expect(click.defaultPrevented).toBeTrue();
    expect(scroll).toHaveBeenCalled();
    expect(el.querySelector('.svc-hero-pic')!.getAttribute('aria-hidden')).toBe('true');
    el.remove();
  });

  /**
   * @description The labels of the devices picture are translated text after the image (not in the
   *   picture), so CSS can hide them for a picture uploaded in the admin.
   * @input render with t.devices.
   * @output 3 labels Mobile / Tablet / Desktop, right after img.svc-devices-img.
   */
  it('labels the three devices under the picture', () => {
    const el: HTMLElement = fixture.nativeElement;
    const labels = el.querySelector('.svc-devices-labels')!;
    expect(Array.from(labels.querySelectorAll('li')).map(li => li.textContent?.trim())).toEqual(['Mobile', 'Tablet', 'Desktop']);
    expect(labels.previousElementSibling!.classList).toContain('svc-devices-img');
  });
});
