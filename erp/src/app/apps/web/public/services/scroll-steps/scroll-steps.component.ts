/**
 * @file scroll-steps.component.ts
 * @path src/app/apps/web/public/services/scroll-steps/scroll-steps.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Steps on a scroll path (Services page, design 2026-12, V1): every step a small
 *   illustration (a media slot) and its text on alternating sides, a line through the
 *   illustrations that draws itself while the page scrolls; each step appears once the tip of the
 *   line reaches it. Used for the cooperation and for the development steps.
 * @dependencies WebMotionService, MediaSlotDirective
 */
import {
  AfterViewInit, ChangeDetectionStrategy, Component, DOCUMENT, ElementRef, Input, OnDestroy,
  QueryList, ViewChild, ViewChildren, inject
} from '@angular/core';
import { MediaSlotDirective } from '../../../../../public/media/media-slot.directive';
import { WebMotionService } from '../../motion/web-motion.service';

/** One step on the path. */
export interface ScrollStep {
  /** Stable key (track). */
  key: string;
  /** "01" … */
  number: string;
  /** Media slot of its illustration (services.step_1, services.cooperation_1 …). */
  slot: string;
  /** Default illustration (assets). */
  image: string;
  title: string;
  text: string;
}

/**
 * @description Measured line, sampled in plain numbers once per layout - the frames never ask the
 *   SVG for its geometry.
 * @param xs / ys / lens Points along the line and the length of the line up to each (y grows).
 * @param centres Heights of the illustration centres (when a step appears).
 */
interface StepsGeometry {
  length: number;
  height: number;
  xs: number[];
  ys: number[];
  lens: number[];
  centres: number[];
  /** Top of the heading chip and of the station (they appear when the tip reaches them). */
  headY: number | null;
  stationY: number | null;
}

/** Points per curve of the line (enough for a smooth tip and a precise length). */
const CURVE_SAMPLES = 24;
/** Room between the line and an illustration (px around its box, where the mask cuts the line). */
const ILL_GAP = 10;
/** Unique ids of the line masks (two paths on one page). */
let maskCounter = 0;

/**
 * @description Renders the steps and runs their scroll scene.
 * @usage `<app-scroll-steps [steps]="cooperationSteps"></app-scroll-steps>`
 * @note Without motion (reduced motion, no IntersectionObserver) the line is drawn whole and every
 *   step is visible. The scroll position comes through WebMotionService.linkScroll (spring), the
 *   line is measured once per layout change (ResizeObserver, at most one per frame) - never per
 *   frame. A step stays shown once reached (one-shot reveal). Design rules: docs/apps/web/design.md.
 */
