/**
 * @file growth-path.component.ts
 * @path src/app/apps/web/public/about-us/growth-path/growth-path.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description "Our journey" on the About page (design 2026-12, variant C - growth curve): a curve
 *   rising from the left through the milestones, drawn while the page scrolls (a dot on its tip);
 *   a dotted drop line leads from every point to its label under the chart. A point and its label
 *   light up when the tip reaches them; the last one ("Today") is the highest and filled.
 * @dependencies WebMotionService, path-sampling
 */
import {
  AfterViewInit, ChangeDetectionStrategy, Component, DOCUMENT, ElementRef, Input, OnDestroy,
  QueryList, ViewChild, ViewChildren, inject
} from '@angular/core';
import { WebMotionService } from '../../motion/web-motion.service';
import { Point, SampledLine, locate, smoothThrough } from '../path-sampling';

/**
 * @description Measured curve.
 * @param line The sampled curve (x grows along it).
 * @param points The milestone points.
 * @param endX x of the last point (the tip runs 0 → endX).
 */
interface Growth {
  line: SampledLine;
  points: Point[];
  endX: number;
}

/** Keys of the milestones (`about_us.milestones.<key>`), in time order. */
const KEYS = ['m1', 'm2', 'm3', 'm4'] as const;
/** Room above the highest and below the lowest point (px). */
const PAD_TOP = 40;
const PAD_BOTTOM = 50;

/**
 * @description Renders the chart and the labels and runs the drawing scene.
 * @usage `<app-growth-path [texts]="t?.milestones"></app-growth-path>`
 * @note The points sit above the centres of the label columns, so a straight drop line leads to
 *   each label; on a phone the labels stack under the chart and the drop lines are hidden.
 *   Without motion the curve is drawn whole and every milestone is lit. Measured once per layout
 *   change (ResizeObserver), never per frame; scroll through WebMotionService.linkScroll.
 */
@Component({
  selector: 'app-growth-path',
  standalone: true,
  templateUrl: './growth-path.component.html',
  styleUrls: ['../../shared-styles/theme.css', './growth-path.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class GrowthPathComponent implements AfterViewInit, OnDestroy {
  /** Texts of the section (`about_us.milestones`): m1–m4 with year, title, text. */
  @Input() texts: any;

  readonly keys = KEYS;

  private readonly motion = inject(WebMotionService);
  private readonly document = inject(DOCUMENT);

  @ViewChild('wrap') private wrapRef?: ElementRef<HTMLElement>;
  @ViewChild('chart') private chartRef?: ElementRef<HTMLElement>;
  @ViewChild('base') private base?: ElementRef<SVGPathElement>;
  @ViewChild('track') private track?: ElementRef<SVGPathElement>;
  @ViewChild('line') private lineRef?: ElementRef<SVGPathElement>;
  @ViewChild('dot') private dot?: ElementRef<SVGCircleElement>;
  @ViewChildren('point') private pointRefs?: QueryList<ElementRef<SVGGElement>>;
  @ViewChildren('drop') private dropRefs?: QueryList<ElementRef<SVGPathElement>>;
  @ViewChildren('item') private items?: QueryList<ElementRef<HTMLElement>>;

  private stopScene: (() => void) | null = null;
  private growth: Growth | null = null;
  private progress = 0;
  private readonly lit = new Set<number>();

  ngAfterViewInit(): void {
    const wrap = this.wrapRef?.nativeElement;
    const chart = this.chartRef?.nativeElement;
    if (wrap && chart) this.start(wrap, chart);
  }

  ngOnDestroy(): void {
    this.stopScene?.();
    this.stopScene = null;
  }

  /** Measures now and on every size change, then links the drawing to the scroll. */
  private start(wrap: HTMLElement, chart: HTMLElement): void {
    const view = this.document.defaultView;
    if (this.stopScene || !view) return;
    let frame = 0;
    const measureNow = () => {
      frame = 0;
      this.growth = this.measure(chart);
      this.render(this.progress);
    };
    const measure = () => {
      if (!frame) frame = view.requestAnimationFrame(measureNow);
    };
    const resize = typeof ResizeObserver === 'function' ? new ResizeObserver(() => measure()) : null;
    const live = this.motion.canReveal() && !this.motion.isReduced();
    if (!live) this.progress = 1;
    else wrap.classList.add('growth--live');
    this.motion.outside(() => {
      measureNow();
      resize?.observe(chart);
      if (!resize) view.addEventListener('resize', measure, { passive: true });
    });
    const stopScroll = live
      ? this.motion.linkScroll(chart, ['start 0.85', 'end 0.55'], p => this.render(p))
      : () => {};
    this.stopScene = () => {
      stopScroll();
      resize?.disconnect();
      view.removeEventListener('resize', measure);
      if (frame) view.cancelAnimationFrame(frame);
    };
  }

  /** Builds the curve for the current size of the chart. */
  private measure(chart: HTMLElement): Growth | null {
    const width = chart.clientWidth;
    const height = chart.clientHeight;
    const track = this.track?.nativeElement;
    const line = this.lineRef?.nativeElement;
    if (!width || !height || !track || !line) return null;
    const n = KEYS.length;
    // above the centres of the label columns, rising evenly from the bottom to the top
    const points = KEYS.map((_, i) => ({
      x: ((i + 0.5) / n) * width,
      y: height - PAD_BOTTOM - (i / (n - 1)) * (height - PAD_BOTTOM - PAD_TOP),
    }));
    const sampled = smoothThrough({ x: 0, y: height - 10 }, points);
    track.setAttribute('d', sampled.d);
    line.setAttribute('d', sampled.d);
    line.style.strokeDasharray = `${sampled.length.toFixed(1)}`;
    this.base?.nativeElement.setAttribute('d', `M0 ${height - 0.5}H${width}`);
    this.dropRefs?.forEach((ref, i) => ref.nativeElement.setAttribute('d', `M${points[i].x.toFixed(1)} ${(points[i].y + 14).toFixed(1)}V${height}`));
    this.pointRefs?.forEach((ref, i) => ref.nativeElement.setAttribute('transform', `translate(${points[i].x.toFixed(1)} ${points[i].y.toFixed(1)})`));
    return { line: sampled, points, endX: points[n - 1].x };
  }

  /** One frame: the curve drawn up to the tip, the dot, the lit milestones. */
  private render(p: number): void {
    this.progress = p;
    const g = this.growth;
    const line = this.lineRef?.nativeElement;
    if (!g || !line) return;
    const tipX = Math.max(0, Math.min(1, p)) * g.endX;
    const [a, b, k] = locate(g.line.xs, tipX);
    const drawn = g.line.lens[a] + (g.line.lens[b] - g.line.lens[a]) * k;
    line.style.strokeDashoffset = (g.line.length - drawn).toFixed(1);
    const dot = this.dot?.nativeElement;
    if (dot) {
      const y = g.line.ys[a] + (g.line.ys[b] - g.line.ys[a]) * k;
      dot.setAttribute('transform', `translate(${tipX.toFixed(1)} ${y.toFixed(1)})`);
      // the dot leads the line; at the last point the filled "Today" takes over
      dot.style.opacity = tipX > 0.5 && tipX < g.endX - 1 ? '1' : '0';
    }
    const points = this.pointRefs?.toArray() ?? [];
    const items = this.items?.toArray() ?? [];
    g.points.forEach((pt, i) => {
      if (!this.lit.has(i) && tipX > 0 && tipX >= pt.x - 1) {
        this.lit.add(i);
        points[i]?.nativeElement.classList.add('growth-point--on');
        items[i]?.nativeElement.classList.add('growth-item--on');
      }
    });
  }
}
