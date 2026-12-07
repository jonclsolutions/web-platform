/**
 * @file kb-footer.component.spec.ts
 * @path src/app/admin/intranet/knowledge-base/substitutions/kb-footer/kb-footer.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Smoke test of the footer of the internal Knowledge Base pages.
 * @dependencies KbFooterComponent, AdminLocalizationService.
 */

import { ComponentFixture, TestBed } from '@angular/core/testing';

import { KbFooterComponent } from './kb-footer.component';

describe('KbFooterComponent', () => {
  let component: KbFooterComponent;
  let fixture: ComponentFixture<KbFooterComponent>;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [KbFooterComponent]
    })
    .compileComponents();

    fixture = TestBed.createComponent(KbFooterComponent);
    component = fixture.componentInstance;
    fixture.detectChanges();
  });

  /**
   * @description The footer renders with the texts of the administration.
   * @input The component created by TestBed.
   * @output A truthy instance.
   */
  it('should create', () => {
    expect(component).toBeTruthy();
  });
});
