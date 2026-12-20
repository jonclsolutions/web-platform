/**
 * @file contact-steps.component.spec.ts
 * @path src/app/apps/web/public/contact/contact-steps/contact-steps.component.spec.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Unit tests of ContactStepsComponent: the five steps with their texts; the first is
 *   "you are here"; the line grows with the form, the second step is ready when the form is
 *   complete; after sending the first two are done and the third is the next step.
 * @dependencies none
 */
import { TestBed } from '@angular/core/testing';
import { ContactStepsComponent } from './contact-steps.component';

/** Texts of `contact.next`. */
const TEXTS = { heading: 'Next', here: 'You are here', upcoming: 'Next step', s1: 'Contact', s2: 'Request', s3: 'Meeting', s4: 'Contract', s5: 'Portal' };

describe('ContactStepsComponent', () => {
  /**
   * @description Creates the component with the texts and the given state.
   * @param fill Share of the filled form.
   * @param sent Whether the enquiry was sent.
   * @returns The fixture, rendered.
   */
  function create(fill = 0, sent = false) {
    TestBed.configureTestingModule({ imports: [ContactStepsComponent] });
    const fixture = TestBed.createComponent(ContactStepsComponent);
    Object.assign(fixture.componentInstance, { texts: TEXTS, fill, sent });
    fixture.detectChanges();
    return fixture;
  }

  /** @description States of the steps from their classes. */
  const states = (el: HTMLElement) => Array.from(el.querySelectorAll('.next-step')).map(li => li.className.replace('next-step next-step--', ''));

  /**
   * @description Five steps in order; the first is the current one with the "here" tag; numbers 02–05.
   * @input fill 0, not sent.
   * @output titles Contact … Portal; states now, later ×4; tag "You are here"; aria-current on the first;
   *   the drawn line not grown (scaleY 0).
   */
  it('renders the steps with the first one current', () => {
    const el = create().nativeElement as HTMLElement;
    expect(Array.from(el.querySelectorAll('.next-chip')).map(c => c.textContent?.trim())).toEqual(['Contact', 'Request', 'Meeting', 'Contract', 'Portal']);
    expect(states(el)).toEqual(['now', 'later', 'later', 'later', 'later']);
    expect(el.querySelector('.next-tag')!.textContent).toBe('You are here');
    expect(el.querySelector('.next-step')!.getAttribute('aria-current')).toBe('step');
    expect((el.querySelector('.next-drawn') as HTMLElement).style.transform).toBe('scaleY(0)');
  });

  /**
   * @description The complete form makes the second step ready and grows the line to it.
   * @input fill 1, not sent.
   * @output states now, ready, later ×3; scaleY > 0.
   */
  it('grows the line with the form', () => {
    const el = create(1).nativeElement as HTMLElement;
    expect(states(el)).toEqual(['now', 'ready', 'later', 'later', 'later']);
    expect(parseFloat((el.querySelector('.next-drawn') as HTMLElement).style.transform.replace('scaleY(', ''))).toBeGreaterThan(0);
  });

  /**
   * @description After sending: two done (ticks), the third is the next step with its tag.
   * @input sent.
   * @output states done, done, next, later, later; tag "Next step"; aria-current on the third.
   */
  it('marks the steps done after sending', () => {
    const el = create(1, true).nativeElement as HTMLElement;
    expect(states(el)).toEqual(['done', 'done', 'next', 'later', 'later']);
    expect(el.querySelector('.next-tag')!.textContent).toBe('Next step');
    expect(el.querySelectorAll('.next-step')[2].getAttribute('aria-current')).toBe('step');
  });
});
