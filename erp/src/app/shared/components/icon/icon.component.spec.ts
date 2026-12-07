/**
 * @file icon.component.spec.ts
 * @path src/app/shared/components/icon/icon.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Smoke test of the shared inline-SVG icon set.
 * @dependencies IconComponent.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';

import { IconComponent } from './icon.component';

describe('IconComponent', () => {
  let component: IconComponent;
  let fixture: ComponentFixture<IconComponent>;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [IconComponent]
    })
    .compileComponents();

    fixture = TestBed.createComponent(IconComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  /**
   * @description The icon component renders without a name set.
   * @input The component created by TestBed.
   * @output A truthy instance.
   */
  it('should create', () => {
    expect(component).toBeTruthy();
  });
});
