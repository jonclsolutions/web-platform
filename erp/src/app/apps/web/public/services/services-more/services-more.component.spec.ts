/**
 * @file services-more.component.spec.ts
 * @path src/app/apps/web/public/services/services-more/services-more.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ServicesMoreComponent: proof (only the references highlighted in the
 *   admin, at most 3, + filled quotes), payments and FAQ shown only with their texts, the monitoring offer
 *   (points, price only when filled, contact link), team band (About us, counted figures, technologies by layer incl. our own JS Servers, a layer
 *   only with its label).
 * @dependencies WebContentService, PublicDataService, LocalizationService (doubles), provideRouter
 */
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { BehaviorSubject, of } from 'rxjs';
import { ServicesMoreComponent, ServicesMoreBlock } from './services-more.component';
import { WebContentService } from '../../web-content.service';
import { PublicDataService } from '../../../../../shared/services/public-data.service';
import { LocalizationService } from '../../../../../shared/services/localization.service';
import { WebMotionService } from '../../motion/web-motion.service';
import { FakeWebMotion } from '../../motion/motion.testing';

/** Texts of the Services page with the added blocks. */
const TEXTS = {
  pricing: { packages: [{ id: 'web-app', name: 'Web app' }, { id: 'mobile', name: 'Mobile' }] },
  more: {
    proof: { header: 'Our work', all: 'All', quotes: [{ text: 'Great', author: 'Jan, Firma' }, { text: '', author: 'X' }] },
    prices: { pay_steps: [] },
    care: { header: 'Care', name: 'Monitoring', text: 'We watch', points: ['Report', '', 'Alerts'], button: 'Arrange' },
    faq: { header: 'FAQ', items: [] },
    team: { header: 'Team', text: 'About', button: 'About us', layers: { ui: 'Interfaces', backend: 'Backend', data: 'Data' } },
  },
};

