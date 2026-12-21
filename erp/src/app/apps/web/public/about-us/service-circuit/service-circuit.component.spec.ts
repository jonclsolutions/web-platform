/**
 * @file service-circuit.component.spec.ts
 * @path src/app/apps/web/public/about-us/service-circuit/service-circuit.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ServiceCircuitComponent: the segments between the pictures (bottom
 *   middle -> across with rounded corners -> top middle, pads at both ends), the drawing of the
 *   measured rows and the reduced-motion start.
 * @dependencies WebMotionService (FakeWebMotion)
 */
import { Component } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { ServiceCircuitComponent } from './service-circuit.component';
import { WebMotionService } from '../../motion/web-motion.service';
import { FakeWebMotion } from '../../motion/motion.testing';

/** Rows like on About us: two pictures on opposite sides. */
@Component({
  standalone: true,
  imports: [ServiceCircuitComponent],
  template: `
    <div class="rows" style="position: relative; width: 1000px">
      <app-service-circuit media=".pic"></app-service-circuit>
      <div class="pic" style="margin-left: 0; width: 400px; height: 300px"></div>
      <div style="height: 40px"></div>
      <div class="pic" style="margin-left: 600px; width: 400px; height: 300px"></div>
    </div>`,
})
class HostComponent {}

describe('ServiceCircuitComponent', () => {
  /**
   * @description A segment goes down from the bottom middle of the first picture, across with
   *   rounded corners at the middle height and down to the top middle of the next one.
   * @input boxes (0,0,400,300) and (600,340,400,300).
   * @output 'M200 300V302Q200 320 218 320H782Q800 320 800 338V340', length 640, pads (200,300) / (800,340).
   */
  it('builds a segment between two pictures', () => {
    const [segment] = ServiceCircuitComponent.segments([{ x: 0, y: 0, w: 400, h: 300 }, { x: 600, y: 340, w: 400, h: 300 }]);
    expect(segment.d).toBe('M200 300V302Q200 320 218 320H782Q800 320 800 338V340');
    expect(segment.length).toBe(640);
    expect(segment.pads).toEqual([{ x: 200, y: 300 }, { x: 800, y: 340 }]);
  });

  /**
   * @description In the page: one segment for two pictures with two pads; without motion the
   *   circuit is shown at once (no drawing, no pulse class).
   * @input the host with 2 pictures, reduced motion, a wide window.
   * @output 1 line, 1 pulse, 2 pads; host class circuit--on, not circuit--live; svg aria-hidden.
   */
  it('draws the measured rows at once without motion', () => {
    const motion = new FakeWebMotion();
    motion.reduced = true;
    TestBed.configureTestingModule({ imports: [HostComponent], providers: [{ provide: WebMotionService, useValue: motion }] });
    const fixture = TestBed.createComponent(HostComponent);
    document.body.appendChild(fixture.nativeElement);
    fixture.detectChanges();
    const circuit = fixture.nativeElement.querySelector('app-service-circuit') as HTMLElement;
    if (window.innerWidth > 860) {
      expect(circuit.querySelectorAll('path.circuit-line').length).toBe(1);
      expect(circuit.querySelectorAll('path.circuit-pulse').length).toBe(1);
      expect(circuit.querySelectorAll('rect.circuit-pad').length).toBe(2);
    }
    expect(circuit.classList).toContain('circuit--on');
    expect(circuit.classList).not.toContain('circuit--live');
    expect(circuit.querySelector('svg')!.getAttribute('aria-hidden')).toBe('true');
    fixture.nativeElement.remove();
  });
});
