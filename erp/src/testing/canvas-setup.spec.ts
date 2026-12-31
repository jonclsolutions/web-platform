/**
 * @file canvas-setup.spec.ts
 * @path src/testing/canvas-setup.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the test-browser setup: canvas.toBlob does not wait for the idle time of the page.
 * @dependencies canvas-setup.ts (loaded as a polyfill of the target "test")
 */

describe('canvas-setup', () => {
  /** A picture from canvas.toBlob. */
  const blobOf = (canvas: HTMLCanvasElement, type?: string) => new Promise<Blob | null>(resolve => canvas.toBlob(resolve, type));

  /**
   * @description Pictures are encoded at once on a page that is never idle, asynchronously, in the asked format and size.
   * @input a page kept busy by timers; 5 PNGs of 300 × 200, one WebP; a canvas without a size.
   * @output all within a second (Chrome alone needs a second for each); image/png 300 × 200; image/webp; null.
   */
  it('encodes pictures on a busy page without waiting', async () => {
    const busy = setInterval(() => { for (const end = performance.now() + 15; performance.now() < end;); });
    const canvas = document.createElement('canvas');
    [canvas.width, canvas.height] = [300, 200];
    canvas.getContext('2d')!.fillRect(0, 0, 300, 200);
    try {
      let later = false;
      canvas.toBlob(() => expect(later).toBeTrue());
      later = true;

      const start = performance.now();
      let png: Blob | null = null;
      for (let i = 0; i < 5; i++) png = await blobOf(canvas);
      expect(performance.now() - start).toBeLessThan(1000);
      expect(png!.type).toBe('image/png');
      const bitmap = await createImageBitmap(png!);
      expect([bitmap.width, bitmap.height]).toEqual([300, 200]);
      bitmap.close();
      expect((await blobOf(canvas, 'image/webp'))!.type).toBe('image/webp');
      canvas.width = 0;
      expect(await blobOf(canvas)).toBeNull();
    } finally {
      clearInterval(busy);
    }
  });
});
