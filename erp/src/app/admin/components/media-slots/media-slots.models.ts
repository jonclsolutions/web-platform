/**
 * @file media-slots.models.ts
 * @path src/app/admin/components/media-slots/media-slots.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Media slots of an application in the admin (API `media/{module}`): the places of
 *   the public pages whose image / video may be changed, what to upload there and what is stored;
 *   the checks done before an upload (the API checks again - type by content), the warnings about
 *   an image that would look poor on the page (too small, another shape - cropped), the scaling
 *   of a large image in the browser before the upload, and the address of a default file.
 * @dependencies public/media/media.models (MediaPayload)
 */

import { MediaPayload } from '../../../public/media/media.models';

/** A slot with its stored medium (API CoreMediaController::index()). */
export interface MediaSlotInfo {
  key: string;
  type: 'image' | 'video';
  /** Page of the website (`home`, `services`) - the admin groups by it. */
  page: string;
  /** Shape of the place (px). */
  width: number;
  height: number;
  /** Largest upload (KB). */
  max_kb: number;
  /** Default file of the page (frontend asset), null = nothing (a placeholder). */
  default: string | null;
  /** Part of an image of another shape the page keeps (CSS object-position): center | top. */
  crop?: 'center' | 'top';
  /** Widest stored width (px) - a larger image is scaled down to it in the browser before the upload. */
  max_width?: number;
  /** Stored lossless (screenshots): a scaled image is sent as PNG, never as a lossy WebP. */
  lossless?: boolean;
  /** Stored medium, null = the default. */
  media: MediaPayload | null;
}

/** Answer of `media/{module}`. */
export interface MediaSlotsResponse {
  slots: MediaSlotInfo[];
  can_update: boolean;
}

/** Image types accepted (never SVG - it may carry a script). */
export const MEDIA_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
/** Video types accepted. */
export const MEDIA_VIDEO_TYPES = ['video/mp4', 'video/webm'];
/** Largest poster image (KB) - API MediaSlot::POSTER_MAX_KB. */
export const MEDIA_POSTER_MAX_KB = 5120;
/**
 * Largest image chosen in the admin (MB) - it is scaled down in the browser before the upload, so
 * the API (10 MB per slot) only ever gets the size the page needs.
 */
export const MEDIA_SOURCE_MAX_MB = 64;
/** Most pixels of a chosen image (64 Mpx - an 8K wallpaper has 33 Mpx); more would strain the browser. */
export const MEDIA_SOURCE_MAX_PIXELS = 64_000_000;
/** Longest side of a chosen image (px) - the limit of a canvas in the browsers. */
export const MEDIA_SOURCE_MAX_SIDE = 16384;
/** Quality of an image scaled down in the browser (WebP / JPEG); the second try when it is too big. */
const PREPARE_QUALITIES = [0.92, 0.82];
/** Allowed difference of the shape of an image from its place (10 %) before the crop warning. */
export const MEDIA_ASPECT_TOLERANCE = 0.1;
/**
 * Smallest share of the recommended size before the "blurred" warning (75 %) - the recommended
 * sizes are for sharp high-density screens, a slightly smaller image still looks fine.
 */
export const MEDIA_SMALL_SHARE = 0.75;

/** Extensions accepted when the browser does not know the type of a file (`file.type` empty). */
const EXTENSIONS: Record<'image' | 'video', string[]> = {
  image: ['jpg', 'jpeg', 'png', 'webp'],
  video: ['mp4', 'webm'],
};

/** Why an image would look poor in its slot (asked before the upload). */
export type MediaImageWarning = 'small' | 'shape';

/** Size of a chosen image (px, as the browser shows it - EXIF orientation applied). */
export interface MediaImageSize {
  width: number;
  height: number;
}

/**
 * @description Address of a default file of a page (an asset of this application).
 * @param path `assets/images/…`.
 * @returns `/assets/images/…`.
 */
