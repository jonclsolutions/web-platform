/**
 * @file media.models.ts
 * @path src/app/public/media/media.models.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Media of the public pages changed in the admin (API core_media, AppManifest::mediaSlots()):
 *   what the API sends about a stored file and how a page builds its addresses. A page without a
 *   stored medium shows its default file (its own template).
 * @dependencies environment (public_storage_url)
 */

import { environment } from '../../../environments/environment';

/** One stored width of an image (`srcset`). */
export interface MediaVariant {
  width: number;
  /** Path on the public disk (`media/web/…webp`). */
  path: string;
}

/** A stored medium of a slot (API `MediaStore::payload()`). */
export interface MediaPayload {
  type: 'image' | 'video';
  /** Main file: an image the widest width up to the place, a video the video. */
  path: string;
  /** Images: every stored width (ascending). */
  variants: MediaVariant[];
  /** Video: its poster image (null = none). */
  poster_path: string | null;
  width: number | null;
  height: number | null;
  /** Admin only: size of the upload (bytes). */
  size_bytes?: number;
  updated_at?: string | null;
}

/** Stored media of an application by the key of the slot. */
export type MediaMap = Record<string, MediaPayload>;

/**
 * @description Address of a file of the public disk.
 * @param path Path on the disk (an absolute URL unchanged).
 * @returns `/storage/<path>`.
 */
export function mediaUrl(path: string): string {
  if (!path) return '';
  return /^https?:\/\//.test(path) ? path : `${environment.public_storage_url}/${path}`;
}

/**
 * @description `srcset` of a stored image (every width), '' for one width only.
 * @param media Stored image.
 * @returns `"/storage/a-800.webp 800w, /storage/a-1600.webp 1600w"`.
 */
export function mediaSrcset(media: MediaPayload): string {
  const variants = media.variants ?? [];
  return variants.length > 1 ? variants.map(v => `${mediaUrl(v.path)} ${v.width}w`).join(', ') : '';
}

/** Attribute of an element of a page showing a slot (`web:home.hero`) - the visual editor finds it. */
export const MEDIA_SLOT_ATTRIBUTE = 'data-jsw-media';

/**
 * Flag attribute of an element showing an uploaded file (not the default) - the CSS of the page
 * fits it into the frame of the default (`object-fit: cover`).
 */
export const MEDIA_STORED_ATTRIBUTE = 'data-jsw-media-stored';
