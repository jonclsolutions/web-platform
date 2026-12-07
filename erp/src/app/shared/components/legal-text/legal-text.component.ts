/**
 * @file legal-text.component.ts
 * @path src/app/shared/components/legal-text/legal-text.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description The text of a section of a legal document with its light formatting
 *   (parseLegalText - paragraphs, bullet lists, links) - built from elements, never from HTML, so
 *   nothing the admin writes can run in the page. A link to another site opens in a new tab.
 * @usage `<app-legal-text [content]="section.content" />` - the public legal pages, the document
 *   dialog and the preview / archive of the admin; the look comes from the host (p, ul, a) - the
 *   spacing of the blocks through --legal-text-block-margin / --legal-text-list-indent.
 * @dependencies parseLegalText, legal-text.component.css.
 */

import { ChangeDetectionStrategy, Component, Input } from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { LegalBlock, parseLegalText } from './legal-text';

@Component({
  selector: 'app-legal-text',
  standalone: true,
  imports: [NgTemplateOutlet],
  templateUrl: './legal-text.component.html',
  styleUrl: './legal-text.component.css',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class LegalTextComponent {
  /** Parsed blocks of the content. */
  blocks: LegalBlock[] = [];

  /** Plain text of the section. */
  @Input() set content(value: string | null | undefined) {
    this.blocks = parseLegalText(value);
  }
}
