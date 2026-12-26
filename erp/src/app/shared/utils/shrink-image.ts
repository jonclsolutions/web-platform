/**
 * @file shrink-image.ts
 * @path src/app/shared/utils/shrink-image.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Smaller copy of an image chosen from the computer, made in the browser before it is sent. The orientation of a phone photo is applied and the
 *   hidden data of the original (place, time, device) are not in the copy.
 * @usage `const smaller = await shrinkImage(file, 5 * 1024 * 1024);`
 * @dependencies createImageBitmap, canvas
 */

/** Longest side of the first attempt (px) - more than any page of the web shows. */
const FIRST_SIDE = 2400;

/** Quality of the stored copy. */
const QUALITY = 0.9;

/** Attempts, each with a side of three quarters of the one before. */
const ATTEMPTS = 6;

/** Extension of the name by the type of the copy. */
const EXTENSIONS: Record<string, string> = { 'image/jpeg': 'jpg', 'image/webp': 'webp', 'image/png': 'png' };

/**
 * @description Shrinks an image until it fits. A JPG stays a JPG; a PNG and a WebP become WebP, which keeps the transparency (a browser that cannot write WebP gives PNG).
 * @param file Image the browser can decode.
 * @param maxBytes Largest size of the copy.
 * @returns The copy, or null when the image cannot be read or made small enough.
 */
export async function shrinkImage(file: File, maxBytes: number): Promise<File | null> {
  let bitmap: ImageBitmap | null = null;
  try {
    bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
    let scale = Math.min(1, FIRST_SIDE / Math.max(bitmap.width, bitmap.height));
    for (let attempt = 0; attempt < ATTEMPTS; attempt++, scale *= 0.75) {
      const blob = await draw(bitmap, scale, file.type === 'image/jpeg' ? 'image/jpeg' : 'image/webp');
      if (blob && blob.size <= maxBytes) {
        return new File([blob], `${file.name.replace(/\.[^.]+$/, '')}.${EXTENSIONS[blob.type] ?? 'jpg'}`, { type: blob.type });
      }
    }
    return null;
  } catch {
    return null; // a damaged file
  } finally {
    bitmap?.close();
  }
}

/** @description The image drawn at a scale as a file of the type (null = the browser could not make it). */
function draw(bitmap: ImageBitmap, scale: number, type: string): Promise<Blob | null> {
  const canvas = document.createElement('canvas');
  canvas.width = Math.max(1, Math.round(bitmap.width * scale));
  canvas.height = Math.max(1, Math.round(bitmap.height * scale));
  const context = canvas.getContext('2d');
  if (!context) return Promise.resolve(null);
  context.imageSmoothingQuality = 'high';
  context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
  return new Promise(resolve => canvas.toBlob(resolve, type, QUALITY));
}
