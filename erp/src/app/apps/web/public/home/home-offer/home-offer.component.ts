/**
 * @file home-offer.component.ts
 * @path src/app/apps/web/public/home/home-offer/home-offer.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description What we build, on the home page (design 2026-12, variant A): a website, an e-shop and a custom
 *   system, each with a picture, one sentence and the starting price incl. VAT, all linking to Services.
 * @note Texts: `home.offer`. An item without its name or price is left out; without any item the
 *   whole section is hidden (nothing invented, nothing shown half empty).
 * @dependencies RevealDirective, RevealTextDirective
 */
import { ChangeDetectionStrategy, Component, Input } from '@angular/core';
import { RouterLink } from '@angular/router';
import { MISSING_TEXT } from '../../../../../shared/utils/missing-text';
import { RevealDirective } from '../../motion/reveal.directive';
import { RevealTextDirective } from '../../motion/reveal-text.directive';

/** One item of the offer with its picture (still pictures of the 3D models of Services). */
export interface HomeOfferItem {
  key: string;
  image: string;
  width: number;
  height: number;
  name: string;
  text: string;
  price: string;
}

/** The items in their order: key of the texts, picture and its size. */
const ITEMS = [
  { key: 'web', image: 'assets/images/home/offer/web.webp', width: 420, height: 374 },
  { key: 'eshop', image: 'assets/images/home/offer/eshop.webp', width: 358, height: 388 },
  { key: 'system', image: 'assets/images/home/offer/system.webp', width: 419, height: 353 },
] as const;

@Component({
  selector: 'app-home-offer',
  standalone: true,
  imports: [RouterLink, RevealDirective, RevealTextDirective],
  templateUrl: './home-offer.component.html',
  styleUrls: ['../../shared-styles/theme.css', './home-offer.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class HomeOfferComponent {
  /** Texts of the section (`home.offer`). */
  t: Record<string, any> = {};
  /** The filled items. */
  items: HomeOfferItem[] = [];

  /** @description Takes the texts and builds the items that have a name and a price. */
  @Input() set texts(value: Record<string, any> | null | undefined) {
    this.t = value ?? {};
    const filled = (text: unknown): string => typeof text === 'string' && text !== MISSING_TEXT ? text.trim() : '';
    this.items = ITEMS.map(item => {
      const own = this.t[item.key] ?? {};
      return { ...item, name: filled(own.name), text: filled(own.text), price: filled(own.price) };
    }).filter(item => item.name && item.price);
  }
}
