/**
 * @file services-shelf.component.ts
 * @path src/app/apps/web/public/services/services-shelf/services-shelf.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description "What we build for you" on the Services page (design 2026-12, variant A - models on
 *   a shelf): four 3D models (website, web application, e-shop, server monitoring) stand on one
 *   line, each with its name. The chosen one comes closer, puts itself together from its parts and
 *   turns after the mouse (on its own only for 5 s); a dashed branch leads from it to the panel with
 *   its detail (text, price, time, button, what it contains). Narrow: two models in a row, the panel
 *   under them. The other services are in ServicesBranchesComponent below.
 * @dependencies WebMotionService, motion (animate), ModelStage (3D models), RouterLink
 */
import {
  AfterViewInit, ChangeDetectionStrategy, ChangeDetectorRef, Component, DOCUMENT, ElementRef, Input,
  OnChanges, OnDestroy, QueryList, ViewChild, ViewChildren, inject
} from '@angular/core';
import { RouterLink } from '@angular/router';
import { animate } from 'motion';
import { playRise } from '../../motion/play-rise';
import { SPRING_UI } from '../../motion/motion-presets';
import { WebMotionService } from '../../motion/web-motion.service';
import { ModelStage, loadZdog } from '../models/model-stage';
import { MODEL_HEIGHT, MODEL_WIDTH, ServiceModelName, ShelfPointer } from '../models/service-models';

/** One fact of a service: label, value and a note under it (price, time). */
export interface ServiceFact { label: string; value: string; note?: string }

/** One service of the page (built by the Services page from its translations). */
export interface ServiceOffer {
  key: string;
  /** 3D model of the service. */
  model: ServiceModelName;
  /** Name under the model. */
  name: string;
  /** Heading of the detail. */
  title: string;
  text: string;
  includes: string[];
  facts: ServiceFact[];
  /** Button to the contact page; `type` = its query parameter. */
  cta?: { label: string; type?: string };
}

/** Delay between two models when the shelf shows for the first time (seconds). */
const MODEL_STAGGER = 0.08;
let shelfCounter = 0;

/**
 * @description Renders the shelf, plays it once when it shows and switches the detail.
 * @usage `<app-services-shelf [items]="offerItems"></app-services-shelf>`
 * @note The names are buttons (aria-expanded, aria-controls -> the panel of the service); the models
 *   are decoration (aria-hidden), so without the library or JavaScript motion everything can be
 *   read and chosen. The panels lie on each other (the same height), so choosing does not move the page.
 */
@Component({
  selector: 'app-services-shelf',
  standalone: true,
  imports: [RouterLink],
  templateUrl: './services-shelf.component.html',
  styleUrls: ['../../shared-styles/theme.css', './services-shelf.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ServicesShelfComponent implements AfterViewInit, OnChanges, OnDestroy {
  /** The services on the shelf, in order. */
  @Input() items: ServiceOffer[] = [];

  readonly uid = `svc-shelf-${++shelfCounter}`;
  readonly modelWidth = MODEL_WIDTH;
  readonly modelHeight = MODEL_HEIGHT;
  /** Key of the chosen service. */
  active = '';
  /** Loads the 3D library (replaced in tests). */
  zdogLoader = loadZdog;

  private readonly motion = inject(WebMotionService);
  private readonly document = inject(DOCUMENT);
  private readonly cdr = inject(ChangeDetectorRef);

  @ViewChild('shelf') private shelfRef?: ElementRef<HTMLElement>;
  @ViewChild('row') private rowRef?: ElementRef<HTMLElement>;
  @ViewChild('details') private detailsRef?: ElementRef<HTMLElement>;
  @ViewChildren('canvas') private canvases?: QueryList<ElementRef<HTMLCanvasElement>>;
  @ViewChildren('panel') private panels?: QueryList<ElementRef<HTMLElement>>;

  private stage: ModelStage | null = null;
  private readonly pointer: ShelfPointer = { x: 0, y: 0 };
  private readonly stops: (() => void)[] = [];

  /** Index of the chosen model. */
  get activeIndex(): number {
    return this.items.findIndex(item => item.key === this.active);
  }

  ngOnChanges(): void {
    if (!this.items.some(item => item.key === this.active)) {
      this.active = this.items[0]?.key ?? '';
    }
  }

  ngAfterViewInit(): void {
    const shelf = this.shelfRef?.nativeElement;
    const row = this.rowRef?.nativeElement;
    const details = this.detailsRef?.nativeElement;
    const view = this.document.defaultView;
    if (!shelf || !row || !details || !view) return;
    const stage = new ModelStage(this.motion, view, {
      canvases: () => (this.canvases?.toArray() ?? []).map((ref, i) => ({ canvas: ref.nativeElement, name: this.items[i].model })),
      chosen: index => index === this.activeIndex,
      pointer: () => this.pointer,
    });
    this.stage = stage;
    this.motion.outside(() => {
      if (this.motion.canReveal() && !this.motion.isReduced()) shelf.classList.add('shelf--live');
      // two elements: the shared observer keeps one waiting callback per element
      this.stops.push(this.motion.whenVisible(shelf, 0, () => void stage.load(row, this.zdogLoader)));
      // the models and the detail show together, whichever of them gets into the window first
      const show = () => {
        if (shelf.classList.contains('shelf--on')) return;
        shelf.classList.add('shelf--on');
        this.items.forEach((_item, i) => stage.enter(i, i * MODEL_STAGGER));
        if (shelf.classList.contains('shelf--live')) void playRise([details], 0.1);
      };
      this.stops.push(this.motion.whenVisible(row, 0.35, show), this.motion.whenVisible(details, 0.05, show));
      this.watchPointer(shelf);
    });
    const changes = this.canvases?.changes.subscribe(() => stage.rebuild());
    this.stops.push(() => changes?.unsubscribe(), () => stage.destroy());
  }

  ngOnDestroy(): void {
    this.stops.forEach(stop => stop());
  }

  /**
   * @description Chooses a service: its panel shows, its model comes closer and puts itself together.
   * @param key Key of the service.
   */
  choose(key: string): void {
    if (key === this.active) return;
    this.active = key;
    this.cdr.markForCheck();
    // the branch to the panel draws at once from now on (the first time it waits for the models)
    this.shelfRef?.nativeElement.classList.add('shelf--used');
    this.stage?.choose(this.activeIndex);
    const panel = this.panels?.get(this.activeIndex)?.nativeElement;
    if (panel && !this.motion.isReduced()) {
      this.motion.outside(() => animate(panel, { opacity: [0, 1], y: [14, 0] }, { ...SPRING_UI, delay: 0.1 }));
    }
  }

  /** Id of the panel of a service. */
  panelId(key: string): string {
    return `${this.uid}-${key}`;
  }

  /** Follows the mouse over the shelf (a finger only scrolls). */
  private watchPointer(shelf: HTMLElement): void {
    const move = (event: PointerEvent) => {
      if (event.pointerType !== 'mouse') return;
      const box = shelf.getBoundingClientRect();
      this.pointer.x = ((event.clientX - box.left) / Math.max(1, box.width) - 0.5) * 2;
      this.pointer.y = ((event.clientY - box.top) / Math.max(1, box.height) - 0.3) * 2;
    };
    shelf.addEventListener('pointermove', move, { passive: true });
    this.stops.push(() => shelf.removeEventListener('pointermove', move));
  }
}
