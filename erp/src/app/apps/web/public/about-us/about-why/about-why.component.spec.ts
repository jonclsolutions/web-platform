/**
 * @file about-why.component.spec.ts
 * @path src/app/apps/web/public/about-us/about-why/about-why.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of AboutWhyComponent: the main reason with the layers and the four reasons, hidden
 *   without its texts.
 * @dependencies FakeWebMotion (motion test double)
 */
import { TestBed } from '@angular/core/testing';
import { AboutWhyComponent } from './about-why.component';
import { MISSING_TEXT } from '../../../../../shared/utils/missing-text';
import { WebMotionService } from '../../motion/web-motion.service';
import { FakeWebMotion } from '../../motion/motion.testing';

describe('AboutWhyComponent', () => {
  /**
   * @description Creates the section.
   * @param texts The texts (null = none).
   * @returns The rendered element.
   */
  function render(texts: Record<string, any> | null): HTMLElement {
    const motion = new FakeWebMotion();
    motion.reduced = true;
    TestBed.configureTestingModule({ imports: [AboutWhyComponent], providers: [{ provide: WebMotionService, useValue: motion }] });
    const fixture = TestBed.createComponent(AboutWhyComponent);
    fixture.componentRef.setInput('texts', texts);
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  /**
   * @description Everything from the texts, every reason with its icon.
   * @input All texts; then null and a missing heading.
   * @output 3 layers in order; 4 reasons with a drawn icon; then no section.
   */
  it('shows the reasons and hides without texts', () => {
    const reason = (n: number) => ({ title: `Reason ${n}`, text: `Text ${n}` });
    const el = render({ heading: 'Why us', main_title: 'Own work', main_text: 'All ours', layer_1: 'System', layer_2: 'Admin', layer_3: 'Core', r1: reason(1), r2: reason(2), r3: reason(3), r4: reason(4) });
    expect(el.querySelector('.why-main-title')!.textContent).toBe('Own work');
    expect(Array.from(el.querySelectorAll('.why-layers li')).map(li => li.textContent)).toEqual(['System', 'Admin', 'Core']);
    expect(Array.from(el.querySelectorAll('.why-name')).map(n => n.textContent)).toEqual(['Reason 1', 'Reason 2', 'Reason 3', 'Reason 4']);
    expect(Array.from(el.querySelectorAll('.why-icon svg')).every(svg => svg.querySelector('path'))).toBeTrue();
    for (const none of [null, { heading: MISSING_TEXT }]) {
      TestBed.resetTestingModule();
      expect(render(none).querySelector('section')).toBeNull();
    }
  });
});
