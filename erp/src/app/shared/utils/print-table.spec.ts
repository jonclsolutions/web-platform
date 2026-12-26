/**
 * @file print-table.spec.ts
 * @path src/app/shared/utils/print-table.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of the printed list.
 */

import { buildPrintedTable, printTable } from './print-table';

describe('print-table', () => {
  /**
   * @description The list has its lines, the table and the signatures; a text with HTML stays a text.
   * @input  a title, two lines (one empty), 2 rows with '<b>Mug</b>', a signature; two more lists at once
   * @output h1, one line, 2 rows of 2 cells, no <b>, the signature last; each list in its own section
   */
  it('builds the printed list', () => {
    const doc = document.implementation.createHTMLDocument('');
    buildPrintedTable(doc, { title: 'Count', intro: ['1. 1.', ''], headers: ['Name', 'Pcs'], rows: [['<b>Mug</b>', 3], ['Pen', '']], outro: ['Signature'] });
    expect([doc.title, doc.querySelector('h1')!.textContent, doc.querySelectorAll('section > p').length]).toEqual(['Count', 'Count', 1]);
    expect(Array.from(doc.querySelectorAll('tbody td')).map(cell => cell.textContent)).toEqual(['<b>Mug</b>', '3', 'Pen', '']);
    expect(doc.querySelector('b')).toBeNull();
    expect(doc.querySelector('section')!.lastElementChild!.textContent).toBe('Signature');
    buildPrintedTable(doc, { title: 'A', headers: [], rows: [] }, { title: 'B', headers: [], rows: [] });
    expect([doc.title, doc.querySelectorAll('section').length]).toEqual(['A', 3]);
  });

  /**
   * @description The printing goes through a hidden frame that disappears after it.
   * @input  printTable(); the event afterprint
   * @output print() of the frame called; no frame left
   */
  it('prints through a hidden frame', async () => {
    const append = document.body.appendChild.bind(document.body);
    let view!: Window;
    spyOn(document.body, 'appendChild').and.callFake((node: any) => {
      append(node);
      view = node.contentWindow;
      spyOn(view, 'print');
      return node;
    });
    printTable({ title: 'Count', headers: [], rows: [] });
    expect(view.print).toHaveBeenCalled();
    const frame = view.frameElement!;
    view.dispatchEvent(new Event('afterprint'));
    await new Promise(resolve => setTimeout(resolve, 10));
    expect(frame.isConnected).toBeFalse();
  });
});
