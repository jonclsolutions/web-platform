/**
 * @file model-stage.ts
 * @path src/app/apps/web/public/services/models/model-stage.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Runs a group of 3D models of the Services page (the shelf, the cards of the further
 *   development): loads the library when it is needed, creates a drawing per canvas and moves them
 *   in one frame loop that runs only while their area shows.
 * @dependencies zdog (lazy chunk), ServiceModel, WebMotionService
 */
import { WebMotionService } from '../../motion/web-motion.service';
import { ServiceModel, ServiceModelName, ShelfPointer, ZdogModule } from './service-models';

/** Loads the 3D library in its own chunk. CommonJS: the module is its default export. */
export const loadZdog = (): Promise<ZdogModule> =>
  import('zdog').then(module => (module as unknown as { default?: ZdogModule }).default ?? module);

/** What the stage asks its component. */
export interface ModelStageHost {
  /** The canvases and their models, in order. */
  canvases(): { canvas: HTMLCanvasElement; name: ServiceModelName }[];
  /** Whether the model is turned to the visitor and may move. */
  chosen(index: number): boolean;
  /** Position of the mouse over the model. */
  pointer(index: number): ShelfPointer;
  /** Zoom of the drawings (default: the one of the shelf). */
  zoom?: number;
}

/**
 * @description Frame loop and life of the models.
 * @usage `const stage = new ModelStage(motion, window, host); stage.load(area); stage.enter(0, 0.14);`
 *   and `stage.destroy()` with the component. Call it outside the Angular zone.
 * @note The models may enter before the library is loaded - they start as soon as it is. With reduced
 *   motion they are drawn once in their final pose. When the library fails to load, the page
 *   stays without the pictures (they are decoration).
 */
export class ModelStage {
  private zdog: ZdogModule | null = null;
  private drawings: ServiceModel[] = [];
  /** Delay of every model that may enter. */
  private readonly entries = new Map<number, number>();
  private observer: IntersectionObserver | null = null;
  private frame = 0;
  private lastFrame = 0;
  private destroyed = false;

  constructor(
    private readonly motion: WebMotionService,
    private readonly view: Window & typeof globalThis,
    private readonly host: ModelStageHost,
  ) {}

  /**
   * @description Loads the library, draws the models and runs the loop while the area shows.
   * @param area Element whose visibility runs the loop.
   * @param loader Library loader (replaced in tests).
   * @returns Resolved when the models are ready (or the library failed).
   */
  load(area: Element, loader: () => Promise<ZdogModule> = loadZdog): Promise<void> {
    return loader().then(module => {
      if (this.destroyed) return;
      this.zdog = module;
      this.rebuild();
      if (!this.motion.canReveal()) return;
      this.observer = new this.view.IntersectionObserver(entries => {
        if (entries[entries.length - 1].isIntersecting) this.start(); else this.stop();
      });
      this.observer.observe(area);
    }).catch(() => undefined);
  }

  /** @description Creates the drawings of the rendered canvases (again after the list changed). */
  rebuild(): void {
    const zdog = this.zdog;
    if (!zdog) return;
    this.drawings = this.host.canvases().map(({ canvas, name }) => new ServiceModel(zdog, name, canvas, this.host.zoom));
    if (this.still()) {
      this.rest();
    } else {
      this.entries.forEach((delay, index) => this.drawings[index]?.enter(delay));
    }
  }

  /**
   * @description Lets a model fly in.
   * @param index Its index.
   * @param delay Seconds before it starts.
   */
  enter(index: number, delay: number): void {
    this.entries.set(index, delay);
    if (!this.still()) this.drawings[index]?.enter(delay);
  }

  /** @description A model was chosen: it puts itself together again (without motion: all redrawn). */
  choose(index: number): void {
    if (this.still()) this.rest(); else this.drawings[index]?.choose();
  }

  /** @description The mouse came over a model: its small details move for a moment. */
  wake(index: number): void {
    if (!this.still()) this.drawings[index]?.wake();
  }

  /** @description Stops everything. */
  destroy(): void {
    this.destroyed = true;
    this.observer?.disconnect();
    this.stop();
  }

  /** Whether the models only rest (reduced motion, very old browser). */
  private still(): boolean {
    return this.motion.isReduced() || !this.motion.canReveal();
  }

  /** Draws every model in its final pose. */
  private rest(): void {
    this.drawings.forEach((model, index) => model.rest(this.host.chosen(index)));
  }

  /** Starts the loop (the reduced-motion setting is read in every frame - it can change). */
  private start(): void {
    if (this.frame || this.destroyed) return;
    let reduced = this.motion.isReduced();
    this.lastFrame = this.view.performance.now();
    const run = (time: number) => {
      const dt = Math.min(0.05, Math.max(0, time - this.lastFrame) / 1000);
      this.lastFrame = time;
      if (this.motion.isReduced()) {
        if (!reduced) this.rest();
        reduced = true;
      } else {
        reduced = false;
        this.drawings.forEach((model, index) => model.step(time / 1000, dt, this.host.chosen(index), this.host.pointer(index)));
      }
      this.frame = this.view.requestAnimationFrame(run);
    };
    this.frame = this.view.requestAnimationFrame(run);
  }

  private stop(): void {
    if (this.frame) this.view.cancelAnimationFrame(this.frame);
    this.frame = 0;
  }
}
