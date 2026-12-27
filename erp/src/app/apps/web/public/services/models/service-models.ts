/**
 * @file service-models.ts
 * @path src/app/apps/web/public/services/models/service-models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The 3D models of the Services page (own drawings, design 2026-12). The shelf: a website
 *   window, an application with a side menu and a chart, a shopping bag with a parcel, a server with a
 *   pulse card. The cards of the further development: a computer with a folder, a phone with a
 *   message, a report under a magnifying glass. A model is made of parts that fly to their places on the spring of the
 *   public web; the chosen one also turns after the pointer and moves its small details.
 * @dependencies zdog (MIT, https://zzz.dog - pseudo-3D on a canvas; the module is given by the
 *   caller, so it stays in its own lazy chunk), motion-presets (SPRING_UI, clamp01)
 */
import type { Anchor, Illustration, PathCommand, Shape, Vector, VectorOptions } from 'zdog';
import { SPRING_UI, clamp01 } from '../../motion/motion-presets';

/** The Zdog module (loaded lazily by ModelStage). */
export type ZdogModule = typeof import('zdog');

/** Names of the models. */
export type ServiceModelName = 'web' | 'app' | 'shop' | 'server' | 'desktop' | 'mobile' | 'audit';

/** Position of the pointer over the shelf / a card, -1 to 1 on both axes (0 = the middle / no mouse). */
export interface ShelfPointer { x: number; y: number }

/** Size of the canvas of a model in CSS px (the `width` / `height` attributes in the template) and its zoom. */
export const MODEL_WIDTH = 300;
export const MODEL_HEIGHT = 340;
const MODEL_ZOOM = 1.75;
/** The same for the cards of the further development. */
export const CARD_MODEL_WIDTH = 320;
export const CARD_MODEL_HEIGHT = 260;
export const CARD_MODEL_ZOOM = 1.6;

/** Colours of the drawings: the graphite steps and the lime of the public web and its shades. */
const COLOR = {
  ink: '#0b0b0c', graphite0: '#141416', graphite1: '#1d1d20', graphite2: '#2a2b2f', graphite3: '#44464c', graphite4: '#5a5c63',
  olive: '#2a2f1a', limeDark: '#3a4a14', limeMid: '#86a92f', lime: '#c6f24e', limePale: '#e8fbb8', white: '#fafafa',
  warning: '#f5a34a', glass: 'rgba(29, 29, 32, 0.72)',
} as const;

/** Rest pose: the tilt from above and the turn to the side (radians). */
const TILT = -0.22;
const REST_YAW = 0.5;
/** Turn of the chosen model and the turn it starts from when it is chosen. */
const CHOSEN_YAW = 0.42;
const START_YAW = -0.5;
/** Delay between two parts of a model and the time after which every part rests (seconds). */
const PART_STAGGER = 0.06;
const SETTLED = 3;
/** The chosen model moves on its own only this long (WCAG 2.2.2), then it follows just the mouse (seconds). */
const LIVELY = 5;

/** Depth between two parts of a model in the drawing order (more than any model is deep). */
const LAYER = 1000;

/** One moving part: its anchor, its place and the offset it comes from. */
interface Part { anchor: Anchor; home: Vector; from: VectorOptions }
/** Adds a part to the model; `to` puts it inside another part. */
type AddPart = (home: VectorOptions, from: VectorOptions, to?: Anchor) => Anchor;
/** Moves the small details of a model; strength 1 = lively, 0 = their rest pose. */
type Tick = (now: number, strength: number) => void;

/**
 * @description Position of the spring of the public web (SPRING_UI) released from 0 to 1.
 * @param time Seconds since the release (0 and less = 0).
 * @returns The position, about 0-1 with a small overshoot.
 */
export function springAt(time: number): number {
  if (time <= 0) return 0;
  const { damping, stiffness, mass } = SPRING_UI;
  const natural = Math.sqrt(stiffness / mass);
  const ratio = damping / (2 * Math.sqrt(stiffness * mass));
  const damped = natural * Math.sqrt(1 - ratio * ratio);
  return 1 - Math.exp(-ratio * natural * time)
    * (Math.cos(damped * time) + (ratio * natural / damped) * Math.sin(damped * time));
}

