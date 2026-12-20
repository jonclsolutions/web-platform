/**
 * @file contact-steps.component.ts
 * @path src/app/apps/web/public/contact/contact-steps/contact-steps.component.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description "What happens next" on the Contact page (design 2026-12, variant A): the steps of
 *   the cooperation as chips on a dashed line. The first step is "you are here"; while the
 *   visitor fills in the form the line grows towards the second step, which lights up when the
 *   form is complete; after sending, the first two steps are done and the third is the next one.
 * @dependencies WebIconComponent
 */
import {
  AfterViewInit, ChangeDetectionStrategy, Component, DOCUMENT, ElementRef, Input, OnChanges,
  OnDestroy, QueryList, ViewChild, ViewChildren, inject
} from '@angular/core';
import { WebIconComponent, WebIconName } from '../../components/web-icon/web-icon.component';

/** One step (title from `contact.next.<key>`). */
interface NextStep {
  key: 's1' | 's2' | 's3' | 's4' | 's5';
  icon: WebIconName;
}

/** State of a step on the line. */
export type StepState = 'done' | 'now' | 'ready' | 'next' | 'later';

/** The steps of the cooperation (the same order as on the Services page). */
const STEPS: readonly NextStep[] = [
  { key: 's1', icon: 'chat' },
  { key: 's2', icon: 'doc' },
  { key: 's3', icon: 'calendar' },
  { key: 's4', icon: 'pen' },
  { key: 's5', icon: 'key' },
];

/**
 * @description Renders the steps and moves the drawn part of the line with the form.
 * @usage `<app-contact-steps [texts]="t.next" [fill]="formFill()" [sent]="isSubmitted()"></app-contact-steps>`
 * @note The line is measured once per layout change (ResizeObserver) - a change of `fill` / `sent`
 *   only writes one transform on the drawn part and one on the dot (CSS transition, reduced motion
 *   without it). Decorative line (aria-hidden); the current step has aria-current="step".
 */
@Component({
  selector: 'app-contact-steps',
  standalone: true,
  imports: [WebIconComponent],
  templateUrl: './contact-steps.component.html',
  styleUrls: ['./contact-steps.component.css'],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ContactStepsComponent implements AfterViewInit, OnChanges, OnDestroy {
  /** Texts (`contact.next`): heading, here, upcoming, s1–s5. */
  @Input() texts: any;
  /** How much of the form is filled in (0–1). */
  @Input() fill = 0;
  /** The enquiry was sent. */
  @Input() sent = false;

  readonly steps = STEPS;

  private readonly document = inject(DOCUMENT);

  @ViewChild('list') private listRef?: ElementRef<HTMLElement>;
  @ViewChild('track') private track?: ElementRef<HTMLElement>;
  @ViewChild('drawn') private drawn?: ElementRef<HTMLElement>;
  @ViewChild('dot') private dot?: ElementRef<HTMLElement>;
  @ViewChildren('chip') private chips?: QueryList<ElementRef<HTMLElement>>;

  /** Centres of the chips (px from the top of the list). */
  private centres: number[] = [];
  private resize: ResizeObserver | null = null;

  /**
   * @description State of a step for the current fill / sent.
   * @param i Index of the step.
   * @returns done (passed), now (you are here), ready (the form is complete), next (after
   *   sending), later.
   */
  state(i: number): StepState {
    if (this.sent) return i <= 1 ? 'done' : i === 2 ? 'next' : 'later';
    if (i === 0) return 'now';
    return i === 1 && this.fill >= 1 ? 'ready' : 'later';
  }

  ngOnChanges(): void {
    this.place();
  }

  ngAfterViewInit(): void {
    const list = this.listRef?.nativeElement;
    if (!list) return;
    this.measure();
    if (typeof ResizeObserver === 'function') {
      this.resize = new ResizeObserver(() => this.measure());
      this.resize.observe(list);
    }
  }

  ngOnDestroy(): void {
    this.resize?.disconnect();
    this.resize = null;
  }

  /** Centres of the chips and the size of the track (once per layout change). */
  private measure(): void {
    const list = this.listRef?.nativeElement;
    const chips = this.chips?.toArray().map(ref => ref.nativeElement) ?? [];
    const track = this.track?.nativeElement;
    if (!list || !track || chips.length < 2) return;
    const top = list.getBoundingClientRect().top;
    this.centres = chips.map(chip => {
      const r = chip.getBoundingClientRect();
      return r.top - top + r.height / 2;
    });
    const first = this.centres[0];
    const last = this.centres[this.centres.length - 1];
    track.style.top = `${first.toFixed(1)}px`;
    track.style.height = `${(last - first).toFixed(1)}px`;
    this.place();
  }

  /** Moves the drawn part and the dot to where the visitor is. */
  private place(): void {
    const drawn = this.drawn?.nativeElement;
    const dot = this.dot?.nativeElement;
    const c = this.centres;
    if (!drawn || !dot || c.length < 2) return;
    const fill = Math.max(0, Math.min(1, this.fill || 0));
    const at = this.sent ? c[1] : c[0] + fill * (c[1] - c[0]);
    const share = (at - c[0]) / (c[c.length - 1] - c[0] || 1);
    drawn.style.transform = `scaleY(${share.toFixed(4)})`;
    dot.style.transform = `translateY(${(at - c[0]).toFixed(1)}px)`;
  }
}