describe('ServicesMoreComponent', () => {
  /** Fixture of the last render (for change detection after a click). */
  let last: { detectChanges(): void };
  /** References of the API: P2 is not highlighted, P1, P3, P4, P5 are (one more than the limit). */
  let references: object[] = [];
  const reference = (id: number, featured: boolean) =>
    ({ id, slug: `p${id}`, name: { cz: `P${id}` }, description: { cz: 'Desc' }, category: { cz: 'Web' }, image: id === 1 ? 'a.jpg' : null, featured });

  beforeEach(() => {
    references = [1, 2, 3, 4, 5].map(id => reference(id, id !== 2));
  });

  /**
   * @description Creates a block with the texts.
   * @param block The block.
   * @param texts The texts (defaults TEXTS).
   * @returns The rendered element.
   */
  function render(block: ServicesMoreBlock, texts: unknown = TEXTS): HTMLElement {
    const motion = new FakeWebMotion();
    motion.reduced = true;
    TestBed.configureTestingModule({
      imports: [ServicesMoreComponent],
      providers: [
        provideRouter([]),
        { provide: WebMotionService, useValue: motion },
        { provide: WebContentService, useValue: { references: () => of(references) } },
        { provide: PublicDataService, useValue: { getStorageUrl: (path: string) => `/storage/${path}` } },
        { provide: LocalizationService, useValue: { currentLanguage$: new BehaviorSubject('cz') } },
      ],
    });
    const fixture = TestBed.createComponent(ServicesMoreComponent);
    fixture.componentRef.setInput('block', block);
    fixture.componentRef.setInput('texts', texts);
    fixture.detectChanges();
    last = fixture;
    return fixture.nativeElement as HTMLElement;
  }

  /**
   * @description Proof: only highlighted references, at most 3 (image when there is one), linking
   *   to References, the "all" link, only quotes with a text and an author.
   * @input 5 references (P2 not highlighted), quotes [filled, empty].
   * @output 3 cards P1, P3, P4, link /references/p1 (the case study), one img /storage/a.jpg, category chip; 1 figure 'Great' / 'Jan, Firma'.
   */
  it('shows the highlighted projects and the filled quotes', () => {
    const el = render('proof');
    const cards = Array.from(el.querySelectorAll('a.more-project'));
    expect(cards.map(c => c.querySelector('.more-card-title')!.textContent?.trim())).toEqual(['P1', 'P3', 'P4']);
    expect(cards[0].getAttribute('href')).toBe('/references/p1');
    expect(el.querySelectorAll('.more-project img').length).toBe(1);
    expect(el.querySelector('.more-project img')!.getAttribute('src')).toBe('/storage/a.jpg');
    expect(el.querySelector('.more-chip')!.textContent?.trim()).toBe('Web');
    const quotes = el.querySelectorAll('figure.more-quote');
    expect(quotes.length).toBe(1);
    expect(quotes[0].querySelector('figcaption')!.textContent?.trim()).toBe('Jan, Firma');
  });

  /**
   * @description Without a highlighted reference there are no project cards; with no filled
   *   quote either the whole block is hidden.
   * @input references without featured; quotes [filled] / quotes [].
   * @output no card but the quote; then no section.
   */
  it('shows no projects when none is highlighted', () => {
    references = [1, 2].map(id => reference(id, false));
    const el = render('proof');
    expect(el.querySelectorAll('a.more-project').length).toBe(0);
    expect(el.querySelectorAll('figure.more-quote').length).toBe(1);
    TestBed.resetTestingModule();
    const empty = JSON.parse(JSON.stringify(TEXTS));
    empty.more.proof.quotes = [];
    expect(render('proof', empty).querySelector('section')).toBeNull();
  });

  /**
   * @description Payments and questions appear only with their texts (nothing invented).
   * @input TEXTS (no payment steps, no questions); then 2 payment steps
   *   (+ 1 without an amount) + 1 answered question (+ 1 without an answer).
   * @output no section; then the heading 'Fixed price', 2 payment steps, the last one marked; 1
   *   question, opened by its button (aria-expanded, open class), its number 01.
   */
  it('shows payments and questions only when filled', () => {
    expect(render('prices').querySelector('section')).toBeNull();
    TestBed.resetTestingModule();
    expect(render('faq').querySelector('section')).toBeNull();
    TestBed.resetTestingModule();
    const filled = JSON.parse(JSON.stringify(TEXTS));
    filled.more.prices.pay_title = 'Fixed price';
    filled.more.prices.pay_steps = [{ amount: '0', title: 'Contract', text: 'Scope' }, { amount: 'Full', title: 'Pay', text: 'At the end' }, { title: 'No amount' }];
    filled.more.faq.items = [{ q: 'Who owns the code?', a: 'You do.' }, { q: 'Empty?', a: '' }];
    const prices = render('prices', filled);
    expect(prices.querySelector('h2')!.textContent).toBe('Fixed price');
    expect(Array.from(prices.querySelectorAll('.more-pay-amount')).map(n => n.textContent)).toEqual(['0', 'Full']);
    expect(prices.querySelector('.more-pay-step--last .more-card-title')!.textContent).toBe('Pay');
    TestBed.resetTestingModule();
    const faq = render('faq', filled);
    const buttons = faq.querySelectorAll<HTMLButtonElement>('.more-faq-q button');
    expect(buttons.length).toBe(1);
    expect(buttons[0].getAttribute('aria-expanded')).toBe('false');
    buttons[0].click();
    last.detectChanges();
    expect(buttons[0].getAttribute('aria-expanded')).toBe('true');
    expect(faq.querySelector('.more-faq-item')!.classList).toContain('more-faq-item--open');
    expect(faq.querySelector('.more-faq-num')!.textContent).toBe('01');
    expect(faq.querySelector('.more-faq-a p')!.textContent?.trim()).toBe('You do.');
  });

  /**
   * @description Project portal: the points with their numbers and the picture (a phone picture on
   *   narrow screens) with its description; hidden without the points.
   * @input TEXTS (no portal); then 2 points (+ 1 without a title), alt.
   * @output no section; then 2 points, alt 'Overview', a phone source; 3 decorative marks.
   */
  it('shows the project portal with its points', () => {
    expect(render('portal').querySelector('section')).toBeNull();
    TestBed.resetTestingModule();
    const texts = JSON.parse(JSON.stringify(TEXTS));
    texts.more.portal = { header: 'Portal', points: [{ title: 'Done', text: 'Steps' }, { title: 'Waiting', text: 'You' }, { text: 'x' }], alt: 'Overview' };
    const el = render('portal', texts);
    expect(Array.from(el.querySelectorAll('.more-portal-name')).map(n => n.textContent)).toEqual(['Done', 'Waiting']);
    expect(el.querySelector('.more-portal-window img')!.getAttribute('alt')).toBe('Overview');
    expect(el.querySelector('.more-portal-window source')!.getAttribute('srcset')).toContain('portal-phone.webp');
    expect(Array.from(el.querySelectorAll('.more-portal-mark')).every(mark => mark.getAttribute('aria-hidden') === 'true')).toBeTrue();
  });

  /**
   * @description Monitoring: name, filled points only, no price until it is filled, contact link
   *   with the support topic.
   * @input TEXTS (points with an empty one, no price).
   * @output h3 'Monitoring'; 2 points; no .more-care-price; link /contact?type=support.
   */
  it('renders the monitoring offer', () => {
    const el = render('care');
    expect(el.querySelector('.more-care-name')!.textContent?.trim()).toBe('Monitoring');
    expect(el.querySelectorAll('.more-care-points li').length).toBe(2);
    expect(el.querySelector('.more-care-price')).toBeNull();
    expect(el.querySelector('a.more-btn')!.getAttribute('href')).toBe('/contact?type=support');
  });

  /**
   * @description Team: About us link and the technologies by layer; a layer without its label
   *   (ops here) is left out, every technology shows its logo.
   * @input TEXTS (labels ui, backend, data).
   * @output link /about-us; 3 rows Interfaces / Backend / Data; Angular + Flutter in the first;
   *   7 technologies, each with its logo as a mask (--logo url); no Docker.
   */
  it('renders the team and the technologies by layer', () => {
    const el = render('team');
    expect(el.querySelector('a.more-btn')!.getAttribute('href')).toBe('/about-us');
    const rows = Array.from(el.querySelectorAll('.more-layer'));
    expect(rows.map(row => row.querySelector('dt')!.textContent?.trim())).toEqual(['Interfaces', 'Backend', 'Data']);
    expect(Array.from(rows[0].querySelectorAll('li')).map(li => li.textContent?.trim())).toEqual(['Angular', 'Flutter']);
    const tech = Array.from(el.querySelectorAll('.more-tech li'));
    expect(tech.length).toBe(7);
    expect(tech.every(li => (li.querySelector('.more-tech-logo') as HTMLElement | null)?.style.getPropertyValue('--logo').startsWith('url('))).toBeTrue();
    expect(el.textContent).not.toContain('Docker');
  });

  /**
   * @description Monitoring layer: our own JS Servers with the "own solution" tag; the figures
   *   are counted (technologies without our products, shown layers) and shown only with their
   *   labels; big background logos are decoration.
   * @input TEXTS + labels ops, monitoring, own, count_tech, count_layers.
   * @output JS Servers chip with the tag 'own'; figures 12 / 5; 4 background logos (aria-hidden).
   */
  it('shows our own JS Servers and the counted figures', () => {
    expect(render('team').querySelector('.more-band-stats')).toBeNull();
    TestBed.resetTestingModule();
    const texts = JSON.parse(JSON.stringify(TEXTS));
    Object.assign(texts.more.team, { own: 'own', count_tech: 'technologies', count_layers: 'layers' });
    Object.assign(texts.more.team.layers, { ops: 'Ops', monitoring: 'Monitoring' });
    const el = render('team', texts);
    const own = el.querySelector('.more-tech-own')!;
    expect(own.textContent).toContain('JS Servers');
    expect(own.querySelector('.more-own-tag')!.textContent?.trim()).toBe('own');
    expect(Array.from(el.querySelectorAll('.more-band-stats strong')).map(n => n.textContent?.trim())).toEqual(['12', '5']);
    expect(el.querySelectorAll('.more-band-marks .more-band-mark').length).toBe(4);
    expect(el.querySelector('.more-band-marks')!.getAttribute('aria-hidden')).toBe('true');
  });

  /**
   * @description A wordmark logo (iOS) is not shown next to the same name.
   * @input TEXTS + label ops.
   * @output the iOS chip has no logo, the Docker chip has one.
   */
  it('shows no wordmark logo next to its name', () => {
    const texts = JSON.parse(JSON.stringify(TEXTS));
    texts.more.team.layers.ops = 'Ops';
    const chips = Array.from(render('team', texts).querySelectorAll('.more-tech li'));
    const chip = (name: string) => chips.find(li => li.textContent?.trim() === name)!;
    expect(chip('iOS').querySelector('.more-tech-logo')).toBeNull();
    expect(chip('Docker').querySelector('.more-tech-logo')).not.toBeNull();
  });
});