/**
 * @description One model on its own canvas.
 * @usage `const model = new ServiceModel(zdog, 'web', canvas); model.enter(0.14);` then
 *   `model.step(now, dt, chosen, pointer)` in every frame, or `model.rest(chosen)` without motion.
 * @note A model that rests is not drawn again (step() returns early), so a frame costs at most one
 *   small canvas. Nothing here reads the layout.
 */
export class ServiceModel {
  private readonly illustration: Illustration;
  private readonly parts: Part[] = [];
  private readonly tick: Tick;
  /** Seconds since the parts started to fly (SETTLED and more = in place). */
  private time = 0;
  private wait = 0;
  private entered = false;
  private yaw = REST_YAW;
  private lean = 0;
  /** The rest pose of the model is already on the canvas. */
  private still = false;

  /**
   * @param zdog The Zdog module.
   * @param name Which model.
   * @param canvas Its canvas (Zdog handles the pixel ratio).
   * @param zoom Size of the drawing.
   */
  constructor(private readonly zdog: ZdogModule, name: ServiceModelName, canvas: HTMLCanvasElement, zoom = MODEL_ZOOM) {
    this.illustration = new zdog.Illustration({ element: canvas, zoom, rotate: { x: TILT, y: REST_YAW } });
    const add: AddPart = (home, from, to) => {
      const anchor = new zdog.Anchor({ addTo: to ?? this.illustration, translate: home });
      this.parts.push({ anchor, home: anchor.translate.copy(), from });
      return anchor;
    };
    this.tick = this[name](add);
    this.parts.forEach(({ anchor }, index) => this.keepOrder(anchor, index * LAYER));
  }

  /**
   * @description Lets the parts fly in (first show of the shelf).
   * @param delay Seconds before they start.
   */
  enter(delay: number): void {
    this.time = 0;
    this.wait = delay;
    this.entered = true;
    this.still = false;
  }

  /** @description The model was chosen: it puts itself together again while it turns to the front. */
  choose(): void {
    this.enter(0);
    this.yaw = START_YAW;
  }

  /** @description The mouse came over a resting model: its small details move again for two seconds. */
  wake(): void {
    this.time = Math.min(this.time, SETTLED);
    this.still = false;
  }

  /**
   * @description Final pose at once (reduced motion, or before the first frame of the loop).
   * @param chosen Whether the model is the chosen one.
   */
  rest(chosen: boolean): void {
    this.time = SETTLED;
    this.wait = 0;
    this.entered = true;
    this.yaw = chosen ? CHOSEN_YAW : REST_YAW;
    this.lean = 0;
    this.tick(0, 0);
    this.draw();
  }

  /**
   * @description One frame.
   * @param now Time of the loop in seconds (drives the small details of the chosen model).
   * @param dt Seconds since the last frame.
   * @param chosen Whether the model is the chosen one.
   * @param pointer Position of the mouse over the shelf.
   */
  step(now: number, dt: number, chosen: boolean, pointer: ShelfPointer): void {
    if (!this.entered) return;
    if (this.wait > 0) {
      this.wait -= dt;
      return;
    }
    this.time += dt;
    const strength = chosen ? clamp01(LIVELY - this.time) : 0;
    const yaw = chosen ? CHOSEN_YAW + Math.sin(now * 0.7) * 0.16 * strength + pointer.x * 0.35 : REST_YAW;
    const lean = chosen ? pointer.y * 0.1 : 0;
    const follow = Math.min(1, dt * 5);
    this.yaw += (yaw - this.yaw) * follow;
    this.lean += (lean - this.lean) * follow;
    const resting = !strength && this.time > SETTLED && Math.abs(yaw - this.yaw) < 0.002 && Math.abs(lean - this.lean) < 0.002;
    if (resting && this.still) return;
    this.still = resting;
    this.tick(now, strength);
    this.draw();
  }

  /** Puts the parts to their places for the current time and draws the canvas. */
  private draw(): void {
    this.parts.forEach(({ anchor, home, from }, index) => {
      const s = this.time >= SETTLED ? 1 : springAt(this.time - index * PART_STAGGER);
      const left = 1 - s;
      anchor.translate.set({ x: home.x + (from.x ?? 0) * left, y: home.y + (from.y ?? 0) * left, z: home.z + (from.z ?? 0) * left });
      const size = 0.35 + 0.65 * s;
      anchor.scale.set({ x: size, y: size, z: size });
    });
    this.illustration.rotate.y = this.yaw;
    this.illustration.rotate.x = TILT + this.lean;
    this.illustration.updateRenderGraph();
  }

