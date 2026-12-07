/**
 * @file legal-text.component.spec.ts
 * @path src/app/shared/components/legal-text/legal-text.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of parseLegalText / LegalTextComponent: paragraphs and line breaks,
 *   bullet lists, links ([text](url), bare https, mailto, tel, site address), refused schemes
 *   stay text, no HTML is inserted; spacing through the custom properties of the host.
 * @dependencies LegalTextComponent, parseLegalText, Angular TestBed.
 */

import { TestBed } from '@angular/core/testing';
import { LegalTextComponent } from './legal-text.component';
import { parseLegalInline, parseLegalText } from './legal-text';

describe('LegalTextComponent', () => {
  /**
   * @description Blocks: an empty line separates paragraphs, a new line is a line break, "- "
   *   and "• " lines form one list.
   * @input "A\nB\n\n- one\n• two\nC".
   * @output p [A, B]; ul [one, two]; p [C].
   */
  it('parses paragraphs and bullet lists', () => {
    const blocks = parseLegalText('A\nB\n\n- one\n• two\nC');
    expect(blocks.map(b => b.kind)).toEqual(['p', 'ul', 'p']);
    expect((blocks[0] as any).lines.map((l: any) => l[0].text)).toEqual(['A', 'B']);
    expect((blocks[1] as any).items.map((l: any) => l[0].text)).toEqual(['one', 'two']);
    expect(parseLegalText('')).toEqual([]);
  });

  /**
   * @description Links: markdown links of the allowed kinds, bare https addresses without the
   *   closing punctuation; javascript: stays plain text.
   * @input "See [terms](/tos), https://uoou.cz. Mail [us](mailto:a@b.cz), [x](javascript:alert(1))".
   * @output /tos internal; https://uoou.cz external without the dot; mailto link; the javascript
   *   link is text.
   */
  it('makes only safe links', () => {
    const parts = parseLegalInline('See [terms](/tos), https://uoou.cz. Mail [us](mailto:a@b.cz), [x](javascript:alert(1))');
    const links = parts.filter(p => p.href);
    expect(links.map(l => [l.text, l.href, l.external])).toEqual([
      ['terms', '/tos', false], ['https://uoou.cz', 'https://uoou.cz', true], ['us', 'mailto:a@b.cz', false],
    ]);
    expect(parts.map(p => p.text).join('')).toContain('[x](javascript:alert(1))');
  });

  /**
   * @description The component draws elements, never HTML: a <b> in the text stays text; an
   *   external link opens in a new tab with rel noopener.
   * @input "<b>bold</b>\n- [site](https://example.com)".
   * @output p text "<b>bold</b>" without a b element; li > a target _blank rel noopener noreferrer.
   */
  it('renders text and links without HTML', () => {
    const fixture = TestBed.createComponent(LegalTextComponent);
    fixture.componentRef.setInput('content', '<b>bold</b>\n- [site](https://example.com)');
    fixture.detectChanges();
    const el: HTMLElement = fixture.nativeElement;
    expect(el.querySelector('b')).toBeNull();
    expect(el.querySelector('p')!.textContent!.trim()).toBe('<b>bold</b>');
    const a = el.querySelector('li a') as HTMLAnchorElement;
    expect([a.textContent, a.getAttribute('href'), a.target, a.rel]).toEqual(['site', 'https://example.com', '_blank', 'noopener noreferrer']);
  });

  /**
   * @description The spacing of the blocks is the browser default unless the host sets the custom
   *   properties - the admin preview makes it compact without reaching into the component.
   * @input "A\n\n- x" in a host with font-size 10px; then --legal-text-block-margin 0px 0px 5px
   *   and --legal-text-list-indent 12px on the host.
   * @output p margin 10px top; ul padding-left 40px; then p margin 0px top / 5px bottom and ul
   *   padding-left 12px.
   */
  it('takes the spacing of the blocks from the custom properties of the host', () => {
    const fixture = TestBed.createComponent(LegalTextComponent);
    fixture.componentRef.setInput('content', 'A\n\n- x');
    fixture.detectChanges();
    const host: HTMLElement = fixture.nativeElement;
    host.style.fontSize = '10px';
    const p = () => getComputedStyle(host.querySelector('p')!);
    const ul = () => getComputedStyle(host.querySelector('ul')!);
    expect([p().marginTop, ul().paddingLeft]).toEqual(['10px', '40px']);

    host.style.setProperty('--legal-text-block-margin', '0px 0px 5px');
    host.style.setProperty('--legal-text-list-indent', '12px');
    expect([p().marginTop, p().marginBottom, ul().paddingLeft]).toEqual(['0px', '5px', '12px']);
  });
});