export function defaultMediaUrl(path: string | null): string | null {
  return path ? `/${path.replace(/^\/+/, '')}` : null;
}

/**
 * @description Why a file cannot be uploaded to a slot (checked before the upload).
 * @param file Chosen file.
 * @param kind image | video | poster.
 * @param maxKb Largest size (KB).
 * @returns 'type' | 'size' | null (fine).
 */
export function mediaFileProblem(file: File, kind: 'image' | 'video' | 'poster', maxKb: number): 'type' | 'size' | null {
  const group = kind === 'video' ? 'video' : 'image';
  const types = group === 'video' ? MEDIA_VIDEO_TYPES : MEDIA_IMAGE_TYPES;
  if (file.type) {
    if (!types.includes(file.type)) return 'type';
  } else {
    // some systems do not report a type (unknown extension) - the extension decides, the API checks the content
    const extension = file.name.split('.').pop()?.toLowerCase() ?? '';
    if (!EXTENSIONS[group].includes(extension)) return 'type';
  }
  if (file.size > maxKb * 1024) return 'size';
  return null;
}

/**
 * @description Loads a chosen image in the browser (nothing is uploaded); the EXIF orientation of
 *   a photo is applied by the browser.
 * @param file Image file.
 * @returns The decoded image, null when the browser cannot read it (not a real image).
 */
function loadImage(file: File): Promise<HTMLImageElement | null> {
  return new Promise(resolve => {
    const url = URL.createObjectURL(file);
    const image = new Image();
    const done = (result: HTMLImageElement | null) => {
      URL.revokeObjectURL(url);
      resolve(result);
    };
    image.onload = () => done(image.naturalWidth > 0 ? image : null);
    image.onerror = () => done(null);
    image.src = url;
  });
}

/**
 * @description Reads the size of a chosen image in the browser (nothing is uploaded).
 * @param file Image file.
 * @returns Its size, null when the browser cannot read it (not a real image).
 */
export async function readImageSize(file: File): Promise<MediaImageSize | null> {
  const image = await loadImage(file);
  return image ? { width: image.naturalWidth, height: image.naturalHeight } : null;
}

/**
 * @description Whether a chosen image is over what the admin takes (it is refused at once).
 * @param size Size of the image.
 * @returns true = too large.
 */
export function mediaImageTooLarge(size: MediaImageSize): boolean {
  return size.width > MEDIA_SOURCE_MAX_SIDE || size.height > MEDIA_SOURCE_MAX_SIDE || size.width * size.height > MEDIA_SOURCE_MAX_PIXELS;
}

/** The place of an image: its shape and the widest stored width. */
export interface MediaImageBox {
  width: number;
  height: number;
  maxWidth: number;
  /** Keep the image lossless (PNG) when it is scaled - the server stores it as lossless WebP. */
  lossless?: boolean;
}

/**
 * @description Size an image is scaled down to before the upload: just large enough to fill the
 *   place at its widest stored width (also its height - the page crops with `object-fit: cover`);
 *   never scaled up.
 * @param size Size of the image.
 * @param box Place of the image.
 * @returns The target size (the same when it is not larger).
 */
export function mediaScaledSize(size: MediaImageSize, box: MediaImageBox): MediaImageSize {
  const neededHeight = box.maxWidth * (box.height / box.width);
  const scale = Math.min(1, Math.max(box.maxWidth / size.width, neededHeight / size.height));
  return scale >= 1 ? size : { width: Math.max(1, Math.round(size.width * scale)), height: Math.max(1, Math.round(size.height * scale)) };
}

/**
 * @description Prepares a chosen image for the upload: a larger one is scaled down to the size the
 *   page needs (mediaScaledSize) and encoded as WebP in high quality (JPEG / PNG where the browser
 *   cannot encode WebP; PNG for a lossless place - screenshots); one that fits is sent as it is. Large photos and wallpapers then upload in
 *   seconds and the server never has to decode tens of megapixels.
 * @param file Chosen image.
 * @param size Its size (readImageSize).
 * @param box Place of the image.
 * @param maxKb Largest upload of the slot (KB).
 * @returns The file to upload, null when even the scaled image is over maxKb.
 */