  /**
   * @description Draws a part always over the parts added before it. Zdog sorts everything by the depth
   *   of its middle, so a small part in front of a wide one got behind it when the model turned far.
   * @param item The part (its shapes keep their own order inside it).
   * @param depth Added to the depth the item is sorted by.
   */
  private keepOrder(item: Anchor, depth: number): void {
    // parts of the library that its types do not describe
    const sorted = item as Anchor & { children: Anchor[]; sortValue: number; updateSortValue(): void };
    const update = sorted.updateSortValue;
    sorted.updateSortValue = function (this: typeof sorted) {
      update.call(this);
      this.sortValue += depth;
    };
    sorted.children.forEach(child => this.keepOrder(child, depth));
  }

  /** A flat rounded panel with its edge; what is added to it is drawn over it in the given order. */
  private panel(to: Anchor, width: number, height: number, color: string, edge: string): Anchor {
    const group = new this.zdog.Group({ addTo: to });
    const face = { addTo: group, width, height, cornerRadius: 6, stroke: 3, fill: true };
    new this.zdog.RoundedRect({ ...face, color: edge, translate: { z: -5 } });
    new this.zdog.RoundedRect({ ...face, color });
    return group;
  }

  /** A horizontal line (a row of text) from `x`, `width` long. */
  private line(to: Anchor, x: number, y: number, width: number, color: string, stroke = 4): void {
    new this.zdog.Shape({ addTo: to, path: [{ x }, { x: x + width }], translate: { y }, stroke, color });
  }

  /** A round dot. */
  private dot(to: Anchor, x: number, y: number, size: number, color: string): Shape {
    return new this.zdog.Shape({ addTo: to, translate: { x, y }, stroke: size, color });
  }

  /** An open or filled outline. */
  private outline(to: Anchor, path: PathCommand[], color: string, stroke: number, fill = false): Shape {
    return new this.zdog.Shape({ addTo: to, path, closed: fill, fill, stroke, color });
  }

  /** Website: a browser window with a heading, a picture and a cursor. */
  private web(add: AddPart): Tick {
    const page = this.panel(add({ y: -4 }, { y: 40 }), 118, 88, COLOR.graphite2, COLOR.limeDark);
    this.line(page, -52, -36, 104, COLOR.graphite3, 1.5);
    [-52, -45, -38].forEach((x, i) => this.dot(page, x, -41, 4, i ? COLOR.graphite3 : COLOR.lime));
    this.line(page, -50, 2, 46, COLOR.graphite3);
    this.line(page, -50, 11, 34, COLOR.graphite3);
    this.line(add({ x: -26, y: -20, z: 9 }, { x: -70, z: 50 }), -22, 0, 44, COLOR.limePale, 9);
    const picture = this.panel(add({ x: 30, y: -10, z: 14 }, { x: 80, z: 60 }), 42, 36, COLOR.lime, COLOR.limeMid);
    this.outline(picture, [{ x: -17, y: 14 }, { x: -6, y: -2 }, { x: 3, y: 9 }, { x: 9, y: 2 }, { x: 18, y: 14 }], COLOR.limeDark, 1, true);
    this.dot(picture, 9, -9, 8, COLOR.limePale);
    // a part of the window (drawn over it): on its own it would sort behind the turned window
    this.line(add({ x: -36, y: 28, z: 10 }, { x: -40, y: 50, z: 40 }, page), -10, 0, 22, COLOR.lime, 12);
    const cursor = new this.zdog.Group({ addTo: add({ x: -18, y: 34, z: 34 }, { x: 60, y: 60, z: 60 }) });
    const arrow = [{ x: 0, y: 0 }, { x: 0, y: 19 }, { x: 5, y: 14.5 }, { x: 13, y: 14.5 }];
    this.outline(cursor, arrow, COLOR.ink, 4, true);
    this.outline(cursor, arrow, COLOR.white, 1.5, true);
    return (now, strength) => {
      cursor.translate.x = Math.sin(now * 1.3) * 5 * strength;
      cursor.translate.y = (Math.cos(now * 0.9) * 3 - 3) * strength;
    };
  }

