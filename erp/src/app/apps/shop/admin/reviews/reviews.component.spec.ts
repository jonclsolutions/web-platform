/**
 * @file reviews.component.spec.ts
 * @path src/app/apps/shop/admin/reviews/reviews.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ReviewsComponent: configuration, the stars as a text, actions of the page.
 * @dependencies src/testing/admin-test-helpers.ts (the i18n double returns the key path)
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';

import { ReviewsComponent } from './reviews.component';
import { AdminTestContext, createAdminTestContext } from '../../../../../testing/admin-test-helpers';

describe('ReviewsComponent', () => {
  let ctx: AdminTestContext;
  let fixture: ComponentFixture<ReviewsComponent>;
  let component: ReviewsComponent;

  beforeEach(async () => {
    ctx = createAdminTestContext();
    await TestBed.configureTestingModule({ imports: [ReviewsComponent], providers: ctx.providers }).compileComponents();
    fixture = TestBed.createComponent(ReviewsComponent);
    component = fixture.componentInstance;
  });

  afterEach(() => fixture.destroy());

  /** @description A review can only be shown and deleted. @input component created @output two row buttons, deleting with a permission; columns; filters; actions */
  it('builds the configuration from translations', () => {
    expect(component.tableCaption).toBe('shop-reviews.table_header');
    expect(component.buttons.map(b => [b.action, b.permission])).toEqual([['details', undefined], ['delete', 'shop-reviews-delete']]);
    expect(component.columns.map(c => c.key)).toEqual(['product_name', 'rating_text', 'content', 'author', 'created_at']);
    expect(component.filterColumns.map(c => c.key)).toEqual(['rating', 'content', 'author', 'created_at']);
    expect(component.toolbarButtons.map(b => b.action)).toEqual(['toggleFilters', 'exportActiveTable']);
  });

  /** @description The stars are written as a text in the list, in the detail and in the export (the same mapping). @input rating 4 @output "4 / 5" */
  it('writes the stars', () => {
    expect([(component as any).mapListRow({ rating: 4 }), component.exportRowMap({ rating: 4 })].map(row => row.rating_text)).toEqual(['4 / 5', '4 / 5']);
  });

  /** @description Actions of the page. @input filters, export @output the panel opened; the export asked for */
  it('runs the actions of the page', () => {
    const [filters, exported] = [spyOn(component, 'toggleFilters'), spyOn(component, 'exportActiveTable')];
    component.handleToolbarAction('toggleFilters');
    component.handleToolbarAction('exportActiveTable');
    expect([filters.calls.count(), exported.calls.count()]).toEqual([1, 1]);
  });
});
