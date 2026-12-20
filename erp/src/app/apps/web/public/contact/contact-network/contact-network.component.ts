/**
 * @file contact-network.component.ts
 * @path src/app/apps/web/public/contact/contact-network/contact-network.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The ways to reach us on the Contact page (design 2026-12, variant C - contact
 *   network): the company as a chip in the middle, dashed branches to the e-mail, the phone and
 *   the form. When the page shows, the branches draw themselves; the branch of the form runs on
 *   across the divider into the form card, up along its left edge to the card heading, and a dot
 *   rides it. The form chip is only a label (the branch shows where the form is).
 * @dependencies WebMotionService, WebIconComponent
 */
import {
  AfterViewInit, ChangeDetectionStrategy, Component, DOCUMENT, ElementRef, Input, OnChanges,
  OnDestroy, QueryList, ViewChild, ViewChildren, inject
} from '@angular/core';
import { WebMotionService } from '../../motion/web-motion.service';
import { WebIconComponent, WebIconName } from '../../components/web-icon/web-icon.component';

/** One way to reach us. */
export interface NetworkItem {
  key: 'email' | 'phone' | 'form';
  icon: WebIconName;
  label: string;
  /** Link (mailto: / tel:); none for the form. */
  href?: string;
}

/** Width of the layout with the branches to the right (below it a tree going down). */
const WIDE_MIN = 769;
/** Room kept between the chips and the form card (the branch to the form crosses it). */
const CARD_GAP = 24;
/** Room kept between the chips and the right edge of the panel (the divider). */
const BOUND_GAP = 16;
/** Least width of a chip beside the company chip; below it the chips go under it (stacked). */
const CHIP_MIN = 160;
/** Corner radius of the branch of the form (px). */
const CORNER = 14;
/** Gap between the end of the branch of the form and the card heading (px). */
const HEAD_GAP = 10;

let maskCounter = 0;

/**
 * @description Path through the points with straight segments and rounded corners.
 * @param pts The points (at least two).
 * @returns Path data.
 */
function rounded(pts: { x: number; y: number }[]): string {
  let d = `M${pts[0].x.toFixed(1)} ${pts[0].y.toFixed(1)}`;
  for (let i = 1; i < pts.length - 1; i++) {
    const [a, c, b] = [pts[i - 1], pts[i], pts[i + 1]];
    const inLen = Math.hypot(c.x - a.x, c.y - a.y) || 1;
    const outLen = Math.hypot(b.x - c.x, b.y - c.y) || 1;
    const r = Math.min(CORNER, inLen / 2, outLen / 2);
    const from = { x: c.x - ((c.x - a.x) / inLen) * r, y: c.y - ((c.y - a.y) / inLen) * r };
    const to = { x: c.x + ((b.x - c.x) / outLen) * r, y: c.y + ((b.y - c.y) / outLen) * r };
    d += ` L${from.x.toFixed(1)} ${from.y.toFixed(1)} Q${c.x.toFixed(1)} ${c.y.toFixed(1)} ${to.x.toFixed(1)} ${to.y.toFixed(1)}`;
  }
  const last = pts[pts.length - 1];
  return `${d} L${last.x.toFixed(1)} ${last.y.toFixed(1)}`;
}

/**
 * @description Renders the network and draws it once when it shows.
 * @usage `<app-contact-network [hub]="name" [items]="items" [target]="formCard" [bound]="panelLeft"></app-contact-network>`
 * @note Wide (> 768 px): branches to the right, the branch of the form ends at the heading of
 *   `target` (`.card-title`, else its left edge). Narrow: a tree going down on the left of the
 *   chips, no branch across (the form is right below). Measured once per layout change
 *   (ResizeObserver); drawing = a CSS transition of the mask stroke (stroke-dashoffset) and of
 *   the dot along the same path (offset-distance). Without motion everything is drawn at once.
 */