  /** Web application: a window with a side menu, rows, a chart card and a user. */
  private app(add: AddPart): Tick {
    const window = this.panel(add({ y: -4 }, { y: 40 }), 118, 88, COLOR.graphite2, COLOR.limeDark);
    const menu = this.panel(add({ x: -46, z: 6 }, { x: -70, z: 20 }, window), 20, 82, COLOR.olive, COLOR.limeDark);
    [-28, -15, -2, 11].forEach((y, i) => this.line(menu, -4, y, 8, i === 1 ? COLOR.lime : COLOR.limeDark, 5));
    [-30, -16, -2, 12, 26].forEach((y, i) => {
      this.line(window, -26, y, 34, COLOR.graphite3);
      this.line(window, 20, y, 26 - (i % 2) * 8, i % 2 ? COLOR.graphite3 : COLOR.limeDark);
    });
    const chart = this.panel(add({ x: 32, y: 20, z: 26 }, { x: 80, y: 30, z: 60 }), 56, 42, COLOR.graphite1, COLOR.limeMid);
    const heights = [12, 20, 16, 28];
    const bars = heights.map((height, i) => {
      // the top is an own point: the tick moves it and rebuilds the path
      const top = { y: 14 - height };
      const bar = new this.zdog.Shape({
        addTo: chart, path: [{ y: 14 }, top], translate: { x: -18 + i * 12 }, stroke: 7, color: i === 3 ? COLOR.lime : COLOR.limeMid,
      });
      return { bar, top, height };
    });
    const user = new this.zdog.Group({ addTo: add({ x: 44, y: -36, z: 22 }, { x: 60, y: -60, z: 50 }) });
    this.dot(user, 0, 0, 28, COLOR.lime);
    this.dot(user, 0, -4, 9, COLOR.ink);
    new this.zdog.Ellipse({
      addTo: user, diameter: 14, quarters: 2, rotate: { z: -this.zdog.TAU / 4 }, translate: { y: 9 }, fill: true, stroke: 1, color: COLOR.ink,
    });
    return (now, strength) => bars.forEach(({ bar, top, height }, i) => {
      top.y = 14 - height * (1 - 0.15 * (1 - Math.sin(now * 1.5 + i)) * strength);
      bar.updatePath();
    });
  }

  /** E-shop: a shopping bag with a price tag and a parcel. */
  private shop(add: AddPart): Tick {
    const bag = add({ x: -10 }, { y: 60 });
    new this.zdog.Box({
      addTo: bag, width: 66, height: 72, depth: 30, stroke: 2, color: COLOR.lime,
      leftFace: COLOR.limeMid, rightFace: COLOR.limeMid, rearFace: COLOR.limeMid, topFace: COLOR.limeDark, bottomFace: COLOR.limeDark,
    });
    const handle = (z: number, color: string) => new this.zdog.Shape({
      addTo: bag, translate: { y: -36, z }, closed: false, stroke: 5, color,
      path: [
        { x: -15, y: 8 }, { x: -15, y: -6 }, { arc: [{ x: -15, y: -22 }, { x: 0, y: -22 }] },
        { arc: [{ x: 15, y: -22 }, { x: 15, y: -6 }] }, { x: 15, y: 8 },
      ],
    });
    handle(-17, COLOR.limeDark);
    handle(18, COLOR.limePale);
    const parcel = add({ x: 42, y: 21, z: 18 }, { x: 90, z: 20 });
    new this.zdog.Box({
      addTo: parcel, width: 34, height: 30, depth: 34, stroke: 2, color: COLOR.graphite3,
      leftFace: COLOR.graphite2, rightFace: COLOR.graphite2, rearFace: COLOR.graphite2, topFace: COLOR.graphite4, bottomFace: COLOR.graphite1,
    });
    new this.zdog.Rect({ addTo: parcel, width: 8, height: 30, fill: true, stroke: 1, color: COLOR.lime, translate: { z: 18.5 } });
    const tag = new this.zdog.Group({ addTo: add({ x: 32, y: -28, z: 26 }, { x: 60, y: -70, z: 50 }) });
    this.outline(tag, [{ x: -14, y: 0 }, { x: -6, y: -10 }, { x: 16, y: -10 }, { x: 16, y: 10 }, { x: -6, y: 10 }], COLOR.limePale, 5, true);
    this.dot(tag, -6, 0, 5, COLOR.ink);
    this.outline(tag, [{ x: 3, y: 5 }, { x: 12, y: -5 }], COLOR.limeDark, 2.5);
    return (now, strength) => { tag.rotate.z = Math.sin(now * 1.6) * 0.14 * strength; };
  }

