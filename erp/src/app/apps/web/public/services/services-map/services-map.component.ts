/**
 * @file services-map.component.ts
 * @path src/app/apps/web/public/services/services-map/services-map.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description "What we build for you" on the Services page (design 2026-12, variant A3 - the
 *   service tree with a detail): a lime chip "Our services" branches by dashed lines into a chip
 *   per service (web presentation, web application, desktop and mobile application, system
 *   audit); a branch leads from the chosen chip into a panel with its detail (description,
 *   tags, what the project includes - from the scope table - or the audit button). Web
 *   application is open by default. Narrow: the chips under the hub as a tree, the panel right
 *   under the chosen chip.
 * @dependencies WebMotionService, WebIconComponent, RouterLink
 */
import {
  AfterViewInit, ChangeDetectionStrategy, ChangeDetectorRef, Component, DOCUMENT, ElementRef, Input,
  OnChanges, OnDestroy, QueryList, ViewChild, ViewChildren, inject
} from '@angular/core';
import { RouterLink } from '@angular/router';
import { WebMotionService } from '../../motion/web-motion.service';
import { WebIconComponent, WebIconName } from '../../components/web-icon/web-icon.component';

/** One service of the tree (built by the Services page from its translations). */
export interface ServiceItem {
  /** Id (scope table package id, or 'audit'). */
  key: string;
  icon: WebIconName;
  name: string;
  description: string;
  /** What the project includes (scope table rows; '(by project)' where it depends). */
  includes: string[];
  /** Short tags under the description (what it is / platforms). */
  tags: string[];
  /** Button instead of the list (audit): label + contact topic. */
  cta?: { label: string; type: string };
}

/** Width of the layout with the chips in one row (below it the tree going down). */
const WIDE_MIN = 1024;
let mapCounter = 0;

/**
 * @description Renders the service tree, draws it once when it shows and switches the detail.
 * @usage `<app-services-map [hub]="t.offer.hub" [items]="offerItems" [more]="t.offer.more"
 *   [scope]="pricingSection"></app-services-map>`
 * @note Measured once per layout change (ResizeObserver). The chips are buttons (aria-expanded,
 *   aria-controls -> the panel, a region named by the chosen chip). Switching: the branch to the
 *   panel draws again and the new content fades in; without motion all at once.
 */
