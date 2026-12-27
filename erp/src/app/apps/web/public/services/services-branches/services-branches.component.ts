/**
 * @file services-branches.component.ts
 * @path src/app/apps/web/public/services/services-branches/services-branches.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description "Further development" on the Services page, under the shelf (design 2026-12, sketch of
 *   the owner): a heading on a dashed line whose branches lead to a card per service (desktop application,
 *   mobile application, system audit). A card has a 3D model, a text, what the service contains, its
 *   time or price and a link to the contact. Narrow: the cards under each other, the branches as a
 *   tree on the left.
 * @dependencies WebMotionService, playRise, ModelStage (3D models), RouterLink
 */
import {
  AfterViewInit, ChangeDetectionStrategy, Component, DOCUMENT, ElementRef, Input, OnDestroy, QueryList,
  ViewChild, ViewChildren, inject
} from '@angular/core';
import { RouterLink } from '@angular/router';
import { playRise } from '../../motion/play-rise';
import { WebMotionService } from '../../motion/web-motion.service';
import { ModelStage, loadZdog } from '../models/model-stage';
import { CARD_MODEL_HEIGHT, CARD_MODEL_WIDTH, CARD_MODEL_ZOOM, ShelfPointer } from '../models/service-models';
import { ServiceOffer } from '../services-shelf/services-shelf.component';

/** Radius of the corners of a branch, its place on the narrow layout (px). */
const CORNER = 14;
const TRUNK_X = 16;
const TRUNK_JOIN = 60;
/** Free space between the heading and a branch: at its sides and under it; the line is a bit under its middle (px). */
const GAP_SIDE = 30;
const GAP_UNDER = 12;
const LINE_DROP = 4;
let branchesCounter = 0;

/**
 * @description Renders the heading, the branches and the cards.
 * @usage `<app-services-branches [title]="t.offer.next.title" [items]="nextItems"></app-services-branches>`
 * @note The branches are measured from the layout (ResizeObserver) - the entrance moves the blocks only
 *   by a transform. They and the models are decoration (aria-hidden). Without motion all is drawn.
 */