  /** Server monitoring: three server units with lights and a card with a pulse. */
  private server(add: AddPart): Tick {
    const lights = [30, 0, -30].map((y, i) => {
      const unit = add({ y }, { x: i % 2 ? 90 : -90 });
      new this.zdog.Box({
        addTo: unit, width: 100, height: 22, depth: 52, stroke: 3, color: COLOR.graphite2,
        leftFace: COLOR.graphite1, rightFace: COLOR.graphite1, rearFace: COLOR.graphite1, topFace: COLOR.graphite3, bottomFace: COLOR.graphite0,
      });
      const front = new this.zdog.Group({ addTo: unit, translate: { z: 28 } });
      this.dot(front, -40, 0, 7, COLOR.lime);
      [6, 16, 26, 36].forEach(x => this.outline(front, [{ x, y: -5 }, { x, y: 5 }], COLOR.graphite3, 3.5));
      return this.dot(front, -29, 0, 7, COLOR.limeMid);
    });
    const card = this.panel(add({ x: 30, y: 18, z: 52 }, { x: 70, y: 40, z: 60 }), 66, 38, COLOR.lime, COLOR.limeMid);
    this.outline(card, [
      { x: -26, y: 3 }, { x: -12, y: 3 }, { x: -7, y: -10 }, { x: 1, y: 13 }, { x: 7, y: 3 }, { x: 14, y: 3 },
    ], COLOR.ink, 4);
    const beat = this.dot(card, 22, 3, 7, COLOR.ink);
    return (now, strength) => {
      lights.forEach((light, i) => { light.color = strength && Math.sin(now * 5 + i * 4) > 0.2 ? COLOR.lime : COLOR.limeMid; });
      beat.stroke = 7 + Math.sin(now * 3) * 1.5 * strength;
    };
  }

  /** Desktop application: a computer with a window and a folder in front of it. */
  private desktop(add: AddPart): Tick {
    const stand = add({ y: 46 }, { y: 60 });
    new this.zdog.RoundedRect({
      addTo: stand, width: 62, height: 34, cornerRadius: 8, stroke: 5, color: COLOR.graphite3, fill: true,
      rotate: { x: this.zdog.TAU / 4 }, translate: { y: 8 },
    });
    new this.zdog.Rect({ addTo: stand, width: 14, height: 18, stroke: 4, color: COLOR.graphite2, fill: true, translate: { y: -4 } });
    const screen = this.panel(add({ y: -10 }, { y: -50 }), 128, 82, COLOR.graphite2, COLOR.limeDark);
    this.line(screen, -20, 34, 40, COLOR.graphite3, 3);
    const window = this.panel(add({ x: -10, y: -14, z: 12 }, { x: -70, z: 50 }), 88, 56, COLOR.graphite1, COLOR.graphite3);
    [-38, -31, -24].forEach((x, i) => this.dot(window, x, -21, 4, i ? COLOR.graphite3 : COLOR.lime));
    this.line(window, -40, -14, 80, COLOR.graphite3, 1.5);
    [52, 40, 46].forEach((width, i) => {
      this.dot(window, -36, -5 + i * 10, 6, i ? COLOR.limeMid : COLOR.lime);
      this.line(window, -26, -5 + i * 10, width, i ? COLOR.graphite3 : COLOR.limePale);
    });
    const folder = new this.zdog.Group({ addTo: add({ x: 48, y: 14, z: 30 }, { x: 80, y: 40, z: 60 }) });
    this.outline(folder, [{ x: -22, y: -16 }, { x: -6, y: -16 }, { x: -1, y: -11 }, { x: 22, y: -11 }, { x: 22, y: 16 }, { x: -22, y: 16 }], COLOR.limeMid, 5, true);
    new this.zdog.RoundedRect({ addTo: folder, width: 44, height: 22, cornerRadius: 3, stroke: 5, color: COLOR.lime, fill: true, translate: { y: 5 } });
    this.line(folder, -14, 5, 18, COLOR.limeDark);
    return (now, strength) => { folder.translate.y = Math.sin(now * 1.5) * 3 * strength; };
  }