@Component({
  selector: 'app-services-map',
  standalone: true,
  imports: [WebIconComponent, RouterLink],
  templateUrl: './services-map.component.html',
  styleUrls: ['../../shared-styles/theme.css', './services-map.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ServicesMapComponent implements AfterViewInit, OnChanges, OnDestroy {
  /** Text of the hub chip ("Our services"). */
  @Input() hub = '';
  /** The services, in the order of the chips. */
  @Input() items: ServiceItem[] = [];
  /** Key of the service open at first. */
  @Input() initial = 'web-app';
  /** Link text to the scope table ("What the project includes"); empty = no link. */
  @Input() more = '';
  /** The scope table the link scrolls to. */
  @Input() scope: HTMLElement | null = null;

  readonly uid = `svc-map-${++mapCounter}`;
  /** Key of the chosen service. */
  active = '';

  private readonly motion = inject(WebMotionService);
  private readonly document = inject(DOCUMENT);
  private readonly cdr = inject(ChangeDetectorRef);

  @ViewChild('wrap') private wrapRef?: ElementRef<HTMLElement>;
  @ViewChild('hubChip') private hubRef?: ElementRef<HTMLElement>;
  @ViewChild('panel') private panelRef?: ElementRef<HTMLElement>;
  @ViewChild('link') private linkRef?: ElementRef<SVGPathElement>;
  @ViewChild('linkReveal') private linkRevealRef?: ElementRef<SVGPathElement>;
  @ViewChild('linkEnd') private linkEndRef?: ElementRef<SVGCircleElement>;
  @ViewChildren('chip') private chips?: QueryList<ElementRef<HTMLElement>>;
  @ViewChildren('branch') private branches?: QueryList<ElementRef<SVGPathElement>>;
  @ViewChildren('reveal') private reveals?: QueryList<ElementRef<SVGPathElement>>;

  private resize: ResizeObserver | null = null;
  private stopVisible: (() => void) | null = null;
  private frame = 0;
  private switchFrame = 0;
  private drawn = false;

  /** The chosen service (or the first one). */
  get current(): ServiceItem | undefined {
    return this.items.find(item => item.key === this.active) ?? this.items[0];
  }

  /** Index of the chosen service (its place in the narrow layout). */
  get activeIndex(): number {
    return Math.max(0, this.items.findIndex(item => item.key === this.current?.key));
  }

  ngOnChanges(): void {
    if (!this.items.some(item => item.key === this.active)) {
      this.active = this.items.some(item => item.key === this.initial) ? this.initial : this.items[0]?.key ?? '';
    }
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
      }
    });
    if (!this.motion.canReveal() || this.motion.isReduced()) {
      this.draw(false);
      return;
    }
    wrap.classList.add('smap--live');
    this.stopVisible = this.motion.whenVisible(wrap, 0.25, () => this.draw(true));
  }

  ngOnDestroy(): void {
    this.resize?.disconnect();
    this.stopVisible?.();
    const view = this.document.defaultView;
    if (this.frame) view?.cancelAnimationFrame(this.frame);
    if (this.switchFrame) view?.cancelAnimationFrame(this.switchFrame);
  }

  /**
   * @description Chooses a service: the detail switches, the branch to it draws again.
   * @param key Key of the service.
   */
  choose(key: string): void {
    if (key === this.active) return;
    this.active = key;
    this.cdr.markForCheck();
    const wrap = this.wrapRef?.nativeElement;
    const view = this.document.defaultView;
    if (!wrap || !view) return;
    wrap.classList.add('smap--switch'); // the branch to the panel hidden (no transition)
    if (this.switchFrame) view.cancelAnimationFrame(this.switchFrame);
    // after the new layout (narrow: the panel moved under the chip) measure, then draw again
    this.switchFrame = view.requestAnimationFrame(() => {
      this.measure();
      // after the first drawing the branch to the panel starts at once (not after the others)
      this.linkRevealRef?.nativeElement.style.setProperty('--i', '-2');
      this.linkEndRef?.nativeElement.style.setProperty('--i', '-1');
      this.switchFrame = view.requestAnimationFrame(() => {
        this.switchFrame = 0;
        wrap.classList.remove('smap--switch');
      });
    });
  }

  /** Scrolls to the scope table (smoothly unless motion is reduced). */
  showScope(): void {
    this.scope?.scrollIntoView({ behavior: this.motion.isReduced() ? 'auto' : 'smooth', block: 'start' });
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

  /** Builds the branches from the positions of the hub, the chips and the panel. */
  private measure(): void {
    const wrap = this.wrapRef?.nativeElement;
    const hub = this.hubRef?.nativeElement;
    const panel = this.panelRef?.nativeElement;
    const chips = this.chips?.toArray().map(ref => ref.nativeElement) ?? [];
    const branches = this.branches?.toArray().map(ref => ref.nativeElement) ?? [];
    const reveals = this.reveals?.toArray().map(ref => ref.nativeElement) ?? [];
    if (!wrap || !hub || !chips.length) return;
    const wide = (this.document.defaultView?.innerWidth ?? 0) >= WIDE_MIN;
    const box = wrap.getBoundingClientRect();
    const rect = (el: Element) => {
      const r = el.getBoundingClientRect();
      return { l: r.left - box.left, r: r.right - box.left, t: r.top - box.top, b: r.bottom - box.top,
        cx: (r.left + r.right) / 2 - box.left, m: (r.top + r.bottom) / 2 - box.top };
    };
    const f = (n: number) => n.toFixed(1);
    const h = rect(hub);
    chips.forEach((chip, i) => {
      const c = rect(chip);
      let d: string;
      if (wide) {
        // down from the hub, along a rail, down into the top of the chip (rounded corners)
        const y = (h.b + c.t) / 2;
        const dx = c.cx - h.cx;
        const s = Math.sign(dx);
        const r = Math.min(12, Math.abs(dx) / 2, (c.t - h.b) / 2);
        d = Math.abs(dx) < 1
          ? `M${f(h.cx)} ${f(h.b)} V${f(c.t)}`
          : `M${f(h.cx)} ${f(h.b)} V${f(y - r)} Q${f(h.cx)} ${f(y)} ${f(h.cx + s * r)} ${f(y)} H${f(c.cx - s * r)} Q${f(c.cx)} ${f(y)} ${f(c.cx)} ${f(y + r)} V${f(c.t)}`;
      } else {
        // the tree: down the left edge, into the middle of the chip's left side
        const x = h.l + 22;
        d = `M${f(x)} ${f(h.b)} V${f(c.m - 12)} Q${f(x)} ${f(c.m)} ${f(x + 12)} ${f(c.m)} H${f(c.l)}`;
      }
      this.setPath(branches[i], reveals[i], d, i);
    });
    // the branch from the chosen chip into the panel (wide: down into its top; narrow: none,
    // the panel sits right under the chip)
    const link = this.linkRef?.nativeElement;
    const linkReveal = this.linkRevealRef?.nativeElement;
    const end = this.linkEndRef?.nativeElement;
    const chosen = chips[this.activeIndex];
    if (wide && panel && chosen) {
      const c = rect(chosen);
      const p = rect(panel);
      this.setPath(link, linkReveal, `M${f(c.cx)} ${f(c.b)} V${f(p.t)}`, chips.length);
      end?.setAttribute('cx', f(c.cx));
      end?.setAttribute('cy', f(p.t));
      wrap.classList.remove('smap--nolink');
    } else {
      wrap.classList.add('smap--nolink');
    }
  }

  /** Path data of a branch and its mask stroke, the dash of the mask = its length. */
  private setPath(branch: SVGPathElement | undefined, reveal: SVGPathElement | undefined, d: string, order: number): void {
    if (!branch || !reveal) return;
    branch.setAttribute('d', d);
    reveal.setAttribute('d', d);
    const length = typeof reveal.getTotalLength === 'function' ? reveal.getTotalLength() : 0;
    reveal.style.strokeDasharray = `${length.toFixed(1)} ${(length + 10).toFixed(1)}`;
    reveal.style.setProperty('--len', `${length.toFixed(1)}px`);
    reveal.style.setProperty('--i', String(order));
  }

  /** Draws the tree (once). */
  private draw(animated: boolean): void {
    if (this.drawn) return;
    const view = this.document.defaultView;
    const go = () => {
      this.drawn = true;
      this.wrapRef?.nativeElement.classList.add('smap--on');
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
