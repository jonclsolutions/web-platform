/**
 * @file web-icon.component.ts
 * @path src/app/apps/web/public/components/web-icon/web-icon.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Small stroke icons of the public web (own drawings, 24 × 24, design 2026-12):
 *   the chips of the "Who we work for" cards (About us), the next steps and the contact chips
 *   (Contact), the cards of the system map (Home) and the technologies (Services).
 *   Decorative only
 *   (aria-hidden).
 * @dependencies none
 */
import { ChangeDetectionStrategy, Component, Input } from '@angular/core';

/** Names of the icons. */
export type WebIconName = 'person' | 'team' | 'refresh' | 'globe' | 'layers' | 'box'
  | 'chat' | 'doc' | 'calendar' | 'pen' | 'key' | 'mail' | 'phone'
  | 'shield' | 'list' | 'layout' | 'plug' | 'devices' | 'lifebuoy' | 'monitor' | 'search' | 'smartphone' | 'card' | 'check' | 'clock';

/** Path data of every icon (circles and rectangles written as paths, stroke only). */
const ICONS: Record<WebIconName, readonly string[]> = {
  person: ['M8.4 8a3.6 3.6 0 1 0 7.2 0a3.6 3.6 0 1 0 -7.2 0', 'M5 20c.8-3.6 3.6-5.6 7-5.6s6.2 2 7 5.6'],
  team: [
    'M6 8.5a3 3 0 1 0 6 0a3 3 0 1 0 -6 0',
    'M14.1 9.5a2.4 2.4 0 1 0 4.8 0a2.4 2.4 0 1 0 -4.8 0',
    'M3.5 19c.6-3 2.8-4.8 5.5-4.8s4.9 1.8 5.5 4.8M14.5 14.6c2.6-.4 5 1.1 5.8 4.4',
  ],
  refresh: [
    'M5.5 4h13a2.5 2.5 0 0 1 2.5 2.5v8a2.5 2.5 0 0 1 -2.5 2.5h-13a2.5 2.5 0 0 1 -2.5 -2.5v-8a2.5 2.5 0 0 1 2.5 -2.5z',
    'M8 21h8M12 17v4',
    'M14.8 8.6a3.4 3.4 0 1 0 .5 3.3M15 6.6v2.3h-2.3',
  ],
  globe: [
    'M3 12a9 9 0 1 0 18 0a9 9 0 1 0 -18 0',
    'M3 12h18M12 3c2.6 2.6 3.8 5.6 3.8 9s-1.2 6.4-3.8 9c-2.6-2.6-3.8-5.6-3.8-9S9.4 5.6 12 3z',
  ],
  layers: ['M12 3l9 5-9 5-9-5z', 'M3 12.5l9 5 9-5M3 16.5l9 5 9-5'],
  box: ['M3.5 7.5L12 3l8.5 4.5v9L12 21l-8.5-4.5z', 'M3.5 7.5L12 12l8.5-4.5M12 12v9', 'M8.5 13.8l2 2 3.5-3.8'],
  chat: ['M4 5h16v11H9l-5 4z', 'M8 9.5h8M8 12.5h5'],
  doc: ['M6 3h9l4 4v14H6z', 'M15 3v4h4', 'M9 12h7M9 15.5h7M9 8.5h3'],
  calendar: ['M4 6h16v14H4z', 'M4 10h16M8 3v5M16 3v5', 'M8 14h2M12 14h2M8 17h2'],
  pen: ['M4 20l1-4.5L15.5 5a2.1 2.1 0 0 1 3 3L8 18.5z', 'M13.5 7l3 3', 'M13 20h7'],
  key: ['M5 15a4 4 0 1 0 8 0a4 4 0 1 0 -8 0', 'M12 12l8-8M17 7l2.5 2.5M15 9l2 2'],
  mail: ['M3 6h18v12H3z', 'M3 6.5l9 6.5 9-6.5'],
  phone: ['M5 4h3.5l1.5 4-2 1.3a11 11 0 0 0 6.7 6.7L16 14l4 1.5V19a1.5 1.5 0 0 1-1.6 1.5A16.5 16.5 0 0 1 3.5 5.6 1.5 1.5 0 0 1 5 4z'],
  shield: ['M12 3l7.5 3v5.5c0 4.6-3.2 8.2-7.5 9.5c-4.3-1.3-7.5-4.9-7.5-9.5V6z', 'M8.8 12l2.2 2.2 4.2-4.4'],
  list: ['M4 6h2M4 12h2M4 18h2', 'M9 6h11M9 12h11M9 18h7'],
  layout: ['M3.5 4.5h17v15h-17z', 'M3.5 9h17M9 9v10.5'],
  plug: ['M9 3v5M15 3v5', 'M6.5 8h11v3a5.5 5.5 0 0 1 -11 0z', 'M12 16.5V21'],
  devices: ['M3 5h13v10H3z', 'M7 19h5M9.5 15v4', 'M17.5 9h3.5v11h-3.5z'],
  monitor: ['M3 4.5h18v12H3z', 'M8.5 20.5h7M12 16.5v4'],
  smartphone: ['M8 2.5h8a1.5 1.5 0 0 1 1.5 1.5v16a1.5 1.5 0 0 1-1.5 1.5H8A1.5 1.5 0 0 1 6.5 20V4A1.5 1.5 0 0 1 8 2.5z', 'M10.5 18.5h3'],
  search: ['M4 11a7 7 0 1 0 14 0a7 7 0 1 0 -14 0', 'M16.2 16.2L21 21', 'M8.5 11l1.8 1.8 3.4-3.6'],
  card: ['M5.5 6h13a2.5 2.5 0 0 1 2.5 2.5v8a2.5 2.5 0 0 1-2.5 2.5h-13A2.5 2.5 0 0 1 3 16.5v-8A2.5 2.5 0 0 1 5.5 6z', 'M3 10.5h18M7 15h3'],
  check: ['M20 6L9 17l-5-5'],
  clock: ['M3 12a9 9 0 1 0 18 0a9 9 0 1 0 -18 0', 'M12 7v5l3 2'],
  lifebuoy: [
    'M3 12a9 9 0 1 0 18 0a9 9 0 1 0 -18 0',
    'M8.5 12a3.5 3.5 0 1 0 7 0a3.5 3.5 0 1 0 -7 0',
    'M5.6 5.6l3.4 3.4M15 15l3.4 3.4M18.4 5.6L15 9M9 15l-3.4 3.4',
  ],
};

/**
 * @description One icon as inline SVG in the current text colour.
 * @usage `<app-web-icon name="person" [size]="16"></app-web-icon>`
 * @note Unknown names render an empty icon (no error on the page).
 */
@Component({
  selector: 'app-web-icon',
  standalone: true,
  template: `<svg [attr.width]="size" [attr.height]="size" viewBox="0 0 24 24" fill="none" stroke="currentColor"
    stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
    @for (d of paths; track $index) { <path [attr.d]="d"></path> }
  </svg>`,
  styles: [':host { display: inline-flex; flex-shrink: 0; } svg { display: block; }'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class WebIconComponent {
  /** Size in px (width = height). */
  @Input() size = 24;
  /** Path data of the chosen icon. */
  paths: readonly string[] = [];

  /** Name of the icon. */
  @Input() set name(value: WebIconName) {
    this.paths = ICONS[value] ?? [];
  }
}
