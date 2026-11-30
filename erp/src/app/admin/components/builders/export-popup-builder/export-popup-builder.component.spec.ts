/**
 * @file export-popup-builder.component.spec.ts
 * @path src/app/admin/components/builders/export-popup-builder/export-popup-builder.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ExportPopupBuilderComponent – choosing the export format and the
 *   columns, the "raw (import-compatible) format" switch and what is sent to the table.
 * @dependencies
 * - src/testing/admin-test-helpers.ts (i18n stub), ScrollLockService (spy)
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';
import { SimpleChange } from '@angular/core';

import { ExportPopupBuilderComponent, ExportSelection } from './export-popup-builder.component';
import { ScrollLockService } from '../../../../core/services/scroll-lock.service';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ExportPopupBuilderComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ExportPopupBuilderComponent>;
  let component: ExportPopupBuilderComponent;
  let scrollLock: jasmine.SpyObj<ScrollLockService>;

  const columns = [{ key: 'id', label: 'ID' }, { key: 'name', label: 'Name' }, { key: 'email', label: 'E-mail' }];
  const importable = [{ key: 'name', label: 'Name' }];

  const setColumns = (cols = columns, imp = importable) => {
    component.columns = cols;
    component.importableColumns = imp;
    component.ngOnChanges({ columns: new SimpleChange([], cols, true), importableColumns: new SimpleChange([], imp, true) });
  };

  beforeEach(async () => {
    ctx = createAdminTestContext();
    scrollLock = jasmine.createSpyObj<ScrollLockService>('ScrollLockService', ['lock', 'unlock']);
    await TestBed.configureTestingModule({
      imports: [ExportPopupBuilderComponent],
      providers: [...ctx.providers, { provide: ScrollLockService, useValue: scrollLock }]
    }).compileComponents();
    fixture = TestBed.createComponent(ExportPopupBuilderComponent);
    component = fixture.componentInstance;
  });

  /**
   * @description All columns are selected when the columns arrive.
   * @input  columns id, name, email
   * @output selectedColumnKeys = {id, name, email}; isAllColumnsSelected true
   */
  it('selects every column by default', () => {
    setColumns();
    expect([...component.selectedColumnKeys]).toEqual(['id', 'name', 'email']);
    expect(component.isAllColumnsSelected).toBeTrue();
  });

  /**
   * @description Selecting a format emits the format, the chosen columns and rawFormat false.
   * @input  uncheck 'email'; onSelect('csv')
   * @output formatSelected { format: 'csv', columnKeys: ['id', 'name'], rawFormat: false }
   */
  it('emits the format with the selected columns', () => {
    setColumns();
    component.toggleColumn('email', { target: { checked: false } } as any);
    let sel: ExportSelection | undefined;
    component.formatSelected.subscribe(s => (sel = s));
    component.onSelect('csv');
    expect(sel).toEqual({ format: 'csv', columnKeys: ['id', 'name'], rawFormat: false, limit: null });
  });

  /**
   * @description Without column definitions the whole row is exported (columnKeys null).
   * @input  no columns; onSelect('json')
   * @output formatSelected { format: 'json', columnKeys: null, rawFormat: false }
   */
  it('sends columnKeys null when the page has no column list', () => {
    setColumns([], []);
    let sel: ExportSelection | undefined;
    component.formatSelected.subscribe(s => (sel = s));
    component.onSelect('json');
    expect(sel).toEqual({ format: 'json', columnKeys: null, rawFormat: false, limit: null });
  });

  /**
   * @description With no column selected the formats are disabled and nothing is emitted.
   * @input  toggleSelectAllColumns() (all → none); onSelect('csv')
   * @output formatGridDisabled true; formatSelected not emitted
   */
  it('blocks the export when no column is selected', () => {
    setColumns();
    component.toggleSelectAllColumns();
    expect(component.selectedColumnKeys.size).toBe(0);
    expect(component.formatGridDisabled).toBeTrue();
    let emitted = 0;
    component.formatSelected.subscribe(() => emitted++);
    component.onSelect('csv');
    expect(emitted).toBe(0);
  });

  /**
   * @description "Select all" selects everything again after a partial selection.
   * @input  uncheck 'id'; toggleSelectAllColumns()
   * @output all 3 columns selected
   */
  it('select-all re-selects every column', () => {
    setColumns();
    component.toggleColumn('id', { target: { checked: false } } as any);
    component.toggleSelectAllColumns();
    expect(component.selectedColumnKeys.size).toBe(3);
  });

  /**
   * @description Raw format switches to the importable columns and hides Excel.
   * @input  toggleRawFormat()
   * @output activeColumnSource = importable; selection {name}; visible formats without 'xlsx'; emitted rawFormat true
   */
  it('raw format uses importable columns and no xlsx', () => {
    setColumns();
    component.toggleRawFormat();
    expect(component.activeColumnSource).toEqual(importable);
    expect([...component.selectedColumnKeys]).toEqual(['name']);
    expect(component.visibleFormatOptions.map(o => o.value)).not.toContain('xlsx');
    let sel: ExportSelection | undefined;
    component.formatSelected.subscribe(s => (sel = s));
    component.onSelect('csv');
    expect(sel!.rawFormat).toBeTrue();
  });

  /**
   * @description Raw format without importable columns cannot be exported.
   * @input  importableColumns []; toggleRawFormat()
   * @output formatGridDisabled true
   */
  it('disables raw export when nothing is importable', () => {
    setColumns(columns, []);
    component.toggleRawFormat();
    expect(component.formatGridDisabled).toBeTrue();
  });

  /**
   * @description While exporting, formats are disabled and the popup cannot be closed.
   * @input  isExporting true; onClose()
   * @output formatGridDisabled true; closed not emitted
   */
  it('cannot be closed while exporting', () => {
    setColumns();
    component.isExporting = true;
    let closed = 0;
    component.closed.subscribe(() => closed++);
    component.onClose();
    expect(component.formatGridDisabled).toBeTrue();
    expect(closed).toBe(0);
  });

  /**
   * @description Only the formats allowed by the page are offered.
   * @input  formats ['csv', 'json']
   * @output visible format values ['csv', 'json']
   */
  it('offers only the allowed formats', () => {
    component.formats = ['csv', 'json'];
    expect(component.visibleFormatOptions.map(o => o.value)).toEqual(['csv', 'json']);
  });

  /**
   * @description The icons of the formats are drawn by AdminIconComponent (no HTML inserted).
   * @input  formats ['xlsx', 'csv', 'json']; render
   * @output icon names table / file-lines / braces; an svg with shapes in each .export-format-icon
   */
  it('draws the icons of the formats', () => {
    component.formats = ['xlsx', 'csv', 'json'];
    setColumns();
    fixture.detectChanges();
    expect(component.visibleFormatOptions.map(o => o.icon)).toEqual(['table', 'file-lines', 'braces']);
    const icons = Array.from(document.querySelectorAll('.export-format-icon'));
    expect(icons.length).toBe(3);
    for (const icon of icons) {
      expect(icon.querySelector('app-admin-icon svg path, app-admin-icon svg line, app-admin-icon svg rect')).not.toBeNull();
    }
  });

  /**
   * @description The subtitle shows the row count when known.
   * @input  strings subtitle_with_count 'Rows: {count}'; itemCount 12, then 0
   * @output 'Rows: 12', then subtitle_no_count text
   */
  it('subtitle shows the number of rows', () => {
    ctx.i18n.getMergedSection.and.returnValue({ subtitle_with_count: 'Rows: {count}', subtitle_no_count: 'All rows' });
    component.itemCount = 12;
    expect(component.subtitleText).toBe('Rows: 12');
    component.itemCount = 0;
    expect(component.subtitleText).toBe('All rows');
  });

  /**
   * @description The popup sits in the shared frame (middle size, title + record count): a backdrop
   *   click closes it; while exporting neither Escape nor the close button closes it; the frame
   *   locks scrolling while open.
   * @input  render; backdrop press + click; isExporting true; Escape; destroy()
   * @output size md, subtitle; closed once; close button disabled; lock and unlock once
   */
  it('closes from the frame (not while exporting) and manages the scroll lock', () => {
    setColumns();
    fixture.detectChanges();
    let closed = 0;
    component.closed.subscribe(() => closed++);
    const el: HTMLElement = fixture.nativeElement;
    expect((el.querySelector('.am-card') as HTMLElement).dataset['size']).toBe('md');
    expect(el.querySelector('.am-subtitle')!.textContent!.trim()).toBe(component.subtitleText);
    const overlay = el.querySelector('.am-overlay') as HTMLElement;
    overlay.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
    overlay.click();
    expect(closed).toBe(1);

    fixture.componentRef.setInput('isExporting', true);
    fixture.detectChanges();
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    expect((el.querySelector('.am-close') as HTMLButtonElement).disabled).toBeTrue();
    expect(closed).toBe(1);

    fixture.destroy();
    expect(scrollLock.lock).toHaveBeenCalledTimes(1);
    expect(scrollLock.unlock).toHaveBeenCalledTimes(1);
  });

  /**
   * @description A larger export than the limit offers the newest N records (default) or all of
   *   them; the choice goes with the format; a smaller one offers nothing; the numbers are written
   *   in the admin format; the progress of the loading is shown.
   * @input  strings limit_newest / limit_all; limit 50000; itemCount 60000 → onSelect; "all" →
   *   onSelect; itemCount 1000 → onSelect; rendered while exporting with a progress text.
   * @output limit 50000, then null; no choice and limit null for 1000; labels with '50,000' /
   *   '60,000'; two radios; progress text rendered.
   */
  it('offers the newest records or all of a large export', () => {
    ctx.i18n.getMergedSection.and.returnValue({ limit_newest: 'Newest {limit}', limit_all: 'All {count}', subtitle_with_count: '{count}' });
    ctx.i18n.getDateLocale.and.returnValue('en-US');
    const sent: any[] = [];
    component.formatSelected.subscribe(s => sent.push(s));
    component.limit = 50000;
    component.itemCount = 60000;
    expect(component.hasLimitChoice).toBeTrue();
    expect([component.limitNewestLabel, component.limitAllLabel]).toEqual(['Newest 50,000', 'All 60,000']);
    component.onSelect('csv');
    component.limitToNewest = false;
    component.onSelect('csv');
    component.itemCount = 1000;
    expect(component.hasLimitChoice).toBeFalse();
    component.onSelect('csv');
    expect(sent.map(s => s.limit)).toEqual([50000, null, null]);

    component.itemCount = 60000;
    component.isExporting = true;
    component.progressText = 'Loaded 5,000 of 60,000';
    fixture.detectChanges();
    expect(document.querySelectorAll('.export-limit input[type=radio]').length).toBe(2);
    expect(document.querySelector('.export-popup-progress')?.textContent).toContain('Loaded 5,000 of 60,000');
  });
});