@Component({
  selector: 'app-scroll-steps',
  standalone: true,
  imports: [MediaSlotDirective],
  templateUrl: './scroll-steps.component.html',
  styleUrls: ['../../shared-styles/theme.css', './scroll-steps.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ScrollStepsComponent implements AfterViewInit, OnDestroy {
  /** The steps (built by the page from its texts). */
  @Input() steps: ScrollStep[] = [];
  /** Chapter number in the heading pill ("01"). */
  @Input() chapter = '';
  /** Heading of the path - a "station" pill on the line (design 2026-12, variant A). */
  @Input() heading = '';
  /** Short line under the heading. */
  @Input() lead = '';
  /** Station at the end of the path leading on to the next path ("Development begins"). */
  @Input() next = '';
  /** The line comes from above (the previous path ends right above this one). */
  @Input() connectTop = false;

  private readonly motion = inject(WebMotionService);
  private readonly document = inject(DOCUMENT);

  @ViewChild('path') private pathRef?: ElementRef<HTMLElement>;
  @ViewChild('track') private track?: ElementRef<SVGPathElement>;
  @ViewChild('line') private line?: ElementRef<SVGPathElement>;
  @ViewChild('dot') private dot?: ElementRef<SVGCircleElement>;
  @ViewChildren('item') private items?: QueryList<ElementRef<HTMLElement>>;
  @ViewChildren('ill') private ills?: QueryList<ElementRef<HTMLElement>>;

  /** Cleanup of the scene. */
  private stopScene: (() => void) | null = null;
  /** Measured line (null before measuring / without steps). */
  private geometry: StepsGeometry | null = null;
  /** Steps already reached by the tip (they stay shown). */
  private readonly shown = new Set<number>();
  /** Last rendered progress (re-rendered after a re-measure). */
  private progress = 0;
  /** Id of this path's mask (the line is cut out at the illustrations). */
  readonly maskId = `steps-mask-${++maskCounter}`;

  @ViewChild('maskArea') private maskArea?: ElementRef<SVGRectElement>;
  @ViewChild('head') private headRef?: ElementRef<HTMLElement>;
  @ViewChild('chip') private chipRef?: ElementRef<HTMLElement>;
  @ViewChild('station') private stationRef?: ElementRef<HTMLElement>;
  @ViewChild('maskHoles') private maskHoles?: ElementRef<SVGGElement>;

  /** @description Starts the scene once the view exists. */
  ngAfterViewInit(): void {
    const path = this.pathRef?.nativeElement;
    if (path) this.start(path);
  }

  /** @description Stops the scene with the component. */
  ngOnDestroy(): void {
    this.stopScene?.();
    this.stopScene = null;
  }

  /**
   * @description Starts the scene: measures the line (now and whenever the size of the path
   *   changes - width, fonts, texts, a new language) and links the scroll of the path to render().
   *   Without motion the line is only drawn whole and every step stays visible.
   * @param path The .steps-path container.
   */
  private start(path: HTMLElement): void {
    const view = this.document.defaultView;
    if (this.stopScene || !view) return;
    // one measure per frame at most (resize, fonts, layout changes come in bursts)
    let frame = 0;
    const measureNow = () => {
      frame = 0;
      this.geometry = this.measure(path);
      this.render(this.progress);
    };
    const measure = () => {
      if (!frame) frame = view.requestAnimationFrame(measureNow);
    };
    const resize = typeof ResizeObserver === 'function' ? new ResizeObserver(() => measure()) : null;
    const itemsChange = this.items?.changes.subscribe(() => measure());
    const stop = () => {
      resize?.disconnect();
      itemsChange?.unsubscribe();
      view.removeEventListener('resize', measure);
      if (frame) view.cancelAnimationFrame(frame);
    };
    if (!this.motion.canReveal() || this.motion.isReduced()) {
      this.progress = 1;
      this.motion.outside(() => {
        measureNow();
        resize?.observe(path);
        if (!resize) view.addEventListener('resize', measure, { passive: true });
      });
      this.stopScene = stop;
      return;
    }
    path.classList.add('steps-path--live');
    this.motion.outside(() => {
      measureNow();
      resize?.observe(path);
      if (!resize) view.addEventListener('resize', measure, { passive: true });
    });
    const stopScroll = this.motion.linkScroll(path, ['start 0.62', 'end 0.62'], p => this.render(p));
    this.stopScene = () => {
      stopScroll();
      stop();
    };
  }

  /**
   * @description Measures the line (boxes relative to the container, read once – not per frame):
   *   from the top edge (connectTop) or from the heading pill, through the centre of every
   *   illustration (smooth S-curves; straight on phones, one column) to the station and on to the
   *   bottom edge (the next path continues there) – or it ends in the last illustration. The mask
   *   cuts it at the heading, the illustrations and the station. The curves are sampled in numbers
   *   (points + length so far) for the tip - no SVG geometry calls, one measure per layout change.
   * @param path The .steps-path container.
   * @returns The geometry, or null without illustrations / path elements.
   */
  private measure(path: HTMLElement): StepsGeometry | null {
    const ills = this.ills?.toArray() ?? [];
    const line = this.line?.nativeElement;
    const track = this.track?.nativeElement;
    if (!ills.length || !line || !track) return null;
    const box = path.getBoundingClientRect();
    const height = path.offsetHeight;
    const rel = (el: HTMLElement) => {
      const r = el.getBoundingClientRect();
      // the size from the layout (offsetWidth / Height ignore the scale of a hidden step)
      return { x: r.left - box.left + r.width / 2, y: r.top - box.top + r.height / 2, w: el.offsetWidth, h: el.offsetHeight };
    };
    const points = ills.map(ref => rel(ref.nativeElement));
    // the line runs behind the illustrations (seen through their empty parts) - only the texts
    // on it (chip, lead, station) get a gap
    const holes: { x: number; y: number; w: number; h: number }[] = [];
    const nodes = [...points];
    const head = this.headRef?.nativeElement;
    const chip = this.chipRef?.nativeElement;
    let headY: number | null = null;
    if (head && chip) {
      const c = rel(chip);
      holes.push(c);
      const lead = head.querySelector<HTMLElement>('.steps-head-lead');
      if (lead) holes.push(rel(lead));
      nodes.unshift(c);
      headY = c.y - c.h / 2;
    }
    const station = this.stationRef?.nativeElement.firstElementChild as HTMLElement | null | undefined;
    let stationY: number | null = null;
    if (station) {
      const st = rel(station);
      holes.push(st);
      nodes.push(st);
      stationY = st.y - st.h / 2;
    }
    this.cutOut(holes, box.width, height);
    const all = [
      ...(this.connectTop ? [{ x: nodes[0].x, y: 0 }] : []),
      ...nodes,
      ...(station ? [{ x: nodes[nodes.length - 1].x, y: height }] : []),
    ];
    let d = `M${all[0].x.toFixed(1)} ${all[0].y.toFixed(1)}`;
    const xs = [all[0].x];
    const ys = [all[0].y];
    const lens = [0];
    for (let i = 1; i < all.length; i++) {
      const a = all[i - 1];
      const b = all[i];
      const my = (a.y + b.y) / 2;
      d += ` C${a.x.toFixed(1)} ${my.toFixed(1)} ${b.x.toFixed(1)} ${my.toFixed(1)} ${b.x.toFixed(1)} ${b.y.toFixed(1)}`;
      // the same cubic curve sampled in numbers (control points a.x/my and b.x/my)
      for (let k = 1; k <= CURVE_SAMPLES; k++) {
        const t = k / CURVE_SAMPLES;
        const u = 1 - t;
        const x = u * u * u * a.x + 3 * u * u * t * a.x + 3 * u * t * t * b.x + t * t * t * b.x;
        const y = u * u * u * a.y + 3 * u * u * t * my + 3 * u * t * t * my + t * t * t * b.y;
        lens.push(lens[lens.length - 1] + Math.hypot(x - xs[xs.length - 1], y - ys[ys.length - 1]));
        xs.push(x);
        ys.push(y);
      }
    }
    line.setAttribute('d', d);
    track.setAttribute('d', d);
    const length = lens[lens.length - 1];
    line.style.strokeDasharray = `${length.toFixed(1)}`;
    // a step appears when the tip enters its illustration (its top edge)
    return { length, height, xs, ys, lens, centres: points.map(p => p.y - p.h / 2), headY, stationY };
  }

  /**
   * @description The mask of the line: the whole path area visible, a rounded hole around every
   *   illustration, the heading and the station - the line stops at their edge and the
   *   illustrations stay transparent.
   * @param boxes Centres and sizes of the cut-out boxes (px in the path).
   * @param width Width of the path.
   * @param height Height of the path.
   */
  private cutOut(boxes: { x: number; y: number; w: number; h: number }[], width: number, height: number): void {
    const area = this.maskArea?.nativeElement;
    const holes = this.maskHoles?.nativeElement;
    if (!area || !holes) return;
    area.setAttribute('width', String(Math.ceil(width) + 40));
    area.setAttribute('height', String(Math.ceil(height) + 40));
    const ns = 'http://www.w3.org/2000/svg';
    holes.replaceChildren(...boxes.map(b => {
      const rect = this.document.createElementNS(ns, 'rect');
      rect.setAttribute('x', (b.x - b.w / 2 - ILL_GAP).toFixed(1));
      rect.setAttribute('y', (b.y - b.h / 2 - ILL_GAP).toFixed(1));
      rect.setAttribute('width', (b.w + ILL_GAP * 2).toFixed(1));
      rect.setAttribute('height', (b.h + ILL_GAP * 2).toFixed(1));
      rect.setAttribute('rx', '24');
      return rect;
    }));
  }

  /**
   * @description One frame of the steps: the tip of the line is at progress × height; the line is
   *   drawn up to it (stroke-dashoffset), the dot sits on the tip, and every step whose illustration
   *   the tip has reached is shown (once).
   * @param p Smoothed progress of the section (0 = its top at 62 % of the viewport, 1 = its end there).
   */
  private render(p: number): void {
    this.progress = p;
    const g = this.geometry;
    const line = this.line?.nativeElement;
    if (!g || !line) return;
    const tipY = Math.max(0, Math.min(g.height, p * g.height));
    // first sample at or below the tip (y grows along the line), interpolated with the previous one
    let lo = 0;
    let hi = g.ys.length - 1;
    while (lo < hi) {
      const mid = (lo + hi) >> 1;
      if (g.ys[mid] < tipY) lo = mid + 1; else hi = mid;
    }
    const prev = Math.max(0, lo - 1);
    const span = g.ys[lo] - g.ys[prev];
    const k = span > 0 ? (tipY - g.ys[prev]) / span : 1;
    const drawn = g.lens[prev] + (g.lens[lo] - g.lens[prev]) * k;
    line.style.strokeDashoffset = (g.length - drawn).toFixed(1);
    const dot = this.dot?.nativeElement;
    if (dot) {
      const x = g.xs[prev] + (g.xs[lo] - g.xs[prev]) * k;
      dot.setAttribute('transform', `translate(${x.toFixed(1)} ${tipY.toFixed(1)})`);
      // only the path being drawn shows its dot: none before the start, none at the end (the
      // next path's dot takes over)
      dot.style.opacity = drawn > 0.5 && drawn < g.length - 1 ? '1' : '0';
    }
    const items = this.items?.toArray() ?? [];
    g.centres.forEach((top, i) => {
      if (!this.shown.has(i) && tipY > 0 && tipY >= top) {
        this.shown.add(i);
        items[i]?.nativeElement.classList.add('step--on');
      }
    });
    // the heading and the station appear in the same order as the line reaches them
    if (g.headY !== null && tipY >= g.headY - 40) this.headRef?.nativeElement.classList.add('steps-head--on');
    if (g.stationY !== null && tipY >= g.stationY - 20) this.stationRef?.nativeElement.classList.add('steps-station--on');
  }
}
