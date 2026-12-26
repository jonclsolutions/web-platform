/**
 * @file shrink-image.spec.ts
 * @path src/app/shared/utils/shrink-image.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of shrinkImage: size, proportions, type and name of the copy, files that cannot be shrunk.
 * @dependencies Jasmine, canvas
 */

import { shrinkImage } from './shrink-image';

describe('shrinkImage', () => {
  /** An image filled with noise (it does not compress well). */
  const noise = async (width: number, height: number, type: string, name: string): Promise<File> => {
    const canvas = document.createElement('canvas');
    [canvas.width, canvas.height] = [width, height];
    const context = canvas.getContext('2d')!;
    const pixels = context.createImageData(width, height);
    // A fixed sequence, so the test is the same every time; the first pixel is transparent.
    for (let i = 0, seed = 1; i < pixels.data.length; i++) {
      seed = (seed * 16807) % 2147483647;
      pixels.data[i] = i % 4 === 3 ? (i === 3 ? 0 : 255) : seed % 256;
    }
    context.putImageData(pixels, 0, 0);
    const blob = await new Promise<Blob | null>(resolve => canvas.toBlob(resolve, type, 1));
    return new File([blob!], name, { type });
  };
  const sizeOf = async (file: File) => { const b = await createImageBitmap(file); const s = [b.width, b.height]; b.close(); return s; };

  /**
   * @description A large photo gets a longest side of 2400 px and keeps its proportions, type and name.
   * @input  JPG 3000 × 1500, limit 20 MB
   * @output JPG 2400 × 1200 named foto.jpg
   */
  it('makes a smaller copy of a photo', async () => {
    const copy = await shrinkImage(await noise(3000, 1500, 'image/jpeg', 'foto.jpeg'), 20 * 1024 * 1024);
    expect([copy!.name, copy!.type]).toEqual(['foto.jpg', 'image/jpeg']);
    expect(await sizeOf(copy!)).toEqual([2400, 1200]);
  });

  /**
   * @description The copy is made smaller until it fits; a PNG becomes WebP. A small image is not enlarged.
   * @input  PNG 600 × 400 with a limit of a third of its size; the same with a limit it fits
   * @output WebP within the limit, narrower than 600; WebP 600 × 400
   */
  it('shrinks until the copy fits', async () => {
    const png = await noise(600, 400, 'image/png', 'logo.v2.png');
    const tight = await shrinkImage(png, 60 * 1024);
    expect(tight!.size).toBeLessThanOrEqual(60 * 1024);
    expect([tight!.name, tight!.type]).toEqual(['logo.v2.webp', 'image/webp']);
    expect((await sizeOf(tight!))[0]).toBeLessThan(600);
    expect(await sizeOf((await shrinkImage(png, 5 * 1024 * 1024))!)).toEqual([600, 400]);
  });

  /**
   * @description No copy of a file that is no image or that cannot fit.
   * @input  text named .png; an image with a limit of 10 bytes
   * @output null, null
   */
  it('gives nothing when it cannot be done', async () => {
    expect(await shrinkImage(new File(['x'], 'a.png', { type: 'image/png' }), 1024)).toBeNull();
    expect(await shrinkImage(await noise(50, 50, 'image/png', 'a.png'), 10)).toBeNull();
  });
});
