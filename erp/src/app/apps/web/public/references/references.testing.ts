/**
 * @file references.testing.ts
 * @path src/app/apps/web/public/references/references.testing.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Test data of the references pages (list and case study): two rows of
 *   public/web/references - Alfa (picture, challenge, features, stack) and Beta (no picture,
 *   role, result). Used by the specs only.
 */
/** References of public/web/references. */
export const REFERENCES = [
  { id: 4, slug: 'alfa', category: { cz: 'Webový vývoj', en: 'Web development' }, duration: '2025', client: 'A s.r.o.', image: 'references/4-abc.webp',
    name: { cz: 'Alfa', en: 'Alpha' }, size: { cz: 'Na míru' }, role: {}, description: { cz: 'Řádek 1\nŘádek <b>2</b>' },
    challenge: { cz: 'Výzva A' }, solution: {}, result: {},
    features: [{ cz: 'Košík', en: 'Cart' }, { cz: 'Sklad' }], stack: [{ label: { cz: 'Frontend' }, value: { cz: 'Angular, TypeScript' } }, { label: { cz: 'Databáze' }, value: { cz: 'MariaDB, TypeScript' } }] },
  { id: 7, slug: 'beta', category: {}, duration: null, client: null, image: null,
    name: { cz: 'Beta' }, size: {}, role: { cz: 'Vývoj' }, description: { cz: 'Popis' }, result: { cz: 'Výsledek' }, features: [{ cz: 'F1' }], stack: [] },
];
