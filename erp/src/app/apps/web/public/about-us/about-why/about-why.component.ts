/**
 * @file about-why.component.ts
 * @path src/app/apps/web/public/about-us/about-why/about-why.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description "Why work with us" on the About page (design 2026-12): the main reason (everything developed
 *   by ourselves, with the three layers of the system) beside four short reasons with icons.
 * @note Texts: `about_us.why`; without the heading the section is hidden.
 * @dependencies WebIconComponent, RevealDirective, RevealTextDirective
 */
import { ChangeDetectionStrategy, Component, Input } from '@angular/core';
import { MISSING_TEXT } from '../../../../../shared/utils/missing-text';
import { WebIconComponent, WebIconName } from '../../components/web-icon/web-icon.component';
import { RevealDirective } from '../../motion/reveal.directive';
import { RevealTextDirective } from '../../motion/reveal-text.directive';

@Component({
  selector: 'app-about-why',
  standalone: true,
  imports: [WebIconComponent, RevealDirective, RevealTextDirective],
  templateUrl: './about-why.component.html',
  styleUrls: ['../../shared-styles/theme.css', './about-why.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AboutWhyComponent {
  /** Texts of the section (`about_us.why`). */
  @Input() texts: Record<string, any> | null | undefined;

  /** The short reasons (texts r1-r4) with their icons. */
  readonly reasons: readonly { key: string; icon: WebIconName }[] = [
    { key: 'r1', icon: 'doc' }, { key: 'r2', icon: 'card' }, { key: 'r3', icon: 'shield' }, { key: 'r4', icon: 'key' },
  ];

  /** The section has its texts. */
  get shown(): boolean {
    const heading = this.texts?.['heading'];
    return !!heading && heading !== MISSING_TEXT;
  }
}