  /** Mobile application: a phone with tiles and a message. */
  private mobile(add: AddPart): Tick {
    const phone = this.panel(add({ x: -6 }, { y: 60 }), 66, 122, COLOR.graphite3, COLOR.limeDark);
    new this.zdog.RoundedRect({ addTo: phone, width: 56, height: 108, cornerRadius: 6, stroke: 3, color: COLOR.graphite1, fill: true });
    this.line(phone, -8, -50, 16, COLOR.graphite3);
    this.line(phone, -20, -18, 26, COLOR.limePale, 6);
    this.line(phone, -20, -7, 38, COLOR.graphite3);
    this.line(phone, -9, 50, 18, COLOR.graphite3, 3);
    const tiles = new this.zdog.Group({ addTo: add({ y: 23, z: 6 }, { x: -70, z: 50 }, phone) });
    [COLOR.lime, COLOR.olive, COLOR.olive, COLOR.limeMid].forEach((color, i) => new this.zdog.RoundedRect({
      addTo: tiles, width: 16, height: 16, cornerRadius: 4, stroke: 3, color, fill: true, translate: { x: i % 2 ? 12 : -12, y: i < 2 ? -13 : 11 },
    }));
    this.outline(tiles, [{ x: -16, y: -13 }, { x: -13, y: -10 }, { x: -8, y: -16 }], COLOR.ink, 3);
    const message = new this.zdog.Group({ addTo: add({ x: 40, y: -42, z: 30 }, { x: 80, y: -50, z: 60 }) });
    this.outline(message, [
      { x: -26, y: -13 }, { x: 26, y: -13 }, { x: 26, y: 12 }, { x: -12, y: 12 }, { x: -20, y: 20 }, { x: -20, y: 12 }, { x: -26, y: 12 },
    ], COLOR.lime, 6, true);
    this.dot(message, -17, -1, 12, COLOR.ink);
    this.line(message, -4, -5, 24, COLOR.limeDark);
    this.line(message, -4, 4, 16, COLOR.limeDark);
    return (now, strength) => {
      message.translate.y = Math.sin(now * 1.7) * 3 * strength;
      message.rotate.z = Math.sin(now * 1.2) * 0.04 * strength;
    };
  }

  /** System audit: a report with checks and one warning, a magnifying glass over it. */
  private audit(add: AddPart): Tick {
    const report = this.panel(add({ x: -8, y: 2 }, { y: 60 }), 90, 112, COLOR.graphite2, COLOR.limeDark);
    [44, 34, 40, 28].forEach((width, i) => {
      const y = -34 + i * 20;
      if (i === 2) {
        this.outline(report, [{ x: -29, y: y - 6 }, { x: -29, y: y + 1 }], COLOR.warning, 4.5);
        this.dot(report, -29, y + 7, 4.5, COLOR.warning);
      } else {
        this.outline(report, [{ x: -34, y }, { x: -30, y: y + 4 }, { x: -23, y: y - 5 }], COLOR.lime, 4);
      }
      this.line(report, -12, y, width, COLOR.graphite3);
    });
    new this.zdog.RoundedRect({
      addTo: add({ x: -8, y: -56, z: 6 }, { y: -50, z: 40 }), width: 34, height: 10, cornerRadius: 4, stroke: 5, color: COLOR.limeMid, fill: true,
    });
    const glass = new this.zdog.Group({ addTo: add({ x: 32, y: 18, z: 36 }, { x: 80, y: 40, z: 60 }) });
    this.outline(glass, [{ x: 17, y: 17 }, { x: 32, y: 32 }], COLOR.limePale, 11);
    new this.zdog.Ellipse({ addTo: glass, diameter: 44, stroke: 1, fill: true, color: COLOR.glass });
    new this.zdog.Ellipse({ addTo: glass, diameter: 44, stroke: 7, color: COLOR.lime });
    this.outline(glass, [{ x: -9, y: 1 }, { x: -3, y: 7 }, { x: 10, y: -8 }], COLOR.limePale, 6);
    return (now, strength) => {
      glass.translate.x = Math.sin(now * 1.1) * 5 * strength;
      glass.translate.y = Math.cos(now * 0.9) * 4 * strength;
    };
  }
}
