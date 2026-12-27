/**
 * @file service-models.spec.ts
 * @path src/app/apps/web/public/services/models/service-models.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the 3D models of the Services page: the spring of the parts, every
 *   model draws itself, nothing is drawn before the entry, a resting model is not drawn again
 *   (also the chosen one after 5 s, until the mouse moves).
 * @dependencies zdog (the real library), a detached canvas
 */
import {
  CARD_MODEL_HEIGHT, CARD_MODEL_WIDTH, CARD_MODEL_ZOOM, MODEL_HEIGHT, MODEL_WIDTH, ServiceModel, ServiceModelName, ZdogModule, springAt
} from './service-models';

describe('service models', () => {
  const NO_POINTER = { x: 0, y: 0 };
  let zdog: ZdogModule;

  beforeAll(async () => {
    const module = await import('zdog');
    zdog = (module as unknown as { default?: ZdogModule }).default ?? module;
  });

  /** A model on a new canvas. */
  function create(name: ServiceModelName): { canvas: HTMLCanvasElement; model: ServiceModel } {
    const canvas = document.createElement('canvas');
    const card = ['desktop', 'mobile', 'audit'].includes(name);
    canvas.width = card ? CARD_MODEL_WIDTH : MODEL_WIDTH;
    canvas.height = card ? CARD_MODEL_HEIGHT : MODEL_HEIGHT;
    return { canvas, model: new ServiceModel(zdog, name, canvas, card ? CARD_MODEL_ZOOM : undefined) };
  }

  /** Number of painted pixels of a canvas. */
  function painted(canvas: HTMLCanvasElement): number {
    const { data } = canvas.getContext('2d')!.getImageData(0, 0, canvas.width, canvas.height);
    let count = 0;
    for (let i = 3; i < data.length; i += 4) if (data[i]) count++;
    return count;
  }

  /**
   * @description The spring starts at 0, overshoots a little and settles at 1.
   * @input times -1, 0, 0.3, 3 s.
   * @output 0, 0, over 1 but under 1.2, 1 (3 decimals).
   */
  it('moves the parts on the spring of the public web', () => {
    expect([springAt(-1), springAt(0)]).toEqual([0, 0]);
    const peak = Math.max(...Array.from({ length: 60 }, (_v, i) => springAt(i / 60)));
    expect(peak).toBeGreaterThan(1);
    expect(peak).toBeLessThan(1.2);
    expect(springAt(3)).toBeCloseTo(1, 3);
  });

  /**
   * @description Every model has a drawing and it fits its canvas in the pose of the chosen one.
   * @input the seven names, rest(true).
   * @output more than 5 % of the canvas painted, nothing on its left, right and upper edge.
   */
  it('draws every model inside its canvas', () => {
    for (const name of ['web', 'app', 'shop', 'server', 'desktop', 'mobile', 'audit'] as const) {
      const { canvas, model } = create(name);
      model.rest(true);
      expect(painted(canvas)).withContext(name).toBeGreaterThan(canvas.width * canvas.height * 0.05);
      const context = canvas.getContext('2d')!;
      const edges = [[0, 0, 1, canvas.height], [canvas.width - 1, 0, 1, canvas.height], [0, 0, canvas.width, 1]] as const;
      for (const [x, y, w, h] of edges) {
        expect(context.getImageData(x, y, w, h).data.some((value, i) => i % 4 === 3 && value > 0)).withContext(name).toBeFalse();
      }
    }
  });

  /**
   * @description The lime button of the website window is not hidden behind the turned window.
   * @input the website at rest, chosen and not chosen; the area left from the middle under the text.
   * @output lime pixels in it.
   */
  it('shows the button of the website', () => {
    for (const chosen of [true, false]) {
      const { canvas, model } = create('web');
      model.rest(chosen);
      const ratio = canvas.width / MODEL_WIDTH;
      const { data } = canvas.getContext('2d')!.getImageData(60 * ratio, 190 * ratio, 70 * ratio, 40 * ratio);
      let lime = 0;
      for (let i = 0; i < data.length; i += 4) if (data[i] === 198 && data[i + 1] === 242 && data[i + 2] === 78) lime++;
      expect(lime).withContext(`chosen ${chosen}`).toBeGreaterThan(100);
    }
  });

  /**
   * @description No part gets behind another one when the mouse turns the model as far as it goes.
   * @input every model turned to the left and to the right end; the colour only its front part has.
   * @output pixels of that colour (the pulse, the tag, the window, the message, the glass ...).
   */
  it('keeps the parts in front in every turn', () => {
    const PALE = [232, 251, 184];
    const INK = [11, 11, 12];
    const front: [ServiceModelName, number[]][] = [
      ['web', PALE], ['app', INK], ['shop', INK], ['server', INK], ['desktop', PALE], ['mobile', INK], ['audit', PALE],
    ];
    for (const [name, color] of front) {
      for (const x of [-1, 1]) {
        const { canvas, model } = create(name);
        model.enter(0);
        for (let i = 0; i < 160; i++) model.step(i * 0.05, 0.05, true, { x, y: 1 });
        const { data } = canvas.getContext('2d')!.getImageData(0, 0, canvas.width, canvas.height);
        let count = 0;
        for (let i = 0; i < data.length; i += 4) if (data[i + 3] === 255 && color.every((value, c) => data[i + c] === value)) count++;
        expect(count).withContext(`${name} ${x}`).toBeGreaterThan(20);
      }
    }
  });

  /**
   * @description Nothing is drawn before the entry and during its delay; then the parts fly in.
   * @input step without enter; enter(0.1) + a step of 0.2 s (the delay) + a step of 0.5 s.
   * @output 0, 0, painted.
   */
  it('waits for its turn', () => {
    const { canvas, model } = create('shop');
    model.step(1, 0.2, false, NO_POINTER);
    expect(painted(canvas)).toBe(0);
    model.enter(0.1);
    model.step(1.2, 0.2, false, NO_POINTER);
    expect(painted(canvas)).toBe(0);
    model.step(1.7, 0.5, false, NO_POINTER);
    expect(painted(canvas)).toBeGreaterThan(0);
  });

  /**
   * @description A model is drawn until it rests; the chosen one moves on its own at most 5 s
   *   (WCAG 2.2.2), then only the mouse moves it.
   * @input both for 8 s in steps of 0.05 s, the canvas cleared, a step; a step with the mouse.
   * @output stays empty; the chosen one is painted after the mouse moved, the other one is not.
   */
  it('does not draw a resting model again', () => {
    for (const chosen of [false, true]) {
      const { canvas, model } = create('server');
      model.enter(0);
      for (let i = 0; i < 160; i++) model.step(i * 0.05, 0.05, chosen, NO_POINTER);
      const context = canvas.getContext('2d')!;
      context.setTransform(1, 0, 0, 1, 0, 0);
      context.clearRect(0, 0, canvas.width, canvas.height);
      model.step(8, 0.05, chosen, NO_POINTER);
      expect(painted(canvas)).withContext(`chosen ${chosen}`).toBe(0);
      model.step(8.05, 0.05, chosen, { x: 1, y: 0 });
      expect(painted(canvas) > 0).withContext(`chosen ${chosen}`).toBe(chosen);
    }
  });

  /**
   * @description wake() brings a resting model to life for a moment.
   * @input the phone at rest, its canvas cleared; wake() + a step.
   * @output painted again.
   */
  it('wakes under the mouse', () => {
    const { canvas, model } = create('mobile');
    model.enter(0);
    for (let i = 0; i < 160; i++) model.step(i * 0.05, 0.05, true, NO_POINTER);
    const context = canvas.getContext('2d')!;
    context.setTransform(1, 0, 0, 1, 0, 0);
    context.clearRect(0, 0, canvas.width, canvas.height);
    model.wake();
    model.step(8, 0.05, true, NO_POINTER);
    expect(painted(canvas)).toBeGreaterThan(0);
  });
});
