/**
 * @file dashboard-list.component.spec.ts
 * @path src/app/admin/components/dashboard/dashboard-list.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of DashboardListComponent: the rows as links with their lead, lines,
 *   badge and aside, the link to the whole list, the skeleton, the empty and the error state.
 * @dependencies Router (provideRouter).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';

import { DashboardListComponent, DashboardListRow } from './dashboard-list.component';

describe('DashboardListComponent', () => {
  let fixture: ComponentFixture<DashboardListComponent>;
  const el = () => fixture.nativeElement as HTMLElement;

  beforeEach(async () => {
    await TestBed.configureTestingModule({ imports: [DashboardListComponent], providers: [provideRouter([])] }).compileComponents();
    fixture = TestBed.createComponent(DashboardListComponent);
    fixture.componentRef.setInput('title', 'Dnešní rezervace');
    fixture.componentRef.setInput('emptyText', 'Nic');
    fixture.componentRef.setInput('errorText', 'Chyba');
  });

  /**
   * @description The rows: a link to the record with its query, the lead, the title with the
   *   badge, the text, the meta, the aside; the link to the whole list with its query.
   * @input Two rows (one with all the parts, one with the title only); allLabel / allLink / allQuery.
   * @output two a.dls-row in a list with the lead column (dls-list--lead); the first: href
   *   /admin/booking/reservations?preset=today&record=1, lead 9:00–10:00, badge "Dorazil"
   *   dls-badge--good, text, meta, aside, title attribute; the second with an empty lead cell;
   *   a.dls-all with ?preset=today.
   */
  it('shows the rows as links', () => {
    const rows: DashboardListRow[] = [
      { id: 1, lead: '9:00–10:00', title: 'Jana', text: 'Sauna', meta: 'meta', aside: '120 €', badge: { label: 'Dorazil', tone: 'good' },
        link: '/admin/booking/reservations', query: { preset: 'today', record: 1 }, tooltip: 'Po 7. 12.' },
      { id: 2, title: 'Petr', link: '/admin/booking/reservations' },
    ];
    fixture.componentRef.setInput('rows', rows);
    fixture.componentRef.setInput('allLabel', 'Všechny');
    fixture.componentRef.setInput('allLink', '/admin/booking/reservations');
    fixture.componentRef.setInput('allQuery', { preset: 'today' });
    fixture.detectChanges();

    const links = el().querySelectorAll<HTMLAnchorElement>('a.dls-row');
    expect(links.length).toBe(2);
    expect(links[0].getAttribute('href')).toBe('/admin/booking/reservations?preset=today&record=1');
    expect(el().querySelector('ul.dls-list')!.classList).toContain('dls-list--lead');
    expect(links[0].getAttribute('title')).toBe('Po 7. 12.');
    expect(links[0].querySelector('.dls-lead')!.textContent!.trim()).toBe('9:00–10:00');
    expect(links[0].querySelector('.dls-badge')!.classList).toContain('dls-badge--good');
    expect(['.dls-name', '.dls-text', '.dls-meta', '.dls-aside'].map(s => links[0].querySelector(s)!.textContent!.trim())).toEqual(['Jana', 'Sauna', 'meta', '120 €']);
    // the row without a lead keeps an empty lead cell - the columns stay aligned
    expect(links[1].querySelector('.dls-lead')!.textContent!.trim()).toBe('');
    expect(links[1].querySelector('.dls-badge, .dls-text, .dls-aside')).toBeNull();
    expect(el().querySelector('a.dls-all')!.getAttribute('href')).toBe('/admin/booking/reservations?preset=today');
  });

  /**
   * @description Before the first answer a skeleton (busy), then the empty text; a failure without
   *   rows shows the error; no link without a label.
   * @input rows null; rows []; rows null + failed.
   * @output .dls-skeleton and aria-busy; "Nic"; "Chyba"; no a.dls-all.
   */
  it('shows the loading, empty and error states', () => {
    fixture.detectChanges();
    expect(el().querySelector('.dls-skeleton')).not.toBeNull();
    expect(el().querySelector('section')!.getAttribute('aria-busy')).toBe('true');
    expect(el().querySelector('a.dls-all')).toBeNull();

    fixture.componentRef.setInput('rows', []);
    fixture.detectChanges();
    expect(el().querySelector('.dls-empty')!.textContent!.trim()).toBe('Nic');

    fixture.componentRef.setInput('rows', null);
    fixture.componentRef.setInput('failed', true);
    fixture.detectChanges();
    expect(el().querySelector('.dls-empty')!.textContent!.trim()).toBe('Chyba');
  });
  /**
   * @description Without any lead (the latest orders) the list has no lead column.
   * @input One row without a lead.
   * @output no dls-list--lead, no .dls-lead.
   */
  it('has no lead column without leads', () => {
    fixture.componentRef.setInput('rows', [{ id: 1, title: '#1', aside: '10 €', link: '/admin/shop/orders' }]);
    fixture.detectChanges();
    expect(el().querySelector('ul.dls-list')!.classList).not.toContain('dls-list--lead');
    expect(el().querySelector('.dls-lead')).toBeNull();
  });
});
