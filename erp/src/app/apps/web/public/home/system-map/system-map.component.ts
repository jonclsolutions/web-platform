/**
 * @file system-map.component.ts
 * @path src/app/apps/web/public/home/system-map/system-map.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description "What our systems contain" on the home page (design 2026-12, variant A - system
 *   map): a lime chip "Your system" in the middle, the 8 standard features as cards on both sides,
 *   each joined to the chip by a dashed branch (as the contact network). When the map shows, the
 *   branches draw themselves from the chip outwards, row by row, and each card lights up when its
 *   branch reaches it. Narrow: the chip on top, the cards under it, the branches as a tree on the left.
 * @dependencies WebMotionService, WebIconComponent
 */
import {
  AfterViewInit, ChangeDetectionStrategy, Component, DOCUMENT, ElementRef, Input, OnChanges,
  OnDestroy, QueryList, ViewChild, ViewChildren, inject
} from '@angular/core';
import { WebMotionService } from '../../motion/web-motion.service';
import { WebIconComponent, WebIconName } from '../../components/web-icon/web-icon.component';

/** Label and description of one feature (translations home.sys_features.<key>). */
interface FeatureText {
  label?: string;
  desc?: string;
}

/** Texts of the section (translations home.sys_features). */
export type SystemMapTexts = Record<string, FeatureText | string | undefined> | null | undefined;

/** One feature card: translation key, icon, side of the chip in the wide layout. */
interface Feature {
  key: string;
  icon: WebIconName;
  side: 'left' | 'right';
}

/** The features: security and administration on the left, connections and care on the right. */
const FEATURES: readonly Feature[] = [
  { key: 'auth', icon: 'key', side: 'left' },
  { key: 'attack_protection', icon: 'shield', side: 'left' },
  { key: 'seo', icon: 'list', side: 'left' },          // logging (historic key)
  { key: 'middleware', icon: 'layout', side: 'left' }, // administration (historic key)
  { key: 'integrations', icon: 'plug', side: 'right' },
  { key: 'responsive', icon: 'devices', side: 'right' },
  { key: 'documentation', icon: 'doc', side: 'right' },
  { key: 'support', icon: 'lifebuoy', side: 'right' },
];

/** Width of the layout with the chip in the middle (below it the tree going down). */
const WIDE_MIN = 1024;
let maskCounter = 0;

/**
 * @description Renders the system map and draws it once when it shows.
 * @usage `<app-system-map [texts]="t?.sys_features"></app-system-map>`
 * @note Measured once per layout change (ResizeObserver); drawing = a CSS transition of the mask
 *   strokes (stroke-dashoffset, delayed per branch through --i) and of the card borders. Without
 *   motion everything is drawn and lit at once. The cards are a list (ul > li) in reading order.
 */
