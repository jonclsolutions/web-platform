/**
 * @file service-circuit.component.ts
 * @path src/app/apps/web/public/about-us/service-circuit/service-circuit.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description "What we do" on the About us page (design 2026-12, variant B - a circuit): a thin
 *   grey line joins the pictures of the service rows like a printed circuit - down from the
 *   middle of the bottom edge of one picture, across with rounded corners, down to the middle of
 *   the top edge of the next one - with square "solder pads" where it touches a picture. Once it
 *   shows, the line draws itself; then a short lime pulse runs along each segment now and then.
 *   Decoration only (aria-hidden). In one column (up to 860 px) it is not shown.
 * @dependencies WebMotionService
 */
import {
  AfterViewInit, ChangeDetectionStrategy, ChangeDetectorRef, Component, DOCUMENT, ElementRef, Input, OnDestroy, inject
} from '@angular/core';
import { WebMotionService } from '../../motion/web-motion.service';

/** One segment between two pictures: its path, its length and the pads at its ends. */
export interface CircuitSegment {
  d: string;
  length: number;
  pads: { x: number; y: number }[];
}

/** One column layout of the rows (the circuit is hidden there, see the CSS). */
const NARROW_MAX = 860;
/** Radius of the corners of the line. */
const CORNER = 18;

/**
 * @description Measures the pictures of the rows (the parent of the host) and draws the circuit.
 * @usage As the first child of the rows: `<div class="rows"><app-service-circuit
 *   media=".about-service-media"></app-service-circuit> … rows … </div>`.
 * @note Measured from the layout (offsetLeft / offsetTop, so the tilt of the pictures does not
 *   move it) on every resize of the rows. Without motion the line is drawn at once and no pulse runs.
 */
@Component({
  selector: 'app-service-circuit',
  standalone: true,
  template: `
    <svg class="circuit" [attr.width]="width" [attr.height]="height" [attr.viewBox]="'0 0 ' + width + ' ' + height"
         aria-hidden="true" focusable="false">
      @for (segment of segments; track $index; let i = $index) {
        <path class="circuit-line" [attr.d]="segment.d" [style.--len]="segment.length" [style.--i]="i"></path>
        <path class="circuit-pulse" [attr.d]="segment.d" [style.--len]="segment.length" [style.--i]="i"></path>
        @for (pad of segment.pads; track $index) {
          <rect class="circuit-pad" [attr.x]="pad.x - 6" [attr.y]="pad.y - 6" width="12" height="12" rx="3"
                [style.--i]="i"></rect>
        }
      }
    </svg>
  `,
  styleUrls: ['../../shared-styles/theme.css', './service-circuit.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ServiceCircuitComponent implements AfterViewInit, OnDestroy {
  /** Selector of the pictures inside the parent of the host. */
  @Input() media = '.about-service-media';

  segments: CircuitSegment[] = [];
  width = 0;
  height = 0;

  private readonly host = inject(ElementRef<HTMLElement>);
  private readonly motion = inject(WebMotionService);
  private readonly cdr = inject(ChangeDetectorRef);
  private readonly document = inject(DOCUMENT);
  private resize: ResizeObserver | null = null;
  private stopVisible: (() => void) | null = null;
  private frame = 0;

  ngAfterViewInit(): void {
    const host = this.host.nativeElement as HTMLElement;
    const rows = host.parentElement;
    if (!rows || !this.document.defaultView) return;
    this.measure();
    if (typeof ResizeObserver === 'function') {
      this.motion.outside(() => {
        this.resize = new ResizeObserver(() => this.schedule());
        this.resize.observe(rows);
      });
    }
    if (!this.motion.canReveal() || this.motion.isReduced()) {
      host.classList.add('circuit--on');
      return;
    }
    host.classList.add('circuit--live');
    this.stopVisible = this.motion.whenVisible(rows, 0.15, () => host.classList.add('circuit--on'));
  }

  ngOnDestroy(): void {
    this.resize?.disconnect();
    this.stopVisible?.();
    if (this.frame) this.document.defaultView?.cancelAnimationFrame(this.frame);
  }

  /** @description Measures again in the next frame (one measurement per frame). */
  private schedule(): void {
    const view = this.document.defaultView;
    if (!view || this.frame) return;
    this.frame = view.requestAnimationFrame(() => {
      this.frame = 0;
      this.measure();
    });
  }

  /**
   * @description Reads the boxes of the pictures relative to the rows and builds the segments.
   */
  measure(): void {
    const rows = (this.host.nativeElement as HTMLElement).parentElement;
    const view = this.document.defaultView;
    if (!rows || !view) return;
    const boxes = Array.from(rows.querySelectorAll<HTMLElement>(this.media)).map(el => ServiceCircuitComponent.box(el, rows));
    const narrow = view.innerWidth <= NARROW_MAX;
    this.width = rows.offsetWidth;
    this.height = rows.offsetHeight;
    this.segments = narrow ? [] : ServiceCircuitComponent.segments(boxes);
    this.cdr.detectChanges();
  }

  /**
   * @description Box of an element in the coordinates of an ancestor, from the layout offsets
   *   (transforms such as the tilt of the pictures are ignored).
   * @param el The element.
   * @param ancestor The ancestor (the rows).
   * @returns {x, y, w, h}.
   */
  static box(el: HTMLElement, ancestor: HTMLElement): { x: number; y: number; w: number; h: number } {
    // the rows are position: relative (about-us CSS), so the offset-parent chain ends at them
    let x = 0;
    let y = 0;
    let node: HTMLElement | null = el;
    while (node && node !== ancestor) {
      x += node.offsetLeft;
      y += node.offsetTop;
      node = node.offsetParent as HTMLElement | null;
    }
    return { x, y, w: el.offsetWidth, h: el.offsetHeight };
  }

  /**
   * @description Segments of the circuit: from the middle of the bottom edge of a picture down,
   *   across (rounded corners) and down to the middle of the top edge of the next one.
   * @param boxes Boxes of the pictures, in order.
   * @returns One segment per pair of neighbouring pictures.
   */
  static segments(boxes: { x: number; y: number; w: number; h: number }[]): CircuitSegment[] {
    const out: CircuitSegment[] = [];
    for (let i = 0; i < boxes.length - 1; i++) {
      const a = boxes[i];
      const b = boxes[i + 1];
      const x1 = Math.round(a.x + a.w / 2);
      const y1 = Math.round(a.y + a.h);
      const x2 = Math.round(b.x + b.w / 2);
      const y2 = Math.round(b.y);
      const mid = Math.round((y1 + y2) / 2);
      const dx = x2 - x1;
      const r = Math.max(0, Math.min(CORNER, Math.abs(dx) / 2, (y2 - y1) / 2));
      const s = Math.sign(dx) || 1;
      const d = r > 0 && dx !== 0
        ? `M${x1} ${y1}V${mid - r}Q${x1} ${mid} ${x1 + s * r} ${mid}H${x2 - s * r}Q${x2} ${mid} ${x2} ${mid + r}V${y2}`
        : `M${x1} ${y1}V${y2}`;
      const length = Math.round(Math.abs(dx) + Math.abs(y2 - y1));
      out.push({ d, length, pads: [{ x: x1, y: y1 }, { x: x2, y: y2 }] });
    }
    return out;
  }
}
