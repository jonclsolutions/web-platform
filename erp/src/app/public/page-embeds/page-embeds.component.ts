/**
 * @file page-embeds.component.ts
 * @path src/app/public/page-embeds/page-embeds.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The embedded parts of other applications at the end of a public page of a host
 *   application (EmbedRegistry - placed in its admin, e.g. Texty webu → Vložené prvky): each in its
 *   frame with the address in the language of the page and its title in that language (the
 *   Czech one when missing). Nothing placed / nothing offered = nothing rendered.
 * @usage <app-page-embeds module="web" [page]="pageKey" /> (in the layout of the host, below the page)
 * @dependencies PublicEmbedsService, LocalizationService (language of the page), EmbedFrameComponent,
 *   withLanguagePrefix
 */

import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { toObservable, toSignal } from '@angular/core/rxjs-interop';
import { switchMap } from 'rxjs';
import { EmbedFrameComponent } from '../../shared/components/embed-frame/embed-frame.component';
import { LocalizationService } from '../../shared/services/localization.service';
import { withLanguagePrefix } from '../../shared/utils/language-url';
import { PublicEmbedsService } from './public-embeds.service';

/** A part ready for its frame. */
interface ShownEmbed {
  key: string;
  src: string;
  title: string;
}

@Component({
  selector: 'app-page-embeds',
  standalone: true,
  imports: [EmbedFrameComponent],
  template: `
    @if (shown().length) {
      <section class="pe-embeds">
        @for (embed of shown(); track embed.key) {
          <app-embed-frame class="pe-embed" [src]="embed.src" [title]="embed.title" />
        }
      </section>
    }
  `,
  styles: [`
    :host { display: block; }
    .pe-embeds { display: flex; flex-direction: column; gap: 24px; }
  `],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class PageEmbedsComponent {
  /** Host application id (`web`). */
  readonly module = input.required<string>();
  /** Key of the page (`home`), null = a page without parts. */
  readonly page = input<string | null>(null);

  private readonly service = inject(PublicEmbedsService);
  private readonly localization = inject(LocalizationService);

  private readonly language = toSignal(this.localization.currentLanguage$, { initialValue: this.localization.getCurrentLanguage() });
  /** The parts of all pages of the host (asked once per host). */
  private readonly embeds = toSignal(toObservable(this.module).pipe(switchMap(module => this.service.embeds(module))), { initialValue: [] });

  /** The parts of this page with their address and title in the language of the page. */
  readonly shown = computed<ShownEmbed[]>(() => {
    const page = this.page();
    const language = this.language();
    if (!page) return [];
    return this.embeds()
      .filter(embed => embed.page === page)
      .map(embed => ({
        key: embed.key,
        src: withLanguagePrefix(embed.path, language),
        title: embed.label_i18n[language] || embed.label_i18n['cz'] || embed.key,
      }));
  });
}
