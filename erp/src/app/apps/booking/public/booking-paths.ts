/**
 * @file booking-paths.ts
 * @path src/app/apps/booking/public/booking-paths.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Where the pages of the reservations link to: the standalone pages (`/booking…`) or
 *   the pages for embedding into a page of the site (`/booking/embed…` - EmbedRegistry of the API;
 *   provided by their route) - the list, its events and the way back stay inside the frame.
 * @dependencies none
 */

import { InjectionToken } from '@angular/core';

/** Base of the links of the reservation pages. */
export interface BookingPaths {
  /** Path of the list (`/booking`, `/booking/embed`); an event is `<base>/<slug>`. */
  base: string;
  /** The pages are shown inside a frame of another page. */
  embedded: boolean;
}

/** The standalone pages of the reservations. */
export const BOOKING_STANDALONE_PATHS: BookingPaths = { base: '/booking', embedded: false };

/** The pages for embedding. */
export const BOOKING_EMBED_PATHS: BookingPaths = { base: '/booking/embed', embedded: true };

/** The paths of the current pages (the standalone ones unless the route provides others). */
export const BOOKING_PATHS = new InjectionToken<BookingPaths>('BOOKING_PATHS', { factory: () => BOOKING_STANDALONE_PATHS });

/** Navigation state: an event was opened from the embedded list (its way back is shown). */
export const BOOKING_FROM_LIST_STATE = 'bookingFromList';