@Component({
  selector: 'app-system-map',
  standalone: true,
  imports: [WebIconComponent],
  templateUrl: './system-map.component.html',
  styleUrls: ['../../shared-styles/theme.css', './system-map.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SystemMapComponent implements AfterViewInit, OnChanges, OnDestroy {
  /** Texts of the section: hub, hub_note and per feature {label, desc}. */
  @Input() texts: SystemMapTexts = null;

  readonly features = FEATURES;
  readonly maskId = `map-mask-${++maskCounter}`;

  private readonly motion = inject(WebMotionService);
  private readonly document = inject(DOCUMENT);

  @ViewChild('wrap') private wrapRef?: ElementRef<HTMLElement>;
  @ViewChild('hubChip') private hubRef?: ElementRef<HTMLElement>;
  @ViewChildren('card') private cards?: QueryList<ElementRef<HTMLElement>>;
  @ViewChildren('branch') private branches?: QueryList<ElementRef<SVGPathElement>>;
  @ViewChildren('reveal') private reveals?: QueryList<ElementRef<SVGPathElement>>;
  @ViewChildren('end') private ends?: QueryList<ElementRef<SVGCircleElement>>;

  private resize: ResizeObserver | null = null;
  private stopVisible: (() => void) | null = null;
  private frame = 0;
  private drawn = false;

  /**
   * @description Label or description of a feature.
   * @param key Translation key of the feature.
   * @param field 'label' or 'desc'.
   * @returns The text ('' while the texts load).
   */
  text(key: string, field: keyof FeatureText): string {
    const item = this.texts?.[key];
    return typeof item === 'object' && item ? item[field] ?? '' : '';
  }

  /**
   * @description A plain text of the section (hub, hub_note).
   * @param key Translation key.
   * @returns The text ('' while the texts load).
   */
  plain(key: string): string {
    const value = this.texts?.[key];
    return typeof value === 'string' ? value : '';
  }

  ngOnChanges(): void {
    this.schedule();
  }

  ngAfterViewInit(): void {
    const wrap = this.wrapRef?.nativeElement;
    if (!wrap || !this.document.defaultView) return;
    this.motion.outside(() => {
      this.measure();
      if (typeof ResizeObserver === 'function') {
        this.resize = new ResizeObserver(() => this.schedule());
        this.resize.observe(wrap);
        this.cards?.forEach(card => this.resize?.observe(card.nativeElement));
      }
    });
    if (!this.motion.canReveal() || this.motion.isReduced()) {
      this.draw(false);
      return;
    }
    wrap.classList.add('map--live');
    this.stopVisible = this.motion.whenVisible(wrap, 0.25, () => this.draw(true));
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

  /** Builds the branches from the positions of the chip and the cards. */
  private measure(): void {
    const wrap = this.wrapRef?.nativeElement;
    const hub = this.hubRef?.nativeElement;
    const cards = this.cards?.toArray().map(ref => ref.nativeElement) ?? [];
    const branches = this.branches?.toArray().map(ref => ref.nativeElement) ?? [];
    const reveals = this.reveals?.toArray().map(ref => ref.nativeElement) ?? [];
    const ends = this.ends?.toArray().map(ref => ref.nativeElement) ?? [];
    if (!wrap || !hub || !cards.length) return;
    const wide = (this.document.defaultView?.innerWidth ?? 0) >= WIDE_MIN;
    const box = wrap.getBoundingClientRect();
    const rect = (el: Element) => {
      const r = el.getBoundingClientRect();
      return { l: r.left - box.left, r: r.right - box.left, t: r.top - box.top, b: r.bottom - box.top, m: (r.top + r.bottom) / 2 - box.top };
    };
    const h = rect(hub);
    const rows = { left: 0, right: 0 };
    cards.forEach((card, i) => {
      const c = rect(card);
      const feature = this.features[i];
      let d: string;
      let end: { x: number; y: number };
      let order: number;
      if (wide) {
        const left = feature.side === 'left';
        const x1 = left ? h.l : h.r;
        const x2 = left ? c.r : c.l;
        const mx = (x1 + x2) / 2;
        d = `M${x1.toFixed(1)} ${h.m.toFixed(1)} C${mx.toFixed(1)} ${h.m.toFixed(1)} ${mx.toFixed(1)} ${c.m.toFixed(1)} ${x2.toFixed(1)} ${c.m.toFixed(1)}`;
        end = { x: x2, y: c.m };
        order = rows[feature.side]++; // row by row, both sides together
      } else {
        const x = h.l + 22;
        d = `M${x.toFixed(1)} ${h.b.toFixed(1)} V${(c.t + 26).toFixed(1)} Q${x.toFixed(1)} ${(c.t + 38).toFixed(1)} ${(x + 12).toFixed(1)} ${(c.t + 38).toFixed(1)} H${c.l.toFixed(1)}`;
        end = { x: c.l, y: c.t + 38 };
        order = i;
      }
      card.style.setProperty('--i', String(order));
      this.setPath(branches[i], reveals[i], d, order);
      ends[i]?.setAttribute('cx', end.x.toFixed(1));
      ends[i]?.setAttribute('cy', end.y.toFixed(1));
      ends[i]?.style.setProperty('--i', String(order));
    });
  }

  /** Path data of a branch and of its mask stroke, the dash of the mask = its length. */
  private setPath(branch: SVGPathElement | undefined, reveal: SVGPathElement | undefined, d: string, order: number): void {
    if (!branch || !reveal) return;
    branch.setAttribute('d', d);
    reveal.setAttribute('d', d);
    const length = typeof reveal.getTotalLength === 'function' ? reveal.getTotalLength() : 0;
    reveal.style.strokeDasharray = `${length.toFixed(1)} ${(length + 10).toFixed(1)}`;
    reveal.style.setProperty('--len', `${length.toFixed(1)}px`);
    reveal.style.setProperty('--i', String(order));
  }

  /** Draws the map (once). */
  private draw(animated: boolean): void {
    if (this.drawn) return;
    const view = this.document.defaultView;
    const go = () => {
      this.drawn = true;
      this.wrapRef?.nativeElement.classList.add('map--on');
    };
    if (!animated || !view) {
      go();
      return;
    }
    // two frames: the hidden start (measured branches, offset = length) is painted first
    this.frame = view.requestAnimationFrame(() => {
      this.measure();
      this.frame = view.requestAnimationFrame(() => {
        this.frame = 0;
        go();
      });
    });
  }
}