export async function prepareMediaImage(file: File, size: MediaImageSize, box: MediaImageBox, maxKb: number): Promise<File | null> {
  const target = mediaScaledSize(size, box);
  const limit = maxKb * 1024;
  if (target.width === size.width && target.height === size.height && file.size <= limit) return file;
  const image = await loadImage(file);
  if (!image) return null;
  const canvas = drawScaled(image, target);
  if (box.lossless) {
    // a screenshot: lossless PNG (a lossy step here would blur its text before the server)
    const blob = await canvasBlob(canvas, 'image/png', 1);
    return blob && blob.size <= limit
      ? new File([blob], `${file.name.replace(/\.[^.]+$/, '') || 'image'}.png`, { type: 'image/png' })
      : null;
  }
  const fallback = file.type === 'image/jpeg' ? 'image/jpeg' : 'image/png';
  for (const quality of PREPARE_QUALITIES) {
    let blob = await canvasBlob(canvas, 'image/webp', quality);
    if (blob && blob.type !== 'image/webp') blob = await canvasBlob(canvas, fallback, quality);
    if (blob && blob.size <= limit) {
      const extension = blob.type === 'image/webp' ? 'webp' : blob.type === 'image/jpeg' ? 'jpg' : 'png';
      return new File([blob], `${file.name.replace(/\.[^.]+$/, '') || 'image'}.${extension}`, { type: blob.type });
    }
  }
  return null;
}

/**
 * @description Draws an image at a smaller size; a large reduction goes in halves first (a single
 *   big step would look jagged in some browsers).
 * @param image Decoded image.
 * @param target Size.
 * @returns Canvas of the target size.
 */
function drawScaled(image: HTMLImageElement, target: MediaImageSize): HTMLCanvasElement {
  let source: CanvasImageSource = image;
  let width = image.naturalWidth;
  let height = image.naturalHeight;
  while (width / 2 >= target.width && height / 2 >= target.height) {
    width = Math.round(width / 2);
    height = Math.round(height / 2);
    source = drawInto(source, width, height);
  }
  return drawInto(source, target.width, target.height);
}

/** @returns A canvas with the source drawn at the size (smooth, high quality). */
function drawInto(source: CanvasImageSource, width: number, height: number): HTMLCanvasElement {
  const canvas = document.createElement('canvas');
  canvas.width = width;
  canvas.height = height;
  const context = canvas.getContext('2d')!;
  context.imageSmoothingEnabled = true;
  context.imageSmoothingQuality = 'high';
  context.drawImage(source, 0, 0, width, height);
  return canvas;
}

/** @returns The canvas encoded (null when the browser fails). */
function canvasBlob(canvas: HTMLCanvasElement, type: string, quality: number): Promise<Blob | null> {
  return new Promise(resolve => canvas.toBlob(blob => resolve(blob), type, quality));
}

/**
 * @description What would make an image look poor in a place of the given shape: smaller than
 *   75 % of the place (blurred) or another shape by more than 10 % (the page crops its edges -
 *   `object-fit: cover`).
 * @param size Size of the image.
 * @param width Width of the place (px).
 * @param height Height of the place (px).
 * @returns The warnings (empty = fine).
 */
export function mediaImageWarnings(size: MediaImageSize, width: number, height: number): MediaImageWarning[] {
  const warnings: MediaImageWarning[] = [];
  if (size.width < width * MEDIA_SMALL_SHARE || size.height < height * MEDIA_SMALL_SHARE) warnings.push('small');
  const ratio = (size.width / size.height) / (width / height);
  if (Math.abs(ratio - 1) > MEDIA_ASPECT_TOLERANCE) warnings.push('shape');
  return warnings;
}
