/**
 * @file kb-text.component.ts
 * @path src/app/admin/intranet/knowledge-base/kb-links/kb-text.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description One text of the manual with its links (`[text](target)`, parseKbText): a chapter,
 *   another page of the manual, a page of the administration or an outside address - each only
 *   when the user may open it (KbLinkResolver), otherwise plain text. Only text interpolation and
 *   router / href bindings - no HTML.
 * @usage `<app-kb-text [text]="block.content" />` inside KbArticleComponent (which provides the resolver).
 * @dependencies parseKbText, KbLinkResolver (optional - without it every link is text), RouterLink.
 */

import { ChangeDetectionStrategy, Component, Input, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { KbLinkResolver, KbLinkTarget } from './kb-link-resolver.service';
import { parseKbText } from './kb-links';

/** A part as drawn: text with its resolved link (null = plain text). */
interface DrawnPart {
  text: string;
  link: KbLinkTarget | null;
}

@Component({
  selector: 'app-kb-text',
  standalone: true,
  imports: [RouterLink],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `@for (part of parts; track $index) {@if (part.link?.kind === 'router') {<a class="kb-inline-link" [routerLink]="$any(part.link).url" [fragment]="$any(part.link).fragment" [queryParams]="$any(part.link).queryParams">{{ part.text }}</a>} @else if (part.link?.kind === 'external') {<a class="kb-inline-link" [href]="$any(part.link).href" [attr.target]="$any(part.link).newTab ? '_blank' : null" [attr.rel]="$any(part.link).newTab ? 'noopener noreferrer' : null">{{ part.text }}</a>} @else {<ng-container>{{ part.text }}</ng-container>}}`,
  styles: [`
    .kb-inline-link { color: inherit; font-weight: 600; text-decoration: underline; text-underline-offset: 2px; }
    .kb-inline-link:hover { text-decoration-thickness: 2px; }
    .kb-inline-link:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; border-radius: 2px; }
  `],
})
export class KbTextComponent {
  private readonly resolver = inject(KbLinkResolver, { optional: true });

  /** Parts of the text with their links. */
  parts: DrawnPart[] = [];

  /** @param value Text of a block. */
  @Input() set text(value: string | null | undefined) {
    this.parts = parseKbText(value).map(part => ({
      text: part.text,
      link: part.target && this.resolver ? this.resolver.resolve(part.target) : null,
    }));
  }
}
