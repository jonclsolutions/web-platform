/**
 * @file rating-stars.component.spec.ts
 * @path src/app/apps/shop/public/components/rating-stars/rating-stars.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit test of RatingStarsComponent: filled and partly filled stars, the text for a screen reader.
 */

import { TestBed } from '@angular/core/testing';

import { RatingStarsComponent } from './rating-stars.component';

describe('RatingStarsComponent', () => {
  /** @description Stars are filled up to the value. @input 3.5; 0; 5 @output three whole, a half and an empty one with the label; none; all */
  it('fills the stars', () => {
    const fixture = TestBed.createComponent(RatingStarsComponent);
    fixture.componentRef.setInput('value', 3.5);
    fixture.componentRef.setInput('label', '3.5 of 5');
    fixture.detectChanges();
    expect(fixture.componentInstance.fills()).toEqual([100, 100, 100, 50, 0]);
    expect(fixture.nativeElement.querySelector('[role=img]').getAttribute('aria-label')).toBe('3.5 of 5');
    fixture.componentRef.setInput('value', 0);
    expect(fixture.componentInstance.fills()).toEqual([0, 0, 0, 0, 0]);
    fixture.componentRef.setInput('value', 5);
    expect(fixture.componentInstance.fills()).toEqual([100, 100, 100, 100, 100]);
  });
});
