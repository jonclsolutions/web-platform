/**
 * @file print-table.ts
 * @path src/app/shared/utils/print-table.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Prints a list on paper (or to PDF) from the browser: a heading, lines above and below and a table, without the page around.
 * @dependencies None (DOM only; texts are written as text, never as HTML).
 */

/** What is printed. */
export interface PrintedTable {
  title: string;
  /** Lines under the title (dates, note, company). */
  intro?: string[];
  /** Names of the columns, [] = a table without them. */
  headers: string[];
  rows: (string | number)[][];
  /** Lines under the table, e.g. signatures. */
  outro?: string[];
}

const STYLE = `
  @page { margin: 15mm; }
  body { margin: 0; color: #000; font: 10pt/1.4 system-ui, sans-serif; }
  h1 { margin: 0 0 6pt; font-size: 15pt; }
  p { margin: 0 0 3pt; }
  table { width: 100%; margin: 10pt 0; border-collapse: collapse; }
  thead { display: table-header-group; }
  tr { break-inside: avoid; }
  th, td { padding: 4pt 5pt; border: 0.5pt solid #777; text-align: left; overflow-wrap: anywhere; }
  .outro p { margin-top: 22pt; }
  section + section { break-before: page; }
`;

/**
 * @description Fills a document with the printed lists, each on its own page.
 * @param doc Empty document.
 * @param tables The lists.
 */
export function buildPrintedTable(doc: Document, ...tables: PrintedTable[]): void {
  const add = (parent: Element, tag: string, text?: string): HTMLElement => {
    const element = doc.createElement(tag);
    if (text !== undefined) element.textContent = text;
    parent.appendChild(element);
    return element;
  };
  doc.title = tables[0].title;
  add(doc.head, 'style', STYLE);
  tables.forEach(table => {
    const page = add(doc.body, 'section');
    add(page, 'h1', table.title);
    (table.intro ?? []).filter(Boolean).forEach(line => add(page, 'p', line));
    const element = add(page, 'table');
    if (table.headers.length) {
      const headRow = add(add(element, 'thead'), 'tr');
      table.headers.forEach(header => add(headRow, 'th', header).setAttribute('scope', 'col'));
    }
    const body = add(element, 'tbody');
    table.rows.forEach(row => {
      const line = add(body, 'tr');
      row.forEach(cell => add(line, 'td', String(cell)));
    });
    const outro = add(page, 'div');
    outro.className = 'outro';
    (table.outro ?? []).forEach(line => add(outro, 'p', line));
  });
}

/**
 * @description Opens the print window of the browser with the lists. The hidden frame is removed after the printing.
 * @param tables The lists, each on its own page.
 */
export function printTable(...tables: PrintedTable[]): void {
  if (!tables.length) return;
  const frame = document.createElement('iframe');
  frame.style.cssText = 'position:fixed;width:0;height:0;border:0;visibility:hidden';
  frame.setAttribute('aria-hidden', 'true');
  frame.tabIndex = -1;
  document.body.appendChild(frame);
  const view = frame.contentWindow!;
  buildPrintedTable(view.document, ...tables);
  view.addEventListener('afterprint', () => setTimeout(() => frame.remove()));
  view.focus();
  view.print();
}
