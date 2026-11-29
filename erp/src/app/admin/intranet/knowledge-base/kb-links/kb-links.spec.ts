/**
 * @file kb-links.spec.ts
 * @path src/app/admin/intranet/knowledge-base/kb-links/kb-links.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the links of the manual's texts: parseKbText / plainKbText and
 *   helpPagesOf (the admin pages of the help topics from the admin routes).
 * @dependencies kb-links.ts, admin-help-pages.ts
 */

import { Routes } from '@angular/router';
import { parseKbText, plainKbText } from './kb-links';
import { helpPagesOf } from './admin-help-pages';

describe('kb-links', () => {
  /**
   * @description Links of the allowed kinds become link parts; anything else in brackets (the
   *   placeholders), an unknown scheme and an empty text stay text.
   * @input 'Viz [kapitola 03](#chapter-03), [Jazyky](/admin/core/languages?languages=open) a
   *   [Company name] [x](javascript:alert(1)) [web](https://e.cz)'; ''; null
   * @output parts with targets #chapter-03, /admin/core/languages?languages=open, https://e.cz;
   *   '[Company name]' and the javascript link as text; [{text: ''}] twice; plain text without markup
   */
  it('parses the links of a text', () => {
    const parts = parseKbText('Viz [kapitola 03](#chapter-03), [Jazyky](/admin/core/languages?languages=open) a [Company name] [x](javascript:alert(1)) [web](https://e.cz)');
    expect(parts.filter(p => p.target).map(p => [p.text, p.target])).toEqual([
      ['kapitola 03', '#chapter-03'],
      ['Jazyky', '/admin/core/languages?languages=open'],
      ['web', 'https://e.cz'],
    ]);
    expect(parts.map(p => p.text).join('')).toBe('Viz kapitola 03, Jazyky a [Company name] [x](javascript:alert(1)) web');
    expect(parseKbText('')).toEqual([{ text: '' }]);
    expect(parseKbText(null)).toEqual([{ text: '' }]);
    expect(plainKbText('Do [kb:x](kb:other#a) [mail](mailto:a@b.cz)')).toBe('Do kb:x mail');
  });

  /**
   * @description The help topics of the admin routes: the pages of every module below the layout
   *   route with their address and permission; a parameter route or a page without a help topic
   *   is left out, the first route of a topic wins.
   * @input routes: intranet; '' > core [languages (help languages, permission), detail/:id,
   *   no-help], web [edit-website (help), edit-website/editor (same help)]
   * @output [languages /admin/core/languages core-languages-view, edit-website /admin/web/edit-website null]
   */
  it('collects the admin pages of the help topics', () => {
    const routes: Routes = [
      { path: 'intranet', children: [] },
      { path: '', children: [
        { path: 'core', children: [
          { path: 'languages', data: { help: 'languages', permission: 'core-languages-view' } },
          { path: 'detail/:id', data: { help: 'detail' } },
          { path: 'no-help' },
        ] },
        { path: 'web', children: [
          { path: 'edit-website', data: { help: 'edit-website' } },
          { path: 'edit-website/editor', data: { help: 'edit-website' } },
        ] },
      ] },
    ];
    expect(helpPagesOf(routes)).toEqual([
      { help: 'languages', module: 'core', path: 'languages', url: '/admin/core/languages', permission: 'core-languages-view' },
      { help: 'edit-website', module: 'web', path: 'edit-website', url: '/admin/web/edit-website', permission: null },
    ]);
  });
});
