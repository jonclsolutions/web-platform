/**
 * @file hero-tiles.config.ts
 * @path src/app/apps/web/public/home/hero-tiles.config.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Icon tiles of the home hero (design 2026-12, variant A): they float around the
 *   headline, lean after the mouse and, while the pinned hero scrolls, fly down and land as small
 *   icons in the bar of the admin screen (HomeComponent.renderHero). Decorative only (aria-hidden),
 *   desktop only (hidden in the phone / tablet layout).
 * @note Icons are our own 24 × 24 stroke drawings (path data, no icon library). The position is the
 *   tile centre in % of the hero stage; `turn` / `depth` / `size` set its look and mouse parallax.
 */

/** One tile of the hero. */
export interface HeroTile {
  /** Stable key (track, tests). */
  key: string;
  /** Path data of the 24 × 24 stroke icon. */
  icon: string;
  /** Centre of the tile, % of the stage width. */
  x: number;
  /** Centre of the tile, % of the stage height. */
  y: number;
  /** Tile size in px. */
  size: number;
  /** Resting tilt in degrees. */
  turn: number;
  /** Mouse parallax in px (how far it leans at the edge of the screen). */
  depth: number;
  /** Look: filled with the accent, a lighter surface, or the default card surface. */
  tone: 'fill' | 'soft' | 'plain';
}

export const HERO_TILES: readonly HeroTile[] = [
  { key: 'code', icon: 'M8 7l-5 5 5 5M16 7l5 5-5 5M13.5 5l-3 14', x: 10.4, y: 22.8, size: 70, turn: -8, depth: 18, tone: 'fill' },
  { key: 'db', icon: 'M5 6a7 3 0 1 0 14 0a7 3 0 1 0-14 0M5 6v12c0 1.7 3.1 3 7 3s7-1.3 7-3V6M5 12c0 1.7 3.1 3 7 3s7-1.3 7-3', x: 5.6, y: 42.2, size: 58, turn: 9, depth: 28, tone: 'plain' },
  { key: 'shield', icon: 'M12 3l7 3v6c0 4.4-3 7.6-7 9-4-1.4-7-4.6-7-9V6zM9 12l2 2 4-4', x: 14.9, y: 57.8, size: 62, turn: -5, depth: 14, tone: 'soft' },
  { key: 'gear', icon: 'M9 12a3 3 0 1 0 6 0a3 3 0 1 0-6 0M12 2.5v3M12 18.5v3M2.5 12h3M18.5 12h3M5.3 5.3l2.1 2.1M16.6 16.6l2.1 2.1M5.3 18.7l2.1-2.1M16.6 7.4l2.1-2.1', x: 27.1, y: 13.3, size: 50, turn: 12, depth: 30, tone: 'plain' },
  { key: 'lock', icon: 'M7 11h10a2 2 0 0 1 2 2v6a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-6a2 2 0 0 1 2-2zM8 11V8a4 4 0 0 1 8 0v3', x: 73.6, y: 12.8, size: 52, turn: -10, depth: 26, tone: 'plain' },
  { key: 'cloud', icon: 'M7 18h10a4 4 0 0 0 .6-7.95A6 6 0 0 0 6.2 9.2 4.5 4.5 0 0 0 7 18z', x: 88.2, y: 21.1, size: 64, turn: 7, depth: 20, tone: 'plain' },
  { key: 'phone', icon: 'M9.5 2.5h5a2.5 2.5 0 0 1 2.5 2.5v14a2.5 2.5 0 0 1-2.5 2.5h-5A2.5 2.5 0 0 1 7 19V5a2.5 2.5 0 0 1 2.5-2.5zM11 18.5h2', x: 93.8, y: 40, size: 56, turn: -9, depth: 24, tone: 'soft' },
  { key: 'chart', icon: 'M4 20V10M10 20V4M16 20v-7M22 20H2', x: 84.4, y: 57.8, size: 66, turn: 6, depth: 12, tone: 'fill' },
];