@Component({
  selector: 'app-contact-network',
  standalone: true,
  imports: [WebIconComponent],
  templateUrl: './contact-network.component.html',
  styleUrls: ['./contact-network.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ContactNetworkComponent implements AfterViewInit, OnChanges, OnDestroy {
  /** Text of the middle chip (company name). */
  @Input() hub = '';
  /** The ways to reach us, from top to bottom (the form included). */
  @Input() items: NetworkItem[] = [];
  /** Form card the branch of the form leads to. */
  @Input() target: HTMLElement | null = null;
  /** Panel the network sits in: the chips beside the company chip end BOUND_GAP before its right edge. */
  @Input() bound: HTMLElement | null = null;

  readonly maskId = `net-mask-${++maskCounter}`;

  private readonly motion = inject(WebMotionService);
  private readonly document = inject(DOCUMENT);

  @ViewChild('wrap') private wrapRef?: ElementRef<HTMLElement>;
  @ViewChild('hubChip') private hubRef?: ElementRef<HTMLElement>;
  @ViewChild('dot') private dot?: ElementRef<HTMLElement>;
  @ViewChildren('chip') private chips?: QueryList<ElementRef<HTMLElement>>;
  @ViewChildren('branch') private branches?: QueryList<ElementRef<SVGPathElement>>;
  @ViewChildren('reveal') private reveals?: QueryList<ElementRef<SVGPathElement>>;
  @ViewChild('formBranch') private formBranch?: ElementRef<SVGPathElement>;
  @ViewChild('formReveal') private formReveal?: ElementRef<SVGPathElement>;

  private resize: ResizeObserver | null = null;
  private stopVisible: (() => void) | null = null;
  private frame = 0;
  private drawn = false;
  /** Window width at which the chips did not fit beside the company chip (stacked), else null. */
  private stackedAt: number | null = null;

  ngOnChanges(): void {
    this.stackedAt = null; // new texts: decide again whether the chips fit
    this.schedule();
  }

  ngAfterViewInit(): void {
    const wrap = this.wrapRef?.nativeElement;
    const view = this.document.defaultView;
    if (!wrap || !view) return;
    this.motion.outside(() => {
      this.measure();
      if (typeof ResizeObserver === 'function') {
        this.resize = new ResizeObserver(() => this.schedule());
        this.resize.observe(wrap);
        if (this.target) this.resize.observe(this.target);
        // the chips too: a longer text (e-mail, name) changes only their width
        if (this.hubRef) this.resize.observe(this.hubRef.nativeElement);
        this.chips?.forEach(chip => this.resize?.observe(chip.nativeElement));
      }
    });
    if (!this.motion.canReveal() || this.motion.isReduced()) {
      this.draw(false);
      return;
    }
    wrap.classList.add('net--live');
    this.stopVisible = this.motion.whenVisible(wrap, 0.3, () => this.draw(true));
  }

  ngOnDestroy(): void {
    this.resize?.disconnect();
    this.stopVisible?.();
    if (this.frame) this.document.defaultView?.cancelAnimationFrame(this.frame);
  }

  /** One measure per frame at most. */
  private schedule(): void {
    const view = this.document.defaultView;
    if (!view || this.frame || !this.wrapRef) return;
    this.frame = view.requestAnimationFrame(() => {
      this.frame = 0;
      this.measure();
    });
  }

  /**
   * @description Width the chips beside the company chip may take: up to CARD_GAP before the left
   *   edge of the form card (the branch to the form crosses there) and BOUND_GAP before the right
   *   edge of the panel (the divider), or the network without them.
   * @param wrap The network element.
   * @param chips The chips of the ways to reach us.
   * @returns The width in px.
   */
  private chipRoom(wrap: HTMLElement, chips: HTMLElement[]): number {
    const left = Math.min(...chips.map(chip => chip.getBoundingClientRect().left));
    const limits = [
      this.target ? this.target.getBoundingClientRect().left - CARD_GAP : wrap.getBoundingClientRect().right,
    ];
    if (this.bound) limits.push(this.bound.getBoundingClientRect().right - BOUND_GAP);
    return Math.min(...limits) - left;
  }

  /** Builds the branches from the positions of the chips (and of the card). */
  private measure(): void {
    const wrap = this.wrapRef?.nativeElement;
    const hub = this.hubRef?.nativeElement;
    const chips = this.chips?.toArray().map(ref => ref.nativeElement) ?? [];
    const branches = this.branches?.toArray().map(ref => ref.nativeElement) ?? [];
    const reveals = this.reveals?.toArray().map(ref => ref.nativeElement) ?? [];
    if (!wrap || !hub || !chips.length) return;
    // the layout follows the page (the window decides); beside the company chip the chips may be as
    // wide as the room up to the form card (a long e-mail wraps in its chip), and only when less than
    // CHIP_MIN is left the narrow layout (.net--stack) - decided once per window width / texts
    const width = this.document.defaultView?.innerWidth ?? 0;
    let wide = width >= WIDE_MIN;
    if (this.stackedAt !== width) {
      this.stackedAt = null;
      wrap.classList.remove('net--stack');
      wrap.style.removeProperty('--net-chip-max');
      if (wide) {
        // beside the company chip a long e-mail wraps inside its chip, up to the card
        const room = this.chipRoom(wrap, chips);
        if (room >= CHIP_MIN) {
          wrap.style.setProperty('--net-chip-max', `${Math.floor(room)}px`);
        } else {
          wrap.classList.add('net--stack');
          this.stackedAt = width;
        }
      }
    }
    if (this.stackedAt !== null) wide = false;
    const box = wrap.getBoundingClientRect();
    const rect = (el: Element) => {
      const r = el.getBoundingClientRect();
      return { l: r.left - box.left, r: r.right - box.left, t: r.top - box.top, b: r.bottom - box.top, m: (r.top + r.bottom) / 2 - box.top };
    };
    const h = rect(hub);
    chips.forEach((chip, i) => {
      const c = rect(chip);
      let d: string;
      if (wide) {
        const mx = (h.r + c.l) / 2;
        d = `M${h.r.toFixed(1)} ${h.m.toFixed(1)} C${mx.toFixed(1)} ${h.m.toFixed(1)} ${mx.toFixed(1)} ${c.m.toFixed(1)} ${c.l.toFixed(1)} ${c.m.toFixed(1)}`;
      } else {
        const x = h.l + 20;
        d = `M${x.toFixed(1)} ${h.b.toFixed(1)} V${(c.m - 12).toFixed(1)} Q${x.toFixed(1)} ${c.m.toFixed(1)} ${(x + 12).toFixed(1)} ${c.m.toFixed(1)} H${c.l.toFixed(1)}`;
      }
      this.setPath(branches[i], reveals[i], d);
    });
    // across the divider: from the form chip into the card, up along its left edge to the heading
    const formIndex = this.items.findIndex(item => item.key === 'form');
    let formPath = '';
    if (wide && formIndex >= 0 && this.target && chips[formIndex]) {
      const f = rect(chips[formIndex]);
      const card = rect(this.target);
      const title = this.target.querySelector('.card-title');
      if (title) {
        const t = rect(title);
        const x = (card.l + t.l) / 2;
        formPath = rounded([{ x: f.r, y: f.m }, { x, y: f.m }, { x, y: t.m }, { x: t.l - HEAD_GAP, y: t.m }]);
      } else {
        formPath = `M${f.r.toFixed(1)} ${f.m.toFixed(1)} H${card.l.toFixed(1)}`;
      }
    }
    this.setPath(this.formBranch?.nativeElement, this.formReveal?.nativeElement, formPath);
    const dot = this.dot?.nativeElement;
    if (dot) {
      dot.style.display = formPath ? '' : 'none';
      dot.style.setProperty('offset-path', formPath ? `path("${formPath}")` : 'none');
    }
  }

  /** Path data of a branch and of its mask stroke, the dash of the mask = its length. */
  private setPath(branch: SVGPathElement | undefined, reveal: SVGPathElement | undefined, d: string): void {
    if (!branch || !reveal) return;
    branch.setAttribute('d', d);
    reveal.setAttribute('d', d);
    const length = d && typeof reveal.getTotalLength === 'function' ? reveal.getTotalLength() : 0;
    reveal.style.strokeDasharray = `${length.toFixed(1)} ${(length + 10).toFixed(1)}`;
    reveal.style.setProperty('--len', `${length.toFixed(1)}px`);
  }

  /** Draws the network (once). */
  private draw(animated: boolean): void {
    if (this.drawn) return;
    const view = this.document.defaultView;
    const go = () => {
      this.drawn = true;
      this.wrapRef?.nativeElement.classList.add('net--on');
    };
    if (!animated || !view) {
      go();
      return;
    }
    // two frames: the hidden start (measured branches, offset = length) is painted first, so the
    // transition has somewhere to start from
    this.frame = view.requestAnimationFrame(() => {
      this.measure();
      this.frame = view.requestAnimationFrame(() => {
        this.frame = 0;
        go();
      });
    });
  }
}
