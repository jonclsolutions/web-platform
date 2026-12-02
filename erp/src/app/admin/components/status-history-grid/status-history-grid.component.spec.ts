/**
 * @file status-history-grid.component.spec.ts
 * @path src/app/admin/components/status-history-grid/status-history-grid.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of StatusHistoryGridComponent: the grid of days × hours with the colours,
 *   the selected hour, the click on an hour, the labels and the legend, the keyboard (one cell in
 *   the tab order, arrows, Home / End) and the fallbacks without texts.
 * @dependencies src/testing/admin-test-helpers.ts (i18n stub).
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';

import { StatusHistoryGridComponent } from './status-history-grid.component';
import { HistoryCell, SystemHistoryHour } from '../../core-pages/system-status/system-status.models';
import { AdminTestContext, createAdminTestContext } from '../../../../testing/admin-test-helpers';

describe('StatusHistoryGridComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<StatusHistoryGridComponent>;
  let el: HTMLElement;

  const texts: Record<string, string> = {
    'system-status.history_cell': '{time}: {status}, kontrol: {runs}', 'system-status.status_fail': 'Chyba',
    'system-status.status_ok': 'V pořádku', 'system-status.history_keys': 'Šipkami…', 'system-status.legend': 'Legenda',
  };
  /** Start of the hour `offsetHours` ago (ISO). */
  const hourStart = (offsetHours: number) => { const d = new Date(); d.setMinutes(0, 0, 0); d.setHours(d.getHours() - offsetHours); return d.toISOString(); };
  /** Renders the grid. */
  const render = (history: SystemHistoryHour[], selected: number | null = null) => {
    fixture.componentRef.setInput('history', history);
    fixture.componentRef.setInput('days', 7);
    fixture.componentRef.setInput('now', Date.now());
    fixture.componentRef.setInput('selected', selected);
    fixture.componentRef.setInput('caption', 'Historie 7 dní');
    fixture.detectChanges();
    el = fixture.nativeElement;
  };
  const history: SystemHistoryHour[] = [
    { hour: hourStart(27), status: 'warn', runs: 6, run_id: 1 },
    { hour: hourStart(24), status: 'ok', runs: 6, run_id: 2 },
    { hour: hourStart(3), status: 'ok', runs: 6, run_id: 3 },
    { hour: hourStart(0), status: 'fail', runs: 2, run_id: 9 },
  ];

  beforeEach(async () => {
    ctx = createAdminTestContext({ granted: 'all' });
    ctx.i18n.getValue.and.callFake((path: string) => texts[path] ?? path);
    await TestBed.configureTestingModule({ imports: [StatusHistoryGridComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(StatusHistoryGridComponent);
  });

  afterEach(() => fixture.destroy());

  /**
   * @description A silent hour (JS Servery) is a plain striped cell (no run to open) and the legend
   *   gets its state.
   * @input The 4 hours + a silent one 5 hours ago.
   * @output 1 span.ss-cell--silent, still 4 buttons; legend 5 items with silent before none.
   */
  it('shows silent hours', () => {
    render([...history, { hour: hourStart(5), status: 'silent', runs: 0, run_id: null }]);
    expect(el.querySelectorAll('.ss-heat tbody span.ss-cell--silent').length).toBe(1);
    expect(el.querySelectorAll('button.ss-cell').length).toBe(4);
    expect(Array.from(el.querySelectorAll('.ss-legend li .ss-cell')).map(cell => cell.className.replace('ss-cell ss-cell--', '')))
      .toEqual(['ok', 'warn', 'fail', 'silent', 'none']);
  });

  /**
   * @description The grid: 7 rows × 24 hours, hours with a run are buttons coloured by their
   *   state, the others plain; the caption with the keyboard hint; the labels of the hours; the
   *   legend of 4 states; a click selects the hour (emitted), the selected hour is outlined.
   * @input The 4 hours; a click on the failing one; then the selected hour given.
   * @output 7 rows, 168 cells, 4 buttons (fail one); caption 'Historie 7 dní. Šipkami…'; hour
   *   labels 0 6 12 18; legend 4 items; emitted the cell of the failing hour; outlined + aria-pressed.
   */
  it('draws the hours and selects one', () => {
    render(history);
    const emitted: HistoryCell[] = [];
    fixture.componentInstance.hourSelected.subscribe(cell => emitted.push(cell));

    expect(el.querySelectorAll('.ss-heat tbody tr').length).toBe(7);
    expect(el.querySelectorAll('.ss-heat tbody td').length).toBe(168);
    expect(el.querySelectorAll('button.ss-cell').length).toBe(4);
    expect(el.querySelectorAll('button.ss-cell--fail').length).toBe(1);
    expect(el.querySelector('caption')!.textContent!.trim()).toBe('Historie 7 dní. Šipkami…');
    expect(Array.from(el.querySelectorAll('.ss-heat-hour')).map(h => h.textContent!.trim()).filter(Boolean)).toEqual(['0', '6', '12', '18']);
    expect(el.querySelectorAll('.ss-legend li').length).toBe(4);
    expect(el.querySelector('.ss-legend')!.getAttribute('aria-label')).toBe('Legenda');
    expect(el.querySelector('.ss-legend .ss-cell--silent')).toBeNull();

    (el.querySelector('button.ss-cell--fail') as HTMLButtonElement).click();
    expect(emitted.length).toBe(1);
    expect(emitted[0].start.toISOString()).toBe(hourStart(0));

    render(history, new Date(hourStart(0)).getTime());
    const failing = el.querySelector('button.ss-cell--fail')!;
    expect(failing.classList).toContain('ss-cell--open');
    expect(failing.getAttribute('aria-pressed')).toBe('true');
  });

  /**
   * @description The labels: a cell names its hour (of the API, also half an hour off), its state
   *   and runs; a day its weekday and date; a state without a text its key; without texts the
   *   label of a cell is ''.
   * @input A fail cell 1. 12. 10:00 with 3 runs; the same with the API hour 10:30; day 1. 12.;
   *   statusLabel('future'); every text missing.
   * @output '1. 12. 10:00–11:00: Chyba, kontrol: 3'; '… 10:30–11:30 …'; contains '1. 12.';
   *   'system-status.status_future'; ''.
   */
  it('labels the cells and the days', () => {
    render(history);
    const grid = fixture.componentInstance;
    const cell: HistoryCell = { start: new Date(2026, 11, 1, 10), hour: null, status: 'fail', runs: 3, runId: 1 };

    expect(grid.cellLabel(cell)).toBe('1. 12. 10:00–11:00: Chyba, kontrol: 3');
    expect(grid.cellLabel({ ...cell, hour: new Date(2026, 11, 1, 10, 30) })).toBe('1. 12. 10:30–11:30: Chyba, kontrol: 3');
    expect(grid.dayLabel(new Date(2026, 11, 1))).toContain('1. 12.');
    expect(grid.statusLabel('future')).toBe('system-status.status_future');
    ctx.i18n.getValue.and.returnValue('Cannot load text');
    expect(grid.cellLabel(cell)).toBe('');
    expect(grid.statusLabel('ok')).toBe('ok');
  });

  /**
   * @description The keyboard: exactly one cell (of all hours with a run, ok ones too) is in the
   *   tab order - the newest, or the selected hour, or the one the keyboard is on; the arrows move
   *   the focus (left / right through the hours with a run, up / down the same hour of the nearest
   *   day with a run, Home / End), at the edge it stays; other keys and keys outside a cell are
   *   left to the browser.
   * @input The 4 hours (now fail, 3 h ago ok, 24 h ago ok, 27 h ago warn); keys on the cells; the
   *   selected hour 24 h ago; a focused hour that is not in the grid; no history.
   * @output One tabindex 0 (now); ← = 3 h ago; → = now; ↑ = 24 h ago; ↓ = now; Home = 27 h ago;
   *   ↑ from 27 h ago stays (prevented); End = now; 'a' and a key on the table head not prevented;
   *   active hour = the selected one; null without history.
   */
  it('moves through the grid with the keyboard', () => {
    document.body.appendChild(fixture.nativeElement);
    render(history);
    const grid = fixture.componentInstance;
    const cell = (hours: number) => el.querySelector(`button.ss-cell[data-hour="${new Date(hourStart(hours)).getTime()}"]`) as HTMLButtonElement;
    const press = (from: HTMLElement, key: string) => {
      const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true });
      from.dispatchEvent(event);
      fixture.detectChanges();
      return event.defaultPrevented;
    };

    expect(Array.from(el.querySelectorAll('button.ss-cell[tabindex="0"]'))).toEqual([cell(0)]);
    expect(press(cell(0), 'ArrowLeft')).toBeTrue();
    expect(document.activeElement).toBe(cell(3));
    expect(cell(3).getAttribute('tabindex')).toBe('0');
    press(cell(3), 'ArrowRight');
    expect(document.activeElement).toBe(cell(0));
    press(cell(0), 'ArrowUp');
    expect(document.activeElement).toBe(cell(24));
    press(cell(24), 'ArrowDown');
    expect(document.activeElement).toBe(cell(0));
    press(cell(0), 'Home');
    expect(document.activeElement).toBe(cell(27));
    expect(press(cell(27), 'ArrowUp')).toBeTrue();
    expect(document.activeElement).toBe(cell(27));
    press(cell(27), 'End');
    expect(document.activeElement).toBe(cell(0));
    expect(press(cell(0), 'a')).toBeFalse();
    expect(press(el.querySelector('.ss-heat th') as HTMLElement, 'ArrowLeft')).toBeFalse();

    grid.focusedHour.set(null);
    render(history, new Date(hourStart(24)).getTime());
    expect(grid.activeHour()).toBe(new Date(hourStart(24)).getTime());
    grid.focusedHour.set(123);
    expect(grid.activeHour()).toBe(new Date(hourStart(24)).getTime());
    render([]);
    expect(grid.activeHour()).toBeNull();
    fixture.nativeElement.remove();
  });
});
