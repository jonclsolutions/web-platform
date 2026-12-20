/**
 * @file audience-bento.component.ts
 * @path src/app/apps/web/public/about-us/audience-bento/audience-bento.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description "Who we work for" on the About page (design 2026-12, variant B3 - connected bento):
 *   four client groups as bento cards (narrow / wide / wide / narrow), each with its
 *   text and a short scheme of chips. One dashed "journey" runs through the chips of all cards,
 *   from the idea of an individual to improving an existing system; it draws itself while the
 *   page scrolls, a dot rides its tip and the cards light up as it reaches them.
 * @dependencies WebMotionService, WebIconComponent, path-sampling
 */
import {
  AfterViewInit, ChangeDetectionStrategy, Component, DOCUMENT, ElementRef, Input, OnChanges,
  OnDestroy, QueryList, ViewChild, ViewChildren, inject
} from '@angular/core';
import { WebMotionService } from '../../motion/web-motion.service';
import { WebIconComponent, WebIconName } from '../../components/web-icon/web-icon.component';
import { Point, SampledLine, pointAt, roundedPolyline } from '../path-sampling';

/** One client group (texts come from `about_us.approach.<key>`). */
interface AudienceGroup {
  key: 'a1' | 'a2' | 'a3' | 'a4';
  index: string;
  /** Icons of the chips; their labels are `chip_1`, `chip_2` … of the group. */
  chips: WebIconName[];
  /** Spans two columns of the bento. */
  wide: boolean;
}

/**
 * @description Measured journey and where every card / chip starts on it.
 * @param line The sampled line.
 * @param cardAt Length of the line at the start of each card.
 * @param chipAt Length of the line at each chip (flat, in the order of the chips).
 * @param column One column: the line runs beside the cards, the chips only light up with their
 *   card (none is "current").
 */
interface Journey {
  line: SampledLine;
  cardAt: number[];
  chipAt: number[];
  column: boolean;
}

/** The four groups (order = order of the journey). */
const GROUPS: readonly AudienceGroup[] = [
  { key: 'a1', index: '01', chips: ['person', 'globe'], wide: false },
  { key: 'a2', index: '02', chips: ['refresh', 'layers', 'globe'], wide: true },
  { key: 'a3', index: '03', chips: ['team', 'layers', 'box'], wide: true },
  { key: 'a4', index: '04', chips: ['refresh', 'layers'], wide: false },
];

/** Corner radius of the journey (px). */
const CORNER = 14;
/** How far the journey leaves a chip before it turns (px). */
const TURN = 18;
/** Width of the layout with the bento grid (below it one column with the line on the left). */
const BENTO_MIN = 1000;
/** Unique ids of the masks (several instances on a page or in tests). */
let maskCounter = 0;

/**
 * @description Renders the cards and runs the journey scene.
 * @usage `<app-audience-bento [texts]="t?.approach"></app-audience-bento>`
 * @note Bento (≥ 1000 px): the journey goes through the chips (behind them) and between the cards
 *   through the gaps. One column (tablet, phone): the line runs down on the left of the cards.
 *   Without motion (reduced motion, no IntersectionObserver) the line is drawn whole and all cards
 *   are lit. The line is measured once per layout change (ResizeObserver, fonts), never per frame;
 *   scroll comes through WebMotionService.linkScroll (spring). A card stays lit once reached.
 */