@Component({
  selector: 'app-services-branches',
  standalone: true,
  imports: [RouterLink],
  templateUrl: './services-branches.component.html',
  styleUrls: ['../../shared-styles/theme.css', './services-branches.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ServicesBranchesComponent implements AfterViewInit, OnDestroy {
  /** Heading the branches start from. */
  @Input() title = '';
  /** The services, in the order of the cards. */
  @Input() items: ServiceOffer[] = [];

  readonly uid = `svc-branches-${++branchesCounter}`;
  readonly modelWidth = CARD_MODEL_WIDTH;
  readonly modelHeight = CARD_MODEL_HEIGHT;
  /** Loads the 3D library (replaced in tests). */
  zdogLoader = loadZdog;

  private readonly motion = inject(WebMotionService);
  private readonly document = inject(DOCUMENT);

  @ViewChild('wrap') private wrapRef?: ElementRef<HTMLElement>;
  @ViewChild('hub') private hubRef?: ElementRef<HTMLElement>;
  @ViewChild('lines') private linesRef?: ElementRef<SVGElement>;
  @ViewChild('grid') private gridRef?: ElementRef<HTMLElement>;
  @ViewChildren('card') private cards?: QueryList<ElementRef<HTMLElement>>;
  @ViewChildren('canvas') private canvases?: QueryList<ElementRef<HTMLCanvasElement>>;
  @ViewChildren('branch') private branches?: QueryList<ElementRef<SVGPathElement>>;
  @ViewChildren('reveal') private reveals?: QueryList<ElementRef<SVGPathElement>>;
  @ViewChildren('end') private ends?: QueryList<ElementRef<SVGCircleElement>>;

  /** Position of the mouse over every card (0 = the mouse is elsewhere). */
  private readonly pointers: ShelfPointer[] = [];
  private readonly stops: (() => void)[] = [];

  ngAfterViewInit(): void {
    const wrap = this.wrapRef?.nativeElement;
    const lines = this.linesRef?.nativeElement;
    const hub = this.hubRef?.nativeElement;
    const grid = this.gridRef?.nativeElement;
    const view = this.document.defaultView;
    if (!wrap || !lines || !hub || !grid || !view) return;
    const stage = new ModelStage(this.motion, view, {
      canvases: () => (this.canvases?.toArray() ?? []).map((ref, i) => ({ canvas: ref.nativeElement, name: this.items[i].model })),
      chosen: () => true,
      pointer: index => this.pointers[index] ?? { x: 0, y: 0 },
      zoom: CARD_MODEL_ZOOM,
    });
    this.motion.outside(() => {
      this.measure();
      if (typeof ResizeObserver === 'function') {
        const resize = new ResizeObserver(() => this.measure());
        resize.observe(wrap);
        this.stops.push(() => resize.disconnect());
      }
      if (this.motion.canReveal() && !this.motion.isReduced()) wrap.classList.add('branches--live');
      // different elements: the shared observer keeps one waiting callback per element
      this.stops.push(this.motion.whenVisible(lines, 0, () => void stage.load(wrap, this.zdogLoader)));
      // the heading, the branches and the cards show together, whichever gets into the window first
      const show = () => {
        if (wrap.classList.contains('branches--on')) return;
        wrap.classList.add('branches--on');
        const cards = this.cards?.map(ref => ref.nativeElement) ?? [];
        cards.forEach((_card, i) => stage.enter(i, 0.2 + i * 0.08));
        if (wrap.classList.contains('branches--live')) void playRise([hub, ...cards]);
      };
      this.stops.push(this.motion.whenVisible(hub, 0.35, show), this.motion.whenVisible(grid, 0.05, show));
      this.cards?.forEach((card, i) => this.watchPointer(card.nativeElement, i, stage));
    });
    this.stops.push(() => stage.destroy());
  }

  ngOnDestroy(): void {
    this.stops.forEach(stop => stop());
  }

  /** Follows the mouse over a card (a finger only scrolls). */
  private watchPointer(card: HTMLElement, index: number, stage: ModelStage): void {
    const pointer = this.pointers[index] = { x: 0, y: 0 };
    const enter = (event: PointerEvent) => { if (event.pointerType === 'mouse') stage.wake(index); };
    const move = (event: PointerEvent) => {
      if (event.pointerType !== 'mouse') return;
      const box = card.getBoundingClientRect();
      pointer.x = ((event.clientX - box.left) / Math.max(1, box.width) - 0.5) * 2;
      pointer.y = ((event.clientY - box.top) / Math.max(1, box.height) - 0.3) * 2;
    };
    const leave = () => { pointer.x = 0; pointer.y = 0; };
    card.addEventListener('pointerenter', enter);
    card.addEventListener('pointermove', move, { passive: true });
    card.addEventListener('pointerleave', leave);
    this.stops.push(() => {
      card.removeEventListener('pointerenter', enter);
      card.removeEventListener('pointermove', move);
      card.removeEventListener('pointerleave', leave);
    });
  }

  /** Place of an element inside the component (layout, without transforms). */
  private place(element: HTMLElement): { left: number; top: number; bottom: number; width: number } {
    const wrap = this.wrapRef?.nativeElement;
    let left = 0;
    let top = 0;
    for (let node: HTMLElement | null = element; node && node !== wrap; node = node.offsetParent as HTMLElement | null) {
      left += node.offsetLeft;
      top += node.offsetTop;
    }
    return { left, top, bottom: top + element.offsetHeight, width: element.offsetWidth };
  }

  /**
   * @description Builds the branches: cards in one row = the outer branches run from the sides of the heading
   *   and turn down into the outer cards, the inner ones go down from under it; cards under each other = one trunk on the left with a turn into each card.
   */
  private measure(): void {
    const hubElement = this.hubRef?.nativeElement;
    const cards = this.cards?.map(ref => this.place(ref.nativeElement)) ?? [];
    if (!hubElement || !cards.length) return;
    const hub = this.place(hubElement);
    const row = cards.length > 1 && cards[1].top === cards[0].top;
    const f = (value: number) => value.toFixed(1);
    const line = (hub.top + hub.bottom) / 2 + LINE_DROP;
    let trunk = hub.bottom + GAP_UNDER;
    cards.forEach((card, i) => {
      let path: string;
      let end: { x: number; y: number };
      if (row) {
        const to = card.left + card.width / 2;
        const left = hub.left - GAP_SIDE;
        const right = hub.left + hub.width + GAP_SIDE;
        end = { x: to, y: card.top };
        if (to < left || to > right) {
          const turn = to < left ? -CORNER : CORNER;
          path = `M${f(to < left ? left : right)} ${f(line)} H${f(to - turn)} Q${f(to)} ${f(line)} ${f(to)} ${f(line + CORNER)} V${f(card.top)}`;
        } else {
          path = `M${f(to)} ${f(hub.bottom + GAP_UNDER)} V${f(card.top)}`;
        }
      } else {
        const x = hub.left + TRUNK_X;
        const y = card.top + TRUNK_JOIN;
        end = { x: card.left, y };
        path = `M${f(x)} ${f(trunk)} V${f(y - CORNER)} Q${f(x)} ${f(y)} ${f(x + CORNER)} ${f(y)} H${f(card.left)}`;
        // the next branch goes on where this one turned (dashes never lie over each other)
        trunk = y - CORNER;
      }
      const reveal = this.reveals?.get(i)?.nativeElement;
      this.branches?.get(i)?.nativeElement.setAttribute('d', path);
      reveal?.setAttribute('d', path);
      const length = Math.ceil(reveal?.getTotalLength?.() ?? 0);
      reveal?.style.setProperty('--len', String(length));
      const dot = this.ends?.get(i)?.nativeElement;
      dot?.setAttribute('cx', f(end.x));
      dot?.setAttribute('cy', f(end.y));
    });
  }
}