@Component({
  selector: 'app-audience-bento',
  standalone: true,
  imports: [WebIconComponent],
  templateUrl: './audience-bento.component.html',
  styleUrls: ['../../shared-styles/theme.css', './audience-bento.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AudienceBentoComponent implements AfterViewInit, OnChanges, OnDestroy {
  /** Texts of the section (`about_us.approach`): a1–a4 with title, text, chip_1 … */
  @Input() texts: any;

  readonly groups = GROUPS;
  /** Unique id of the mask that draws the dashed line. */
  readonly maskId = `bento-mask-${++maskCounter}`;

  private readonly motion = inject(WebMotionService);
  private readonly document = inject(DOCUMENT);

  @ViewChild('wrap') private wrapRef?: ElementRef<HTMLElement>;
  @ViewChild('track') private track?: ElementRef<SVGPathElement>;
  @ViewChild('line') private lineRef?: ElementRef<SVGPathElement>;
  @ViewChild('reveal') private reveal?: ElementRef<SVGPathElement>;
  @ViewChild('dot') private dot?: ElementRef<SVGCircleElement>;
  @ViewChildren('card') private cards?: QueryList<ElementRef<HTMLElement>>;

  private stopScene: (() => void) | null = null;
  private journey: Journey | null = null;
  private progress = 0;
  private remeasure: (() => void) | null = null;
  private readonly lit = new Set<number>();
  /** The chips in the order of the journey (found once per measure). */
  private chips: HTMLElement[] = [];
  /** Index of the current chip as last written (-2 = nothing written yet). */
  private current = -2;

  /**
   * @description Label of a chip of a group.
   * @param group The group.
   * @param i Index of the chip.
   * @returns Its text ('' when missing - the chip is not rendered).
   */
  chipLabel(group: AudienceGroup, i: number): string {
    return this.texts?.[group.key]?.[`chip_${i + 1}`] ?? '';
  }

  ngOnChanges(): void {
    // other texts (language) - other chip widths
    this.remeasure?.();
  }

  ngAfterViewInit(): void {
    const wrap = this.wrapRef?.nativeElement;
    if (wrap) this.start(wrap);
  }

  ngOnDestroy(): void {
    this.stopScene?.();
    this.stopScene = null;
  }

  /** Measures now and on every layout change, then links the drawing to the scroll. */
  private start(wrap: HTMLElement): void {
    const view = this.document.defaultView;
    if (this.stopScene || !view) return;
    let frame = 0;
    const measureNow = () => {
      frame = 0;
      this.journey = this.measure(wrap);
      this.render(this.progress);
    };
    const measure = () => {
      if (!frame) frame = view.requestAnimationFrame(measureNow);
    };
    this.remeasure = measure;
    const resize = typeof ResizeObserver === 'function' ? new ResizeObserver(() => measure()) : null;
    const live = this.motion.canReveal() && !this.motion.isReduced();
    if (!live) this.progress = 1;
    else wrap.classList.add('bento--live');
    this.motion.outside(() => {
      measureNow();
      resize?.observe(wrap);
      if (!resize) view.addEventListener('resize', measure, { passive: true });
      // chip widths change when the web fonts arrive
      (this.document as Document & { fonts?: FontFaceSet }).fonts?.ready.then(() => measure()).catch(() => {});
    });
    const stopScroll = live
      ? this.motion.linkScroll(wrap, ['start 0.75', 'end 0.6'], p => this.render(p))
      : () => {};
    this.stopScene = () => {
      stopScroll();
      resize?.disconnect();
      view.removeEventListener('resize', measure);
      if (frame) view.cancelAnimationFrame(frame);
      this.remeasure = null;
    };
  }

  /** Builds the journey from the positions of the cards and chips. */
  private measure(wrap: HTMLElement): Journey | null {
    const cards = this.cards?.toArray().map(ref => ref.nativeElement) ?? [];
    const track = this.track?.nativeElement;
    const line = this.lineRef?.nativeElement;
    const reveal = this.reveal?.nativeElement;
    if (!cards.length || !track || !line || !reveal) return null;
    const box = wrap.getBoundingClientRect();
    const rect = (el: Element) => {
      const r = el.getBoundingClientRect();
      return { l: r.left - box.left, r: r.right - box.left, t: r.top - box.top, b: r.bottom - box.top };
    };
    this.chips = Array.from(wrap.querySelectorAll<HTMLElement>('.bento-chip'));
    this.current = -2;
    const points: Point[] = [];
    const cardStart: number[] = [];
    const chipStart: number[] = [];
    // through the chips only when every card has them (texts not loaded yet / missing: the line
    // runs beside the cards, as in one column)
    const bento = box.width >= BENTO_MIN && cards.every(card => card.querySelector('.bento-chip'));
    if (bento) {
      let prev: { x: number; y: number; card: ReturnType<typeof rect> } | null = null;
      cards.forEach(card => {
        const c = rect(card);
        const chips = Array.from(card.querySelectorAll('.bento-chip')).map(rect);
        if (!chips.length) return;
        const y = (chips[0].t + chips[0].b) / 2;
        const first = { x: chips[0].l, y };
        if (prev && Math.abs(prev.y - y) > 4) {
          if (c.l >= prev.card.r - 1) {
            // the next card beside (higher or lower): through the gap between the columns
            const gx = (prev.card.r + c.l) / 2;
            points.push({ x: gx, y: prev.y }, { x: gx, y });
          } else {
            // the next row: out of the chip, down into the gap, across, down to the chips
            const gap = (prev.card.b + c.t) / 2;
            const left = first.x - TURN;
            points.push({ x: prev.x + TURN, y: prev.y }, { x: prev.x + TURN, y: gap }, { x: left, y: gap }, { x: left, y });
          }
        }
        cardStart.push(points.length);
        chipStart.push(points.length);
        points.push(first);
        chips.slice(1).forEach(chip => {
          chipStart.push(points.length);
          points.push({ x: chip.l, y });
        });
        const lastChip = chips[chips.length - 1];
        points.push({ x: lastChip.r, y });
        prev = { x: lastChip.r, y, card: c };
      });
    } else {
      // one column: the line on the left of the cards, a stop at the top of each
      const x = rect(cards[0]).l - 14;
      cards.forEach(card => {
        const c = rect(card);
        cardStart.push(points.length);
        points.push({ x, y: c.t + 28 });
        card.querySelectorAll('.bento-chip').forEach(() => chipStart.push(points.length - 1));
      });
      points.push({ x, y: rect(cards[cards.length - 1]).b - 28 });
    }
    const sampled = roundedPolyline(points, CORNER);
    // the length at a point = the length at its sample (the samples follow the points in order)
    const lenAt = this.pointLengths(points, sampled);
    track.setAttribute('d', sampled.d);
    line.setAttribute('d', sampled.d);
    reveal.setAttribute('d', sampled.d);
    reveal.style.strokeDasharray = `${sampled.length.toFixed(1)} ${(sampled.length + 10).toFixed(1)}`;
    return { line: sampled, cardAt: cardStart.map(i => lenAt[i]), chipAt: chipStart.map(i => lenAt[i]), column: !bento };
  }

  /** Length of the line at each of the given points (nearest sample, in order). */
  private pointLengths(points: Point[], line: SampledLine): number[] {
    const out: number[] = [];
    let j = 0;
    for (const p of points) {
      let best = j;
      let bestD = Infinity;
      for (let k = j; k < line.xs.length; k++) {
        const d = Math.hypot(line.xs[k] - p.x, line.ys[k] - p.y);
        if (d < bestD) { bestD = d; best = k; }
        if (d > bestD + CORNER * 2) break;
      }
      out.push(line.lens[best] ?? 0);
      j = best;
    }
    return out;
  }

  /** One frame: the drawn part, the dot on its tip, the lit cards and chips. */
  private render(p: number): void {
    this.progress = p;
    const j = this.journey;
    const reveal = this.reveal?.nativeElement;
    if (!reveal) return;
    if (!j || !j.line.length) {
      // nothing to draw (no layout yet): never leave the cards dimmed
      if (p > 0) this.cards?.forEach(ref => ref.nativeElement.classList.add('bento-card--on'));
      return;
    }
    const drawn = Math.max(0, Math.min(1, p)) * j.line.length;
    reveal.style.strokeDashoffset = (j.line.length - drawn).toFixed(1);
    const dot = this.dot?.nativeElement;
    if (dot) {
      const tip = pointAt(j.line, drawn);
      dot.setAttribute('transform', `translate(${tip.x.toFixed(1)} ${tip.y.toFixed(1)})`);
      dot.style.opacity = drawn > 0.5 && drawn < j.line.length - 1 ? '1' : '0';
    }
    const cards = this.cards?.toArray() ?? [];
    j.cardAt.forEach((at, i) => {
      if (!this.lit.has(i) && drawn > 0 && drawn >= at - 1) {
        this.lit.add(i);
        cards[i]?.nativeElement.classList.add('bento-card--on');
      }
    });
    // chips the line has passed are lit, the last one passed is the current one (written only
    // when it changes)
    let current = -1;
    j.chipAt.forEach((at, i) => { if (drawn > 0 && drawn >= at - 1) current = i; });
    if (current === this.current) return;
    this.current = current;
    this.chips.forEach((chip, i) => {
      chip.classList.toggle('bento-chip--on', i <= current);
      chip.classList.toggle('bento-chip--now', i === current && !j.column);
    });
  }
}
